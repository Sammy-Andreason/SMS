<?php

declare(strict_types=1);

use App\Modules\People\Actions\AddStaffDocument;
use App\Modules\People\Actions\ChangeStaffBankAccount;
use App\Modules\People\Actions\ChangeStaffPosition;
use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\Actions\VoidStaffDocument;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffDocument;
use App\Modules\People\Queries\StaffEndReminders;
use App\Modules\People\StaffEndKind;
use App\Platform\Http\FieldError;
use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\Models\UserIdentifier;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\MissingSchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Pdf;

/**
 * What the Phase P mutation run showed no test held (phase P gates): each staff Action needs a school before it reads
 * its input, the position and bank Actions lock the staff row, a void leaves the caller's document as stored, and a
 * reminder's row carries its own timestamps.
 */
afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

function mutantStaff(): Staff
{
    $school = app(CurrentSchool::class)->require();

    return inSchool($school, fn (): Staff => app(SaveStaff::class)->handle(['name' => 'Karma Wangchuk', 'email' => Str::lower((string) Str::ulid()).'@example.com', 'roles' => ['facilitator']]));
}

it('needs a school for every staff Action, before it reads a field', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $staff = mutantStaff();
    $doc = inSchool($a, fn (): StaffDocument => app(AddStaffDocument::class)->handle(
        $staff,
        UploadedFile::fake()->createWithContent('Contract.pdf', Pdf::bytes('contract')),
        ['kind' => 'contract', 'title' => 'Contract'],
    ));
    // Still signed in as the admin, with no school: each refuses for the school, not for its (bad) input.
    app(CurrentSchool::class)->clear();

    expect(fn () => app(SaveStaff::class)->handle(['name' => ''], $staff))->toThrow(MissingSchoolContext::class)
        ->and(fn () => app(ChangeStaffPosition::class)->handle($staff, ['title' => '']))->toThrow(MissingSchoolContext::class)
        ->and(fn () => app(ChangeStaffBankAccount::class)->handle($staff, ['bank' => 'none']))->toThrow(MissingSchoolContext::class)
        ->and(fn () => app(AddStaffDocument::class)->handle($staff, UploadedFile::fake()->create('x.pdf'), ['kind' => 'none']))->toThrow(MissingSchoolContext::class)
        ->and(fn () => app(VoidStaffDocument::class)->handle($doc, ''))->toThrow(MissingSchoolContext::class);
});

it('locks the staff row before a position or bank account is written', function (): void {
    [$a] = twoSchools();
    Carbon::setTestNow('2027-03-10 04:00:00');
    ActsInSchool::setupAdmin($a);
    $staff = mutantStaff();

    $position = lockingSelects(fn () => inSchool($a, fn () => app(ChangeStaffPosition::class)->handle($staff, ['title' => 'Facilitator', 'effective_from' => '2027-03-10'])));
    $bank = lockingSelects(fn () => inSchool($a, fn () => app(ChangeStaffBankAccount::class)->handle($staff, ['bank' => 'bob', 'account_no' => '101234567890', 'effective_from' => '2027-03-10'])));

    foreach ([$position, $bank] as $locks) {
        expect($locks[0] ?? '')->toStartWith('select "id" from "staff" where "staff"."id" = ?')
            ->and($locks[0] ?? '')->toEndWith('for update');
    }
});

it('leaves the caller\'s document as stored after a void', function (): void {
    [$a] = twoSchools();
    Carbon::setTestNow('2027-03-10 04:00:00');
    $admin = ActsInSchool::setupAdmin($a);
    $staff = mutantStaff();
    $doc = inSchool($a, fn (): StaffDocument => app(AddStaffDocument::class)->handle(
        $staff,
        UploadedFile::fake()->createWithContent('Contract.pdf', Pdf::bytes('contract')),
        ['kind' => 'contract', 'title' => 'Contract'],
    ));

    inSchool($a, fn () => app(VoidStaffDocument::class)->handle($doc, 'Uploaded twice'));

    // What is stored, and nothing in it left to save.
    expect([$doc->voided_at?->toIso8601String(), $doc->voided_by_user_id, $doc->void_reason])
        ->toBe([now()->toIso8601String(), $admin->id, 'Uploaded twice'])
        ->and($doc->isDirty())->toBeFalse()
        ->and($doc->getOriginal('void_reason'))->toBe('Uploaded twice');
});

