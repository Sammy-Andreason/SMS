<?php

declare(strict_types=1);

namespace Tests\Fixtures\Actions;

use App\Platform\Http\FieldError;

/** Stands in for a module Action that refuses one field: the name "taken" is taken. */
final class RenameFixtureThing
{
    /** @var list<string> */
    public array $saved = [];

    public function handle(string $name): void
    {
        if ($name === 'taken') {
            throw new FieldError('name', 'school.forbidden');
        }

        $this->saved[] = $name;
    }
}
