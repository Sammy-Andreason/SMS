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

/**
 * The approvals inbox's queues (plan M5, E5; manifest `approvals`): every queue a module declares, of a module that is
 * on in the current school, whose permission the signed-in user holds, and whose page they may open (its route is the
 * module's own, "{key}.<name>", and carries `can:`, as SourceLinks asks; otherwise it is left out). Platform names no
 * module: it renders these.
 *
 * total() runs on every page (the shell's "Approvals (n)"), so it is cheap: the permission is asked first (no query),
 * then whether the module is on (SchoolModules, remembered for the request), and only then each queue counts, once per
 * request for one school and user (scoped; remembered by school and user, so a test that signs another user in reads
 * theirs). A user with no queue reads nothing; a module that is off counts nothing.
 */
final class ApprovalQueues implements RequestMemo
{
    /** @var array<string, list<ApprovalQueue>> "school|user" => the queues */
    private array $queues = [];

    /** @var array<string, array<string, int>> "school|user" => queue key => count */
    private array $counts = [];

    public function __construct(private readonly ModuleList $modules, private readonly SchoolModules $schoolModules, private readonly RouteAccess $routes, private readonly CurrentSchool $current) {}

    /**
     * The queues the signed-in user may decide, in module order.
     *
     * @return list<ApprovalQueue>
     */
    public function for(): array
    {
        $memo = $this->memoKey();
        if ($memo === null) {
            return [];
        }

        return $this->queues[$memo] ??= $this->resolve();
    }

    /** How many wait for the signed-in user in $queue (one of for()'s), counted once per request. */
    public function count(ApprovalQueue $queue): int
    {
        $memo = $this->memoKey();
        if ($memo === null) {
            return 0;
        }

        return $this->counts[$memo][$queue->key()] ??= $queue->count();
    }

    /** Everything waiting for the signed-in user, over every queue they may decide. */
    public function total(): int
    {
        $total = 0;
        foreach ($this->for() as $queue) {
            $total += $this->count($queue);
        }

        return $total;
    }

    /**
     * Each queue as the inbox and the home card show it: its label, how many wait and its page in the current school.
     *
     * @return list<array{label: string, count: int, url: string}>
     */
    public function items(): array
    {
        $school = $this->current->require();

        return array_map(fn (ApprovalQueue $queue): array => [
            'label' => $queue->label(),
            'count' => $this->count($queue),
            'url' => route($queue->url(), ['school' => $school]),
        ], $this->for());
    }

    public function forget(): void
    {
        $this->queues = [];
        $this->counts = [];
    }

    /** @return list<ApprovalQueue> */
    private function resolve(): array
    {
        $access = AccessContext::current();
        if ($access === null) {
            return [];
        }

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

    private function memoKey(): ?string
    {
        $access = AccessContext::current();
        $school = $this->current->id();

        return $access === null || $school === null ? null : $school.'|'.$access->userId;
    }
}
