<?php

declare(strict_types=1);

namespace App\Platform\Http;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The API's only list shape: `?cursor=&limit=`, ordered by id (UUIDv7, so by creation time), answered as
 * `{"data": [...], "meta": {"next_cursor": string|null}}`. The cursor is an opaque base64url of the last id
 * on the page. No offset pagination. With `$newestFirst` the order is by id descending and the cursor moves to older
 * rows (an inbox, a history).
 */
final class CursorPage
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query  already scoped to what the caller may see
     * @param  class-string<JsonResource>  $resource
     */
    public static function respond(Builder $query, Request $request, string $resource, int $default = 50, int $max = 100, bool $newestFirst = false): JsonResponse
    {
        // The query string only: a body `limit` or `cursor` is never read. An empty `?limit=` means the default.
        $params = Validator::make($request->query(), [
            'limit' => ['nullable', 'integer', 'min:1'],
            'cursor' => ['nullable', 'string', 'max:128'],
        ])->validate();

        $limit = is_numeric($params['limit'] ?? null) ? min($max, (int) $params['limit']) : $default;
        $after = self::decode($params['cursor'] ?? null);
        $key = $query->getModel()->getQualifiedKeyName();

        $rows = $query->reorder()
            ->orderBy($key, $newestFirst ? 'desc' : 'asc')
            ->when($after !== null, fn (Builder $q) => $q->where($key, $newestFirst ? '<' : '>', $after))
            ->limit($limit + 1)
            ->get();

        $next = null;

        if ($rows->count() > $limit) {
            $rows = $rows->take($limit);
            $last = $rows->last()?->getKey();
            $next = is_string($last) ? self::encode($last) : null;
        }

        return new JsonResponse([
            'data' => $resource::collection($rows)->resolve($request),
            'meta' => ['next_cursor' => $next],
        ]);
    }

    public static function encode(string $id): string
    {
        return rtrim(strtr(base64_encode($id), '+/', '-_'), '=');
    }

    private static function decode(mixed $cursor): ?string
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }

        $id = is_string($cursor) ? base64_decode(strtr($cursor, '-_', '+/'), true) : false;

        // A decoded value goes into a uuid comparison; anything else would be a database error, not a 422.
        if (! is_string($id) || ! Str::isUuid($id)) {
            throw ValidationException::withMessages(['cursor' => [__('api.cursor_invalid')]]);
        }

        return $id;
    }
}
