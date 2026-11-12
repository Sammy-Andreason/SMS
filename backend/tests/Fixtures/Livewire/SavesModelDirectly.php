<?php

declare(strict_types=1);

namespace Tests\Fixtures\Livewire;

use Livewire\Component;
use Tests\Fixtures\Models\FixtureParent;

/** Canary: a component that writes a model itself instead of calling an Action. */
class SavesModelDirectly extends Component
{
    public function save(): void
    {
        $model = new FixtureParent;
        $model->name = 'direct';
        $model->save();
    }

    public function render(): string
    {
        return '<div></div>';
    }
}
