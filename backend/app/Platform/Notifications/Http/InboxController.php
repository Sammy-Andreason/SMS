<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Http;

use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Http\CursorPage;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Notifications\Models\InboxNotification;
use App\Platform\Tenancy\Models\School;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The app inbox in one school: the notices addressed to the records the user is bound to there (as a parent, staff
 * or a student; InboxNotification::addressedTo). Marking read needs no Idempotency-Key: doing it twice is doing it
 * once (S18).
 */
#[Group('Inbox')]
final class InboxController
{
    /**
     * My inbox here.
     *
     * The notices addressed to me in this school, newest first: a page of `limit` (default 50, at most 100) with
     * `meta.next_cursor` for older ones.
     *
     * @response array{data: list<array{id: string, type: string, title: string, body: string, target_kind: string, target_id: string|null, student_id: string|null, read: bool, created_at: string}>, meta: array{next_cursor: string|null}}
     */
    #[QueryParameter('limit', 'How many to return: 50 unless given, at most 100.', type: 'int')]
    #[QueryParameter('cursor', 'The `meta.next_cursor` of the page before; none for the first page.', type: 'string')]
    public function index(Request $request): JsonResponse
    {
        $query = InboxNotification::query()->addressedTo(self::access());

        return CursorPage::respond($query, $request, InboxResource::class, newestFirst: true);
    }

    /**
     * How many of my notices here are unread.
     *
     * @response array{unread: int}
     */
    public function unreadCount(): JsonResponse
    {
        return new JsonResponse(['unread' => InboxNotification::query()->addressedTo(self::access())->whereNull('read_at')->count()]);
    }

    /**
     * Mark one notice read.
     *
     * A notice already read stays as it was. One that is not addressed to me answers 404, as if it did not exist.
     * Support, which has no inbox, gets 204 and nothing changes.
     *
     * @param  School  $school  bound by the route (the tenant middleware has already made it current)
     *
     * @throws Problem 404 resource.not_found
     */
    public function read(School $school, InboxNotification $notification): Response
    {
        $access = self::access();

        // Support (a platform owner under a grant) holds the permission but is no recipient: it has no inbox, and
        // marking a notice there changes nothing (S125). Someone else's notice is still never marked.
        if ($access->isSupportOnly()) {
            return response()->noContent();
        }

        $mine = InboxNotification::query()->addressedTo($access)->whereKey($notification->getKey())->first();
        if ($mine === null) {
            throw new Problem(404, ProblemCodes::RESOURCE_NOT_FOUND);
        }

        if ($mine->read_at === null) {
            $mine->read_at = now();
            $mine->save();
        }

        return response()->noContent();
    }

    /** Mark all my notices here read. */
    public function readAll(): Response
    {
        InboxNotification::query()->addressedTo(self::access())->whereNull('read_at')->update(['read_at' => now()]);

        return response()->noContent();
    }

    private static function access(): AccessContext
    {
        return AccessContext::require(PermissionRegistry::INBOX_VIEW);
    }
}
