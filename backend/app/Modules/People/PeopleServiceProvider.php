<?php

declare(strict_types=1);

namespace App\Modules\People;

use Illuminate\Support\ServiceProvider;

class PeopleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // `composer test` names this path explicitly, because migrate --path ignores loaded paths.
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
