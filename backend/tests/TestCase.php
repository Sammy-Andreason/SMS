<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\ParallelDatabase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Runs after the application boots and before any test trait opens a
     * database connection, so a parallel process never touches the template.
     */
    protected function refreshApplication(): void
    {
        parent::refreshApplication();

        ParallelDatabase::useFor($this->app);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Pages render without the built Vite manifest (a fresh checkout or CI has none).
        $this->withoutVite();
    }
}
