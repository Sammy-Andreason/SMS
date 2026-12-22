<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Tenancy\Models\School;

final readonly class ShellView
{
    /**
     * @param  list<array{label: string, url: string, icon: string, active: bool, group: string, counts: bool}>  $items  in heading order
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

    /**
     * The entries under their headings (live test M14), each heading once, in order: its words and its entries.
     *
     * @return list<array{label: string, items: list<array{label: string, url: string, icon: string, active: bool, group: string, counts: bool}>}>
     */
    public function groups(): array
    {
        $groups = [];
        foreach ($this->items as $item) {
            $groups[$item['group']] ??= ['label' => (string) __('ui.nav.group.'.$item['group']), 'items' => []];
            $groups[$item['group']]['items'][] = $item;
        }

        return array_values($groups);
    }
}
