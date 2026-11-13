<?php

declare(strict_types=1);

namespace App\Modules\People;

use App\Modules\People\Authorization\StaffRoles;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\Contracts\StaffRoleSource;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class PeopleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(StaffRoleSource::class, StaffRoles::class);
    }

    public function boot(): void
    {
        // Stable audit subject names (merged into the map; never class names).
        Relation::morphMap([
            'people.staff' => Staff::class,
            'people.staff_role' => StaffRole::class,
            'people.guardian' => Guardian::class,
            'people.student' => Student::class,
        ]);

        // `composer test` names this path explicitly, because migrate --path ignores loaded paths.
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
