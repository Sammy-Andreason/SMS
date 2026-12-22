<?php

declare(strict_types=1);

use App\Modules\Payables\Approvals\BillsQueue;
use App\Modules\Payables\Approvals\HighBillsQueue;
use App\Modules\Payables\Models\Bill;
use App\Platform\Approvals\Approvable;
use App\Platform\Approvals\Contracts\ApprovalQueue;
use App\Platform\Modules\ModuleList;
use Illuminate\Routing\Router;
use Tests\Support\ModelWalker;

/*
 * The approvals inbox (plan M5, E5) lists a queue per approvable type: a new approvable model cannot be left out of it,
 * and every queue leads to a page of its own module's that carries a permission.
 */

/**
 * Every registered queue class, with the key of the module that declares it.
 *
 * @return array<class-string<ApprovalQueue>, string>
 */
function aqQueues(): array
{
    $queues = [];
    foreach (app(ModuleList::class)->all as $manifest) {
        foreach ($manifest->approvals as $class) {
            $queues[$class] = $manifest->key;
        }
    }

    return $queues;
}

/**
 * The models split between queues by what decides them, each pinned to exactly its queues (pilot plan B1.3, N3, R15): a
 * bill above the principal's limit waits in the director's queue, every other in the principal's. Every model not
 * named here belongs to exactly one queue.
 *
 * @return array<class-string<Approvable>, list<class-string<ApprovalQueue>>>
 */
function aqSplit(): array
{
    return [Bill::class => [BillsQueue::class, HighBillsQueue::class]];
}

it('every approvable model belongs to one inbox queue', function (): void {
    $owners = [];
    foreach (array_keys(aqQueues()) as $class) {
        expect(defined($class.'::MODELS'))->toBeTrue("{$class} declares no MODELS");
        $models = constant($class.'::MODELS');
        expect(is_array($models) && $models !== [])->toBeTrue("{$class}'s MODELS lists none");
        foreach (is_array($models) ? $models : [] as $model) {
            $model = is_string($model) && is_subclass_of($model, Approvable::class) ? $model : throw new LogicException("{$class} lists a model that is not Approvable");
            $owners[$model][] = $class;
        }
    }

    $approvable = array_values(array_filter(ModelWalker::models(ModelWalker::APP), fn (string $class): bool => is_subclass_of($class, Approvable::class)));
    expect($approvable)->not->toBeEmpty();
    foreach ($approvable as $model) {
        if (array_key_exists($model, aqSplit())) {
            expect($owners[$model] ?? [])->toBe(aqSplit()[$model], "{$model} must belong to exactly its pinned queues");

            continue;
        }
        expect($owners[$model] ?? [])->toHaveCount(1, "{$model} must belong to exactly one approvals queue");
    }
    // A split model that stopped being approvable would leave a stale pin.
    expect(array_diff(array_keys(aqSplit()), $approvable))->toBe([]);
});

it('every queue is one key, and leads to a page of its own module that carries a permission', function (): void {
    $router = app(Router::class);
    $keys = [];
    foreach (aqQueues() as $class => $module) {
        $queue = app($class);
        expect($queue)->toBeInstanceOf(ApprovalQueue::class);
        /** @var ApprovalQueue $queue */
        $keys[] = $queue->key();
        expect($queue->key())->toStartWith($module.'.')
            ->and($queue->url())->toStartWith($module.'.');
        $route = $router->getRoutes()->getByName($queue->url());
        expect($route)->not->toBeNull()
            ->and(collect($route?->gatherMiddleware() ?? [])->contains(fn (mixed $middleware): bool => is_string($middleware) && $middleware === 'can:'.$queue->permission()))->toBeTrue("{$class}'s page is not on can:{$queue->permission()}");
    }
    expect($keys)->toBe(array_values(array_unique($keys)));
});
