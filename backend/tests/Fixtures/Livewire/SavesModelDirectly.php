<?php

declare(strict_types=1);

namespace Tests\Fixtures\Livewire;

use Livewire\Component;
use Tests\Fixtures\Models\FixtureParent;

/**
 * Canary: a component that writes models itself instead of calling an Action, one method per idiom
 * family the Livewire write rule must report. Never rendered or called.
 */
class SavesModelDirectly extends Component
{
    public function plainSave(): void
    {
        $model = new FixtureParent;
        $model->name = 'direct';
        $model->save();
    }

    public function staticCreate(): void
    {
        FixtureParent::create(['name' => 'static']);
    }

    public function createThroughQuery(): void
    {
        FixtureParent::query()->create(['name' => 'chained']);
    }

    public function createThroughRelation(FixtureParent $parent): void
    {
        $parent->children()->create(['name' => 'child']);
    }

    public function firstOrCreateThroughQuery(): void
    {
        FixtureParent::query()->where('name', 'x')->firstOrCreate(['name' => 'x']);
    }

    public function quietWrites(FixtureParent $parent): void
    {
        $parent->saveQuietly();
        $parent->updateQuietly(['name' => 'quiet']);
        $parent->deleteQuietly();
    }

    public function staticDestroy(): void
    {
        FixtureParent::destroy('some-id');
    }

    public function pivotWrites(FixtureParent $parent): void
    {
        $parent->siblings()->attach('some-id');
        $parent->siblings()->sync(['some-id']);
        $parent->siblings()->detach('some-id');
    }

    public function render(): string
    {
        return '<div></div>';
    }
}
