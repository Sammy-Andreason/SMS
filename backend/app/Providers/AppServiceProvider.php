<?php

declare(strict_types=1);

namespace App\Providers;

use App\Platform\Database\BlueprintMacros;
use App\Platform\Identity\Console\MakePlatformOwner;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\Sms\LogSmsSender;
use App\Platform\Identity\Sms\SmsSender;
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
        $this->app->scoped(LoginCodeService::class);
        $this->app->bind(SmsSender::class, fn (): SmsSender => match (config('sms.driver')) {
            // Log texts would put live login codes in storage/logs/sms.log.
            'log' => $this->app->isProduction()
                ? throw new \RuntimeException('The log SMS driver cannot be used in production; configure a real gateway.')
                : new LogSmsSender,
            default => throw new \InvalidArgumentException('Unknown SMS driver.'),
        });

        foreach (ModuleRegistry::all() as $manifest) {
            $this->app->register($manifest->provider);
        }
    }

    public function boot(): void
    {
        BlueprintMacros::register();

        if ($this->app->runningInConsole()) {
            $this->commands([MakePlatformOwner::class]);
        }

        // A new database session starts without app.school_id; put the current school back.
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $this->app->make(CurrentSchool::class)->reapplyTo($event);
        });
    }
}
