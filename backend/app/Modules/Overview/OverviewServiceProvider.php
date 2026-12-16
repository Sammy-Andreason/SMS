<?php

declare(strict_types=1);

namespace App\Modules\Overview;

use App\Modules\Overview\Models\RollCallReminder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

/** Overview's bindings: none (it reads other modules through their contracts, P38); its stable model names. */
class OverviewServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Stable subject names (merged into the map; never class names).
        Relation::morphMap([
            'overview.roll_call_reminder' => RollCallReminder::class,
        ]);
    }
}
