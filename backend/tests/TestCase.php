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
}
