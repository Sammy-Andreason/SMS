<?php

declare(strict_types=1);

namespace App\Platform\Settings;

/** A request-scoped reader that remembers rows it read (Settings, SchoolModules) until told to forget them. */
interface RequestMemo
{
    public function forget(): void;
}
