<?php

declare(strict_types=1);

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

    $approvable = array_values(array_filter(ModelWalker::tenantModels(ModelWalker::APP), fn (string $class): bool => is_subclass_of($class, Approvable::class)));
    expect($approvable)->not->toBeEmpty();
    foreach ($approvable as $model) {
        expect($owners[$model] ?? [])->toHaveCount(1, "{$model} must belong to exactly one approvals queue");
    }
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
