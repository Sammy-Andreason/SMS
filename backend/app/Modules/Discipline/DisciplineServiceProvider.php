<?php

declare(strict_types=1);

namespace App\Modules\Discipline;

use App\Modules\Discipline\Models\DisciplineNote;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

/** Discipline's bindings: none (no other module reads discipline notes yet), and its audit subject name. */
class DisciplineServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Stable audit subject names (merged into the map; never class names).
        Relation::morphMap([
            DisciplineNote::TARGET_KIND => DisciplineNote::class,
        ]);
    }
}
