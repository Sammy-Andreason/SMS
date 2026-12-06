<?php

declare(strict_types=1);

namespace App\Platform\Approvals;

use App\Platform\Approvals\Contracts\ApprovalQueue;
use App\Platform\Authorization\AccessContext;
use App\Platform\Modules\ModuleList;
use App\Platform\Settings\RequestMemo;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\RouteAccess;
use Throwable;

/**
 * The approvals inbox's queues (plan M5, E5; manifest `approvals`) for $access: every queue a module declares, of a
 * module that is on in the current school, whose permission $access holds, and whose page they may open (its route is
 * the module's own, "{key}.<name>", and carries `can:`, as SourceLinks asks; otherwise it is left out). Platform names
 * no module: it renders these. A queue counts for the request's own access (the modules' reads ask
 * AccessContext::current()), so an access that is not the request's own has no queue.
 *
 * total() runs on every page (the shell's "Approvals (n)"), so it is cheap: the permission is asked first (no query),
 * then whether the module is on (SchoolModules, remembered for the request), and only then each queue counts, once per
 * request for one school and user (scoped; remembered by school and user, so a test that signs another user in reads
 * theirs). A user with no queue reads nothing; a module that is off counts nothing.
 *
 * A queue whose count fails (a module's table mid-migration) must not break every page: the failure is reported
 * (report()) and that queue is left out for the rest of the request; the others still count.
 */
final class ApprovalQueues implements RequestMemo
{
    /** @var array<string, list<ApprovalQueue>> "school|user" => the queues */
    private array $queues = [];

    /** @var array<string, array<string, int|null>> "school|user" => queue key => count, null for one that failed */
    private array $counts = [];

    public function __construct(private readonly ModuleList $modules, private readonly SchoolModules $schoolModules, private readonly RouteAccess $routes, private readonly CurrentSchool $current) {}

    /**
     * The queues $access may decide, in module order, less any whose count failed this request.
     *
     * @return list<ApprovalQueue>
     */
    public function for(AccessContext $access): array
    {
        $memo = $this->memoKey($access);
        if ($memo === null) {
            return [];
        }
        $this->queues[$memo] ??= $this->resolve($access);

        return array_values(array_filter($this->queues[$memo], fn (ApprovalQueue $queue): bool => ! array_key_exists($queue->key(), $this->counts[$memo] ?? []) || $this->counts[$memo][$queue->key()] !== null));
    }

    /** How many wait for $access in $queue (one of for()'s), counted once per request; null when its count failed. */
    public function count(AccessContext $access, ApprovalQueue $queue): ?int
    {
        $memo = $this->memoKey($access);
        if ($memo === null) {
            return null;
        }
        if (! array_key_exists($queue->key(), $this->counts[$memo] ?? [])) {
            try {
                $this->counts[$memo][$queue->key()] = $queue->count();
            } catch (Throwable $failed) {
                report($failed);
                $this->counts[$memo][$queue->key()] = null;
            }
        }

        return $this->counts[$memo][$queue->key()];
    }

    /** Everything waiting for $access, over every queue they may decide. */
    public function total(AccessContext $access): int
    {
        return array_sum(array_column($this->items($access), 'count'));
    }

    /**
     * Each queue as the inbox and the home card show it: its label, how many wait and its page in the current school.
     * Every queue counts before the list is made, so one that failed is not in it.
     *
     * @return list<array{label: string, count: int, url: string}>
     */
    public function items(AccessContext $access): array
    {
        $items = [];
        foreach ($this->for($access) as $queue) {
            $count = $this->count($access, $queue);
            if ($count !== null) {
                $items[] = ['label' => $queue->label(), 'count' => $count, 'url' => route($queue->url(), ['school' => $this->current->require()])];
            }
        }

        return $items;
    }

    public function forget(): void
    {
        $this->queues = [];
        $this->counts = [];
    }

    /** @return list<ApprovalQueue> */
    private function resolve(AccessContext $access): array
    {
        $queues = [];
        foreach ($this->modules->all as $manifest) {
            foreach ($manifest->approvals as $class) {
                $queue = app($class);
                // The permission first (no query), then the module (remembered), then the page (no query).
                if ($queue instanceof ApprovalQueue && $access->can($queue->permission()) && $this->schoolModules->isOn($manifest->key)
                    && str_starts_with($queue->url(), $manifest->key.'.') && $this->routes->mayOpen($queue->url())) {
                    $queues[] = $queue;
                }
            }
        }

        return $queues;
    }

    /** "school|user" for the request's own $access in a current school; null otherwise (no queue). */
    private function memoKey(AccessContext $access): ?string
    {
        $school = $this->current->id();

        return $school === null || AccessContext::current()?->userId !== $access->userId ? null : $school.'|'.$access->userId;
    }
}
