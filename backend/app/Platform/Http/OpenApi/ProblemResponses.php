<?php

declare(strict_types=1);

namespace App\Platform\Http\OpenApi;

use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\RouteInfo;
use LogicException;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Documents the Problems an API action declares (plan S16): each `@throws Problem <status> <code>` line of its
 * docblock becomes an `application/problem+json` response for that status, whose `code` is the enum of every code
 * declared (or already documented, as validation.failed is) for it. A code not in ProblemCodes fails the export.
 * Scramble keeps only a @throws tag's type, so the codes are read here, from the action's own docblock. A list (an
 * action with a `cursor` query parameter: CursorPage) also gets the 422 validation.failed CursorPage answers for a
 * cursor that is not one of its own, which Scramble cannot see through the call. A route behind the `idempotent`
 * middleware gets its required `Idempotency-Key` header and the 400 and 409 that middleware answers (S250), so no
 * action has to repeat them.
 */
final class ProblemResponses extends OperationExtension
{
    public const string CONTENT_TYPE = 'application/problem+json';

    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        $declared = [];

        foreach ($routeInfo->phpDoc()->getThrowsTagValues() as $tag) {
            if ($tag->type instanceof IdentifierTypeNode && in_array(ltrim($tag->type->name, '\\'), ['Problem', Problem::class], true)) {
                [$status, $code] = self::parse($tag->description);
                $declared[$status][] = $code;
            }
        }

        if (self::isList($operation)) {
            $declared[422][] = ProblemCodes::VALIDATION_FAILED;
        }

        if (in_array('idempotent', $routeInfo->route->gatherMiddleware(), true)) {
            $declared[400][] = ProblemCodes::REQUEST_IDEMPOTENCY_KEY_MISSING;
            $declared[409][] = ProblemCodes::REQUEST_IDEMPOTENCY_KEY_REUSED;
            self::addIdempotencyKey($operation);
        }

        foreach ($declared as $status => $codes) {
            $existing = [];
            $errors = false;
            $kept = [];

            foreach ($operation->responses ?? [] as $response) {
                if ($response instanceof Response && (int) $response->code === $status) {
                    $existing = self::codesOf($response);
                    $errors = self::hasErrors($response);

                    continue;
                }
                $kept[] = $response;
            }

            $operation->responses = [...$kept, self::response($status, array_values(array_unique([...$existing, ...$codes])), $errors)];
        }
    }

    /**
     * A @throws description, "<status> <code>": the code must be in ProblemCodes and the status an HTTP error.
     *
     * @return array{int, string}
     */
    public static function parse(string $description): array
    {
        if (preg_match('/\A([45]\d\d)\s+(\S+)/', trim($description), $match) !== 1) {
            throw new LogicException("A @throws Problem line needs \"<status> <code>\"; got [{$description}].");
        }

        if (! in_array($match[2], ProblemCodes::ALL, true)) {
            throw new LogicException("[{$match[2]}] is not listed in ProblemCodes.");
        }

        return [(int) $match[1], $match[2]];
    }

    /**
     * The problem+json response for a status: `type`, `title`, `status`, `code` (one of $codes) and `detail`, plus
     * `errors` (field => messages) for validation.
     *
     * @param  list<string>  $codes
     */
    public static function response(int $status, array $codes, bool $errors = false): Response
    {
        $errors = $errors || in_array(ProblemCodes::VALIDATION_FAILED, $codes, true);

        // Scramble's builders declare no return types, so each is called on its own variable.
        $type = new StringType;
        $type->enum(['about:blank']);
        $title = new StringType;
        $title->setDescription('The status text, such as "Conflict".');
        $statusType = new IntegerType;
        $statusType->enum([$status]);
        $code = new StringType;
        $code->enum($codes);
        $code->setDescription('The stable machine code the app branches on.');
        $detail = new StringType;
        $detail->setDescription("The code's message, in the user's language.");

        $body = new ObjectType;
        $body->addProperty('type', $type);
        $body->addProperty('title', $title);
        $body->addProperty('status', $statusType);
        $body->addProperty('code', $code);
        $body->addProperty('detail', $detail);
        $body->setRequired(['type', 'title', 'status', 'code', 'detail']);

        if ($errors) {
            $messages = new ArrayType;
            $messages->setItems(new StringType);
            $fields = new ObjectType;
            $fields->additionalProperties($messages);
            $fields->setDescription('Each field that failed, with its messages.');
            $body->addProperty('errors', $fields);
        }

        $schema = new Schema;
        $schema->type = $body;

        return Response::make($status)
            ->setDescription(HttpResponse::$statusTexts[$status] ?? 'Error')
            ->setContent(self::CONTENT_TYPE, $schema);
    }

    /** The header the `idempotent` middleware requires, unless the action already declares it. */
    private static function addIdempotencyKey(Operation $operation): void
    {
        foreach ($operation->parameters as $parameter) {
            if ($parameter instanceof Parameter && $parameter->in === 'header' && $parameter->name === 'Idempotency-Key') {
                return;
            }
        }

        $type = new StringType;
        $type->setMin(1);
        $type->setMax(100);
        $schema = new Schema;
        $schema->type = $type;

        $header = Parameter::make('Idempotency-Key', 'header');
        $header->required(true);
        $header->description('One key per attempt, 1 to 100 visible characters; a retry sends the same key and gets the first answer again.');
        $header->setSchema($schema);
        $operation->addParameters([$header]);
    }

    private static function isList(Operation $operation): bool
    {
        foreach ($operation->parameters as $parameter) {
            if ($parameter instanceof Parameter && $parameter->in === 'query' && $parameter->name === 'cursor') {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function codesOf(Response $response): array
    {
        $code = self::body($response)?->properties['code'] ?? null;

        return $code instanceof StringType ? array_values(array_filter($code->enum, is_string(...))) : [];
    }

    private static function hasErrors(Response $response): bool
    {
        return isset(self::body($response)?->properties['errors']);
    }

    private static function body(Response $response): ?ObjectType
    {
        $schema = $response->content[self::CONTENT_TYPE] ?? null;

        return $schema instanceof Schema && $schema->type instanceof ObjectType ? $schema->type : null;
    }
}
