<?php

declare(strict_types=1);

namespace App\Platform\Http\OpenApi;

use App\Platform\Http\FieldError;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Http\RenderProblems;
use Dedoc\Scramble\Support\ExceptionToResponseExtensions\HttpExceptionToResponseExtension;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The errors Scramble infers from an action (validation, sign-in, permission, not found, HTTP exceptions), described
 * as RenderProblems answers them: application/problem+json with the code it gives, never Laravel's default
 * `{"message"}`. Registered after Scramble's own, so it wins for these types. A Problem is described only where the
 * action declares it (`@throws Problem <status> <code>`, ProblemResponses), since its status and code are not
 * known from its type.
 */
final class ProblemExceptions extends HttpExceptionToResponseExtension
{
    public function shouldHandle(Type $type): bool
    {
        if (! $type instanceof ObjectType) {
            return false;
        }

        foreach ([ValidationException::class, FieldError::class, AuthenticationException::class, AuthorizationException::class, RecordsNotFoundException::class, HttpException::class] as $class) {
            if ($type->isInstanceOf($class)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  ObjectType  $type
     */
    public function toResponse(Type $type): ?Response
    {
        return match (true) {
            $type->isInstanceOf(Problem::class) => null,
            $type->isInstanceOf(ValidationException::class), $type->isInstanceOf(FieldError::class) => ProblemResponses::response(422, [ProblemCodes::VALIDATION_FAILED]),
            $type->isInstanceOf(AuthenticationException::class) => ProblemResponses::response(401, [ProblemCodes::AUTH_UNAUTHENTICATED]),
            $type->isInstanceOf(AuthorizationException::class) => self::forStatus(403),
            $type->isInstanceOf(ModelNotFoundException::class), $type->isInstanceOf(RecordsNotFoundException::class), $type->isInstanceOf(NotFoundHttpException::class) => self::forStatus(404),
            default => self::forHttp($this->getResponseCode(null, $type)),
        };
    }

    private static function forHttp(?int $status): ?Response
    {
        return $status === null ? null : self::forStatus($status);
    }

    /** The problem RenderProblems makes of an HTTP error with this status. */
    private static function forStatus(int $status): Response
    {
        return ProblemResponses::response($status, [RenderProblems::problemFor(new HttpException($status))->problemCode]);
    }
}
