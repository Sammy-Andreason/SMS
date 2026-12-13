<?php

declare(strict_types=1);

namespace App\Platform\Http\Idempotency;

use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Tenancy\CurrentSchool;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The `idempotent` route middleware (ARCHITECTURE 7) for a state-changing, non-create POST inside the `school` group.
 * It runs after the route's `can:` (bootstrap/app.php's priority list), so a role without the permission is refused
 * before any key is read or stored.
 *
 *  - The `Idempotency-Key` header is required: 1 to 100 visible ASCII characters, or 400 request.idempotency_key_missing.
 *  - A key belongs to (school, user, key). The request's hash is sha256 of its method, route name, path and canonical
 *    JSON body (keys sorted), so the same key on another record's URL is not a replay of the first.
 *  - The first request inserts its key row, holds it locked, runs, and stores its status and body (2xx and 4xx) in the
 *    same transaction as the work (the action's own transaction is a savepoint inside it). A 5xx rolls the key and the
 *    work back, so a retry runs again. The key lives EXPIRES_HOURS.
 *  - A replay with the same hash gets the stored response with `Idempotent-Replay: true`; a different hash is 409
 *    request.idempotency_key_reused.
 *  - Two first requests at once: the second's insert waits on the first's uncommitted row, then finds it and replays.
 */
final class Idempotent
{
    public const string HEADER = 'Idempotency-Key';

    public const string REPLAY_HEADER = 'Idempotent-Replay';

    public const int EXPIRES_HOURS = 24;

    private const string KEY_PATTERN = '/\A[\x21-\x7E]{1,100}\z/';

    public function __construct(private readonly CurrentSchool $school) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->headers->get(self::HEADER);

        if (! is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new Problem(400, ProblemCodes::REQUEST_IDEMPOTENCY_KEY_MISSING);
        }

        $userId = $request->user()?->getAuthIdentifier();
        $schoolId = $this->school->id();

        if (! is_string($userId) || $schoolId === null) {
            throw new LogicException('The idempotent middleware runs only on signed-in routes inside the school group.');
        }

        $hash = self::hash($request);

        try {
            // The key's connection, not the DB facade (kept out of Http: ArchitectureTest), as CreatesWithClientId does.
            return (new IdempotencyKey)->getConnection()->transaction(fn (): Response => $this->once($request, $next, $schoolId, $userId, $key, $hash));
        } catch (ServerErrorRolledBack $rolledBack) {
            return $rolledBack->response;
        }
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    private function once(Request $request, Closure $next, string $schoolId, string $userId, string $key, string $hash): Response
    {
        $now = now();

        IdempotencyKey::query()->insertOrIgnore([
            'id' => Str::uuid7()->toString(),
            'school_id' => $schoolId,
            'user_id' => $userId,
            'key' => $key,
            'request_hash' => $hash,
            'expires_at' => $now->copy()->addHours(self::EXPIRES_HOURS),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $row = IdempotencyKey::query()->where('user_id', $userId)->where('key', $key)->lockForUpdate()->firstOrFail();

        if ($row->response_status !== null && $row->expires_at->isFuture()) {
            return $this->replay($row, $hash);
        }

        if ($row->response_status !== null || $row->request_hash !== $hash) {
            // An expired key, used again before the prune removed it: a new first request. Its stored answer is
            // overwritten below, or rolled back with this change if the work fails.
            $row->forceFill(['request_hash' => $hash, 'expires_at' => $now->copy()->addHours(self::EXPIRES_HOURS)])->save();
        }

        $response = $next($request);

        if ($response->getStatusCode() >= 500) {
            throw new ServerErrorRolledBack($response);
        }

        $content = $response->getContent();
        $row->forceFill([
            'response_status' => $response->getStatusCode(),
            'response_body' => is_string($content) ? $content : '',
            'response_content_type' => $response->headers->get('Content-Type'),
        ])->save();

        return $response;
    }

    private function replay(IdempotencyKey $row, string $hash): Response
    {
        if (! hash_equals($row->request_hash, $hash)) {
            throw new Problem(409, ProblemCodes::REQUEST_IDEMPOTENCY_KEY_REUSED);
        }

        return new Response($row->response_body, $row->response_status ?? throw new LogicException('Only an answered key is replayed.'), array_filter([
            'Content-Type' => $row->response_content_type,
            self::REPLAY_HEADER => 'true',
        ], is_string(...)));
    }

    private static function hash(Request $request): string
    {
        $route = $request->route();
        $name = $route instanceof Route ? ($route->getName() ?? $route->uri()) : '';
        $body = $request->isJson() ? $request->json()->all() : $request->request->all();

        return hash('sha256', implode("\n", [
            $request->getMethod(),
            $name,
            $request->path(),
            json_encode(self::canonical($body), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]));
    }

    /** Objects with their keys sorted, at every depth; lists keep their order. */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::canonical(...), $value);

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
