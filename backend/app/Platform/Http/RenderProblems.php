<?php

declare(strict_types=1);

namespace App\Platform\Http;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Renders every exception under /api as a Problem. Registered in bootstrap/app.php. The handler has already
 * turned model-not-found and authorisation failures into HTTP exceptions by the time this runs.
 */
final class RenderProblems
{
    public static function register(Exceptions $exceptions): void
    {
        $exceptions->render(fn (Throwable $e, Request $request): ?Response => match (true) {
            // Already a response (middleware short-circuits, abort(response(...))): it goes out as built.
            $e instanceof HttpResponseException => $e->getResponse(),
            self::applies($request) => self::problemFor($e)->toResponse(),
            default => null,
        });
    }

    public static function applies(Request $request): bool
    {
        return $request->is('api', 'api/*');
    }

    public static function problemFor(Throwable $e): Problem
    {
        return match (true) {
            $e instanceof Problem => $e,
            $e instanceof ValidationException => new Problem(422, ProblemCodes::VALIDATION_FAILED, self::messages($e->errors())),
            $e instanceof FieldError => new Problem(422, ProblemCodes::VALIDATION_FAILED, [$e->field => [__($e->messageKey)]]),
            $e instanceof AuthenticationException => new Problem(401, ProblemCodes::AUTH_UNAUTHENTICATED),
            $e instanceof HttpExceptionInterface => self::fromHttp($e),
            default => new Problem(500, ProblemCodes::SERVER_ERROR),
        };
    }

    private static function fromHttp(HttpExceptionInterface $e): Problem
    {
        $status = $e->getStatusCode();

        $code = match (true) {
            $status === 403 => ProblemCodes::SCHOOL_FORBIDDEN,
            $status === 404 => ProblemCodes::RESOURCE_NOT_FOUND,
            $status === 405 => ProblemCodes::REQUEST_METHOD_NOT_ALLOWED,
            $status === 426 => ProblemCodes::APP_UPGRADE_REQUIRED,
            $status === 429 => ProblemCodes::AUTH_TOO_MANY_REQUESTS,
            $status >= 500 => ProblemCodes::SERVER_ERROR,
            default => ProblemCodes::REQUEST_REJECTED,
        };

        // Keep Retry-After, Allow and the like; nothing else from the exception reaches the client.
        $headers = [];
        foreach ($e->getHeaders() as $name => $value) {
            if (is_string($name) && (is_string($value) || is_int($value))) {
                $headers[$name] = (string) $value;
            }
        }

        return new Problem($status >= 400 && $status < 600 ? $status : 500, $code, headers: $headers);
    }

    /**
     * @param  array<array-key, mixed>  $errors
     * @return array<string, list<string>>
     */
    private static function messages(array $errors): array
    {
        $typed = [];

        foreach ($errors as $field => $messages) {
            $typed[(string) $field] = array_values(array_filter(is_array($messages) ? $messages : [$messages], is_string(...)));
        }

        return $typed;
    }
}
