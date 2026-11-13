<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\People\Actions\SaveStaff;
use App\Modules\School\Actions\MakeYearCurrent;
use App\Modules\School\Actions\SaveAcademicYear;
use App\Modules\School\Actions\SaveClass;
use App\Modules\School\Actions\SaveSection;
use App\Modules\School\Actions\SaveSubject;
use App\Modules\School\Actions\SyncClassSubjects;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Seeder;
use LogicException;

/**
 * Local development only: one demo school ("dev-school") with a school admin (admin@dev-school.example), 30 more
 * staff, three academic years, a few classes, sections and subjects, all written through the module Actions (so
 * they are audited like real changes). Does nothing if the school already exists.
 *
 *     php artisan db:seed --class=DevSetupSeeder
 */
class DevSetupSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new LogicException('DevSetupSeeder runs only in the local environment.');
        }

        if (School::query()->where('slug', 'dev-school')->exists()) {
            $this->command->info('dev-school exists; nothing to do.');

            return;
        }

        $school = School::query()->create([
            'name' => 'Dev Primary School', 'slug' => 'dev-school', 'timezone' => 'Asia/Thimphu', 'currency' => 'BTN', 'is_active' => true,
        ]);

        app(CurrentSchool::class)->run($school, function (): void {
            $admin = app(SaveStaff::class)->handle(['name' => 'Sonam Wangmo', 'email' => 'admin@dev-school.example', 'staff_no' => 'S-001', 'roles' => ['school_admin']]);

            $staff = [];
            foreach (range(2, 31) as $n) {
                $staff[] = app(SaveStaff::class)->handle([
                    'name' => sprintf('Staff Member %02d', $n),
                    'email' => sprintf('staff%02d@dev-school.example', $n),
                    'staff_no' => sprintf('S-%03d', $n),
                    'roles' => [$n % 5 === 0 ? 'librarian' : 'facilitator'],
                ]);
            }

            $y25 = app(SaveAcademicYear::class)->handle(['name' => '2025', 'starts_on' => '2025-02-01', 'ends_on' => '2025-12-15']);
            app(MakeYearCurrent::class)->handle($y25);
            $y26 = app(SaveAcademicYear::class)->handle(['name' => '2026', 'starts_on' => '2026-02-01', 'ends_on' => '2026-12-15']);
            app(MakeYearCurrent::class)->handle($y26);
            app(SaveAcademicYear::class)->handle(['name' => '2027', 'starts_on' => '2027-02-01', 'ends_on' => '2027-12-15']);

            $subjects = [];
            foreach (['English', 'Dzongkha', 'Mathematics', 'Science', 'Arts'] as $name) {
                $subjects[] = app(SaveSubject::class)->handle(['name' => $name])->id;
            }

            foreach (['PP', 'I', 'II', 'III'] as $position => $name) {
                $class = app(SaveClass::class)->handle(['name' => $name, 'position' => $position]);
                app(SaveSection::class)->handle(['academic_year_id' => $y26->id, 'class_id' => $class->id, 'name' => 'A', 'class_facilitator_staff_id' => $staff[$position]->id]);
                app(SyncClassSubjects::class)->handle($class, $subjects);
            }

            $this->command->info("dev-school seeded; sign in as {$admin->email}.");
        });
    }
}
