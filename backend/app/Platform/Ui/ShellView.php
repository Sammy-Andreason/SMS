<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Tenancy\Models\School;

final readonly class ShellView
{
    /**
     * @param  list<array{label: string, url: string, icon: string, active: bool}>  $items
     */
    public function __construct(
        public School $school,
        public ?string $logoUrl,
        public string $schoolInitials,
        public array $items,
        public string $personName,
        public string $personInitials,
        public bool $canSwitchSchool,
        public ?string $ownerAreaUrl = null,
    ) {}
}
