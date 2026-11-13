<?php

declare(strict_types=1);

namespace App\Platform\Http;

use App\Platform\Tenancy\BelongsToSchool;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Validator;
use LogicException;

/**
 * Creates that accept a client-supplied `id` (UUIDv7), so a retried create is idempotent (ARCHITECTURE 7):
 * the id already in the current school returns that resource with 200; an id taken by a row the school
 * cannot see is 409 resource.id_conflict, and nothing about that row is read or returned. The insert runs in a
 * savepoint, so the primary-key violation does not abort the caller's transaction.
 */
trait CreatesWithClientId
{
    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $modelClass  a school-scoped model (uses BelongsToSchool, or LogicException)
     * @param  class-string<JsonResource>  $resource
     * @param  Closure(TModel): void  $fill  sets the validated attributes (not the id)
     */
    protected function createWithClientId(Request $request, string $modelClass, string $resource, Closure $fill): JsonResponse
    {
        if (! in_array(BelongsToSchool::class, class_uses_recursive($modelClass), true)) {
            throw new LogicException("[{$modelClass}] must use BelongsToSchool: a client id is only looked up in the current school.");
        }

        $id = $this->clientId($request);

        if ($id !== null && ($existing = $modelClass::query()->find($id)) !== null) {
            return $this->clientIdResponse($resource, $existing, $request, 200);
        }

        $model = new $modelClass;
        $fill($model);

        if ($id !== null) {
            $model->setAttribute($model->getKeyName(), $id);
        }

        try {
            $model->getConnection()->transaction(fn (): bool => $model->save());
        } catch (UniqueConstraintViolationException $e) {
            if ($id === null || ! $this->violatesPrimaryKey($e, $model)) {
                throw $e;
            }

            // Visible now: a concurrent retry from the same school won the race. Otherwise another school has it.
            $existing = $modelClass::query()->find($id);

            return $existing !== null
                ? $this->clientIdResponse($resource, $existing, $request, 200)
                : throw new Problem(409, ProblemCodes::RESOURCE_ID_CONFLICT);
        }

        return $this->clientIdResponse($resource, $model, $request, 201);
    }

    private function clientId(Request $request): ?string
    {
        $id = Validator::make($request->only('id'), ['id' => ['nullable', 'uuid:7']])->validate()['id'] ?? null;

        return is_string($id) ? strtolower($id) : null;
    }

    private function violatesPrimaryKey(UniqueConstraintViolationException $e, Model $model): bool
    {
        return $e->columns === [$model->getKeyName()] || $e->index === $model->getTable().'_pkey';
    }

    /**
     * @param  class-string<JsonResource>  $resource
     */
    private function clientIdResponse(string $resource, Model $model, Request $request, int $status): JsonResponse
    {
        return (new $resource($model))->response($request)->setStatusCode($status);
    }
}
