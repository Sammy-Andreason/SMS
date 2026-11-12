<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Bad;

use Illuminate\Support\ServiceProvider;
use Tests\Fixtures\Modules\Good\Models\Thing;

class BadServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind('bad.thing', fn (): Thing => new Thing);
    }
}
