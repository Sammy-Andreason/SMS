<?php

declare(strict_types=1);

namespace App\Modules\Website;

use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class WebsiteServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // The Website staff screens' views (`website::livewire.*`), and Livewire's name for this module's screens.
        $this->loadViewsFrom(__DIR__.'/Resources/views', 'website');
        Livewire::addNamespace('website', classNamespace: 'App\\Modules\\Website\\Livewire');
    }
}