it('writes a reminder with its own id and timestamps', function (): void {
    [$a] = twoSchools();
    $staff = inSchool($a, fn (): Staff => Staff::factory()->create());
    Carbon::setTestNow('2027-01-11 20:00:00');

    expect(inSchool($a, fn (): bool => StaffEndReminders::insertNew($staff->id, StaffEndKind::Contract, '2027-02-11')))->toBeTrue()
        ->and(inSchool($a, fn (): bool => StaffEndReminders::insertNew($staff->id, StaffEndKind::Contract, '2027-02-11')))->toBeFalse();

    $row = inSchool($a, fn (): array => dbRow('select id, sent_at, created_at, updated_at from staff_end_reminders'));
    expect(Str::isUuid($row['id']))->toBeTrue()
        // Read as stored: a missing timestamp is null, never parsed into "now".
        ->and(array_map(fn (mixed $at): ?string => is_string($at) ? CarbonImmutable::parse($at)->toIso8601String() : null, [$row['sent_at'], $row['created_at'], $row['updated_at']]))
        ->toBe(array_fill(0, 3, '2027-01-11T20:00:00+00:00'));
});

it('binds a signed-up user to the staff record whose email is theirs, and unbinds them when it changes', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $pema = UserIdentifier::factory()->create(['type' => IdentifierType::Email, 'value' => 'pema@example.com']);
    $logins = fn (Staff $staff): array => inSchool($a, fn (): array => dbRows(
        'select user_id, matched_on from school_logins where staff_id = ? order by matched_on',
        [$staff->id],
    ));

    $staff = inSchool($a, fn (): Staff => app(SaveStaff::class)->handle(['name' => 'Pema Lhamo', 'email' => 'pema@example.com', 'roles' => ['facilitator']]));
    expect($logins($staff))->toBe([['user_id' => $pema->user_id, 'matched_on' => 'email']]);

    inSchool($a, fn (): Staff => app(SaveStaff::class)->handle(['email' => 'pema.lhamo@example.com'], $staff));
    expect($logins($staff))->toBe([]);
});

it('refuses a taken staff number before it writes anything', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    inSchool($a, fn (): Staff => app(SaveStaff::class)->handle(['name' => 'Karma', 'staff_no' => 'T-001', 'roles' => []]));
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^(insert into|update) "staff"/', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    $refused = null;
    try {
        inSchool($a, fn (): Staff => app(SaveStaff::class)->handle(['name' => 'Pema', 'staff_no' => 'T-001', 'roles' => []]));
    } catch (FieldError $e) {
        $refused = $e->field.'|'.$e->messageKey;
    }

    expect($refused)->toBe('staff_no|people.staff.staff_no_taken')
        ->and($writes)->toBe([]);
});

it('refuses a taken staff number before it even tries to write (Phase L gates: SaveStaff line 114)', function (): void {
    // QueryExecuted fires only for a statement that succeeded, so a write the unique index refused would not show
    // there: listen before each statement runs instead.
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    inSchool($a, fn (): Staff => app(SaveStaff::class)->handle(['name' => 'Karma', 'staff_no' => 'T-001', 'roles' => []]));
    $tried = [];
    DB::connection()->beforeExecuting(function (string $sql) use (&$tried): void {
        if (preg_match('/^(insert into|update) "staff"/', $sql) === 1) {
            $tried[] = $sql;
        }
    });

    expect(refusedWith(fn () => inSchool($a, fn (): Staff => app(SaveStaff::class)->handle(['name' => 'Pema', 'staff_no' => 'T-001', 'roles' => []]))))
        ->toBe('staff_no|people.staff.staff_no_taken')
        ->and($tried)->toBe([]);
});

it('reconciles a staff member\'s logins on every save, even one that changes no contact (Phase L gates: SaveStaff line 130)', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    UserIdentifier::factory()->create(['type' => IdentifierType::Email, 'value' => 'pema@example.com']);
    $staff = inSchool($a, fn (): Staff => app(SaveStaff::class)->handle(['name' => 'Pema Lhamo', 'email' => 'pema@example.com', 'roles' => ['facilitator']]));
    $logins = fn (): int => inSchool($a, fn (): int => count(dbRows('select user_id from school_logins where staff_id = ?', [$staff->id])));
    expect($logins())->toBe(1);

    // The email changed by a write that fires no model event (ReconcilesLogins skips it): the binding is stale.
    inSchool($a, fn () => DB::table('staff')->where('id', $staff->id)->update(['email' => 'pema.lhamo@example.com']));
    expect($logins())->toBe(1);

    // A save that changes only the name brings the bindings in line with the record (read afresh, as a later request
    // would: the model that created it would still count as just created).
    inSchool($a, fn (): Staff => app(SaveStaff::class)->handle(['name' => 'Pema Lhamo Dorji'], Staff::query()->findOrFail($staff->id)));
    expect($logins())->toBe(0);
});
