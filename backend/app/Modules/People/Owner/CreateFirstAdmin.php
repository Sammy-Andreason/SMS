<?php

declare(strict_types=1);

namespace App\Modules\People\Owner;

use App\Modules\People\Actions\SaveStaff;
use App\Platform\Authorization\Role;
use App\Platform\Owner\Contracts\FirstAdminCreator;

/** The owner panel's new school gets its first school admin as an ordinary staff record (SaveStaff). */
final readonly class CreateFirstAdmin implements FirstAdminCreator
{
    public function __construct(private SaveStaff $saveStaff) {}

    public function create(string $name, ?string $email, ?string $phone): void
    {
        $this->saveStaff->handle(['name' => $name, 'email' => $email, 'phone' => $phone, 'roles' => [Role::SchoolAdmin]]);
    }
}
