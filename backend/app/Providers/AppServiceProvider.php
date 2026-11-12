<?php

declare(strict_types=1);

namespace App\Providers;

use App\Platform\Modules\ModuleRegistry;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach (ModuleRegistry::all() as $manifest) {
            $this->app->register($manifest->provider);
        }
    }

    public function boot(): void
    {
        //
    }
}
