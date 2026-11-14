<?php

declare(strict_types=1);

namespace Tests\Fixtures\Livewire\Forms;

use Livewire\Attributes\Validate;
use Livewire\Form;

class FixtureThingForm extends Form
{
    #[Validate('required|min:3')]
    public string $name = '';

    public string $phone = '';

    public string $email = '';

    public string $joined = '';

    public string $kind = '';

    public string $notes = '';

    /** @var list<string> */
    public array $tags = [];

    public bool $active = false;
}
