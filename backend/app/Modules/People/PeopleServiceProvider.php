<?php

declare(strict_types=1);

namespace App\Modules\People;

use App\Modules\People\Actions\SettleLeavingDays;
use App\Modules\People\Authorization\ParentRoles;
use App\Modules\People\Authorization\RoleHolders;
use App\Modules\People\Authorization\StaffNames;
use App\Modules\People\Authorization\StaffRoles;
use App\Modules\People\Console\ExpireStudentImportsCommand;
use App\Modules\People\Contracts\EnrolmentChangeGate;
use App\Modules\People\Contracts\LeavingDayWatcher;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffBankAccount;
use App\Modules\People\Models\StaffDocument;
use App\Modules\People\Models\StaffPosition;
use App\Modules\People\Models\StaffRole;
use App\Modules\People\Models\Student;
use App\Modules\People\Models\StudentEmergencyContact;
use App\Modules\People\Models\StudentImport;
use App\Modules\People\Models\StudentQuestionnaire;
use App\Modules\People\Owner\CreateFirstAdmin;
use App\Modules\People\Support\AllowEnrolmentChange;
use App\Modules\People\Support\Audiences;
use App\Modules\People\Support\CidHasher;
use App\Modules\People\Support\CountActiveStudents;
use App\Modules\People\Support\FacilitatorsFromStaff;
use App\Modules\People\Support\NoLeavingDayWatcher;
use App\Modules\People\Support\PlacementsInSections;
use App\Modules\School\Contracts\ClassFacilitators;
use App\Modules\School\Contracts\SectionPlacements;
use App\Platform\Authorization\Contracts\ParentRoleSource;
use App\Platform\Authorization\Contracts\RoleHolders as RoleHoldersContract;
use App\Platform\Authorization\Contracts\StaffNames as StaffNamesContract;
use App\Platform\Authorization\Contracts\StaffRoleSource;
use App\Platform\Notifications\Contracts\ActiveStudentCount;
use App\Platform\Notifications\Contracts\Audiences as AudiencesContract;
use App\Platform\Owner\Contracts\FirstAdminCreator;
use App\Platform\Tenancy\Events\SchoolEntered;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class PeopleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(StaffRoleSource::class, StaffRoles::class);
        $this->app->bind(ParentRoleSource::class, ParentRoles::class);
        $this->app->bind(StaffNamesContract::class, StaffNames::class);
        // The Roles screen counts holders, and a role still held is not deleted.
        $this->app->bind(RoleHoldersContract::class, RoleHolders::class);
        // School asks before it voids a section; People holds the placements.
        $this->app->bind(SectionPlacements::class, PlacementsInSections::class);
        // School's section form picks a class facilitator from People's staff.
        $this->app->bind(ClassFacilitators::class, FacilitatorsFromStaff::class);
        // The owner panel's new school gets its first admin as a staff record.
        $this->app->bind(FirstAdminCreator::class, CreateFirstAdmin::class);
        // The default SMS cap is a rate per active student (ruling R3).
        $this->app->bind(ActiveStudentCount::class, CountActiveStudents::class);
        // The Notifier's "whom to tell": a student's family, a staff member, the principals (S13).
        $this->app->bind(AudiencesContract::class, Audiences::class);
        // Voiding an enrolment is allowed unless a module that hangs records on it binds its own gate (Fees does).
        // bindIf: the modules register in directory order (ModuleRegistry), so Fees' binding comes first.
        $this->app->bindIf(EnrolmentChangeGate::class, AllowEnrolmentChange::class);
        // A leaving day changed or cancelled is told to whoever acted on it (Fees does, and binds first).
        $this->app->bindIf(LeavingDayWatcher::class, NoLeavingDayWatcher::class);

        $this->commands([ExpireStudentImportsCommand::class]);
    }

    public function boot(): void
    {
        // A leaving day recorded in advance that has passed becomes a leaving the next time the school is entered, before
        // anything is read for it. A failure is reported and the request goes on: the student is settled at the next one.
        Event::listen(SchoolEntered::class, function (): void {
            rescue(fn (): int => $this->app->make(SettleLeavingDays::class)->handle());
        });

        // The staff screens' views (`people::livewire.*`).
        $this->loadViewsFrom(__DIR__.'/Resources/views', 'people');
        // Livewire names this module's screens `people::...`, so a folder's `Index` component maps back to its class
        // (the name Livewire derives from the class alone drops `.index` and then cannot find it again).
        Livewire::addNamespace('people', classNamespace: 'App\\Modules\\People\\Livewire');

        // A missing CID key would otherwise show only when the first CID is saved, as a failed student save.
        if ($this->app->isProduction()) {
            CidHasher::assertConfigured();
        }

        // Stable audit subject names (merged into the map; never class names).
        Relation::morphMap([
            'people.staff' => Staff::class,
            'people.staff_role' => StaffRole::class,
            'people.staff_position' => StaffPosition::class,
            'people.staff_bank_account' => StaffBankAccount::class,
            'people.staff_document' => StaffDocument::class,
            'people.guardian' => Guardian::class,
            'people.student' => Student::class,
            'people.guardian_student' => GuardianStudent::class,
            'people.enrolment' => Enrolment::class,
            'people.enrolment_placement' => EnrolmentPlacement::class,
            'people.student_emergency_contact' => StudentEmergencyContact::class,
            'people.student_questionnaire' => StudentQuestionnaire::class,
            'people.student_import' => StudentImport::class,
        ]);
    }
}
