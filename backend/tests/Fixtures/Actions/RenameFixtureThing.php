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

        // A field the screen has no input for.
        if ($name === 'elsewhere') {
            throw new FieldError('joined_on', 'school.forbidden');
        }

        $this->saved[] = $name;
    }
}
