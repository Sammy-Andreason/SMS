<?php

declare(strict_types=1);

namespace App\Providers;

use App\Platform\Database\BlueprintMacros;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(CurrentSchool::class);

        foreach (ModuleRegistry::all() as $manifest) {
            $this->app->register($manifest->provider);
        }
    }

    public function boot(): void
    {
        BlueprintMacros::register();

        // A new database session starts without app.school_id; put the current school back.
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $this->app->make(CurrentSchool::class)->reapplyTo($event);
        });
    }
}
