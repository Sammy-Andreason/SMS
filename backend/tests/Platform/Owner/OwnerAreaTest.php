<?php

declare(strict_types=1);

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Modules\People\Models\Student;
use App\Platform\Audit\Models\PlatformAuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Livewire\OtpLogin;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Notifications\SmsUsage;
use App\Platform\Owner\Actions\CreateSchool;
use App\Platform\Owner\Actions\SetSmsCap;
use App\Platform\Owner\Livewire\CreateSchool as CreateSchoolForm;
use App\Platform\Owner\Livewire\Schools;
use App\Platform\Owner\OwnerUsage;
use App\Platform\Owner\SupportGrantsActive;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LivewireHttp;

beforeEach(function (): void {
    Mail::fake();
    fakeSmsInstall();
    app(LoginCodeService::class)->generateCodeUsing(fn (): string => '123456');
});

afterEach(function (): void {
    ActsInSchool::none();
});

/** The owner's school list, rendered for $owner. */
function ownerSchoolsPage(User $owner): string
{
    http()->actingAs($owner);

    return (string) http()->get('/owner')->assertOk()->getContent();
}

it('forbids non-owners from /owner', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $owner = platformOwner();

    // A guest is sent to sign in.
    http()->get('/owner')->assertRedirect('/login');
    http()->get('/owner/schools/create')->assertRedirect('/login');

    // A school admin is staff somewhere, but not the owner.
    http()->actingAs($admin);
    http()->get('/owner')->assertForbidden();
    http()->get('/owner/schools/create')->assertForbidden();

    // Positive control.
    http()->actingAs($owner);
    $snapshot = LivewireHttp::snapshot(http()->get('/owner'));
    http()->get('/owner/schools/create')->assertOk();
    LivewireHttp::call($snapshot, 'sortBy', ['name'])->assertOk();

    // The owner flag is re-read on every Livewire update (EnsurePlatformOwner is persistent middleware).
    $owner->forceFill(['is_platform_owner' => false])->save();
    LivewireHttp::call($snapshot, 'sortBy', ['name'])->assertForbidden();

    // The components refuse on their own too (mount and every write), wherever they are used.
    Auth::guard('web')->setUser($admin);
    Livewire::test(Schools::class)->assertForbidden();
    Livewire::test(CreateSchoolForm::class)->assertForbidden();
});

it('keeps no school set during owner requests', function (): void {
    [$a] = twoSchools();
    $owner = platformOwner();
    grantSupport($a);

    $seen = [];
    DB::listen(function (QueryExecuted $query) use (&$seen): void {
        $seen[] = app(CurrentSchool::class)->id();
    });

    http()->actingAs($owner);
    $snapshot = LivewireHttp::snapshot(http()->get('/owner'));
    LivewireHttp::call($snapshot, 'sortBy', ['name'])->assertOk();
    http()->get('/owner/schools/create')->assertOk();

    expect($seen)->not->toBeEmpty()
        ->and(array_values(array_unique($seen)))->toBe([null])
        ->and(dbSchoolSetting())->toBe('');
});

it('creates a school whose first admin is a staff row and can sign in by OTP', function (): void {
    $owner = platformOwner();
    $users = User::query()->count();

    http()->actingAs($owner);
    $snapshot = LivewireHttp::snapshot(http()->get('/owner/schools/create'));
    LivewireHttp::call($snapshot, 'save', [], [
        'name' => 'Hill View School', 'slug' => 'hill-view', 'timezone' => 'Asia/Thimphu',
        'adminName' => 'Sonam Choden', 'adminEmail' => 'Sonam.Admin@Example.com ', 'adminPhone' => '',
    ])->assertOk()->assertSee('owner');

    $school = School::query()->where('slug', 'hill-view')->sole();
    expect($school->name)->toBe('Hill View School')
        ->and($school->is_active)->toBeTrue()
        ->and($school->timezone)->toBe('Asia/Thimphu');

    // It never creates a user: the admin is a staff record, and the login comes when they prove the contact.
    expect(User::query()->count())->toBe($users);

    $admin = inSchool($school, fn (): Staff => Staff::query()->sole());
    expect($admin->name)->toBe('Sonam Choden')
        ->and($admin->email)->toBe('sonam.admin@example.com')
        ->and(inSchool($school, fn (): array => StaffRole::query()->get()->map(fn (StaffRole $role): string => $role->role->value ?? 'custom')->all()))->toBe(['school_admin']);

    $event = PlatformAuditEvent::query()->where('action', 'owner.school.created')->sole();
    expect($event->school_id_ref)->toBe($school->id)
        ->and($event->actor_user_id)->toBe($owner->id)
        ->and($event->after)->toMatchArray(['name' => 'Hill View School', 'slug' => 'hill-view']);

    // The first admin signs in with a code sent to that email and lands in the new school.
    Auth::guard('web')->logout();
    $login = Livewire::test(OtpLogin::class)->set('identifier', 'sonam.admin@example.com')->call('requestCode');
    app()->terminate();
    $login->call('verify', '123456')->assertRedirect(route('school.home', ['school' => $school]));

    expect(User::query()->count())->toBe($users + 1);
});

it('refuses a school without an admin contact, with a taken slug or a bad timezone, field by field', function (): void {
    $owner = platformOwner();
    $taken = School::factory()->create(['slug' => 'taken-slug']);
    Auth::guard('web')->setUser($owner);

    /** @param  array<string, string>  $fields */
    $form = fn (array $fields): Testable => Livewire::test(CreateSchoolForm::class)
        ->set(['name' => 'New School', 'slug' => 'new-school', 'timezone' => 'Asia/Thimphu', 'adminName' => 'Pema', 'adminEmail' => 'pema@example.com', ...$fields])
        ->call('save');

    $form(['adminEmail' => '', 'adminPhone' => ''])->assertHasErrors(['adminEmail' => [__('owner.school.admin_contact_required')]]);
    $form(['adminPhone' => '12'])->assertHasErrors(['adminPhone']);
    $form(['slug' => $taken->slug])->assertHasErrors(['slug' => [__('owner.school.slug_taken')]]);
    $form(['slug' => 'Not A Slug!'])->assertHasErrors(['slug']);
    $form(['timezone' => 'Mars/Olympus'])->assertHasErrors(['timezone']);
    $form(['name' => ' '])->assertHasErrors(['name']);
    $form(['adminName' => ''])->assertHasErrors(['adminName']);

    // Nothing was written by any refusal.
    expect(School::query()->where('slug', 'new-school')->exists())->toBeFalse()
        ->and(PlatformAuditEvent::query()->count())->toBe(0);

    // A phone alone is enough.
    $saved = $form(['adminEmail' => '', 'adminPhone' => '17123456']);
    $saved->assertHasNoErrors();
    $saved->assertRedirect('/owner');
    expect(School::query()->where('slug', 'new-school')->exists())->toBeTrue();
});

it('creates nothing when the first admin cannot be saved', function (): void {
    $before = School::query()->count();
    Auth::guard('web')->setUser(platformOwner());

    // The school row is written first; a refused admin rolls it back with the audit event.
    expect(refusedWith(fn () => app(CreateSchool::class)->handle('Rolled Back', 'rolled-back', 'Asia/Thimphu', 'Pema', 'not-an-email', null)))
        ->toBe('admin_email|people.staff.email_invalid');

    expect(School::query()->count())->toBe($before)
        ->and(PlatformAuditEvent::query()->count())->toBe(0)
        ->and(app(CurrentSchool::class)->get())->toBeNull();
});

it('shows usage counts but no student names', function (): void {
    [$a, $b] = twoSchools();
    // A name the page escapes, so the row is read as text (this test once flaked on a generated "O'Kon").
    $a->forceFill(['name' => "Hilltop's Own Academy"])->save();
    $owner = platformOwner();

    inSchool($a, function (): void {
        Student::factory()->create(['first_name' => 'Zangmo', 'last_name' => 'Wangchuk-Unique']);
        Student::factory()->create();
        Student::factory()->create(['status' => 'left']);
        Staff::factory()->create(['archived_at' => now()]);
    });
    // Two staff with logins, one of whom signed in lately; a staff record nobody has signed in to.
    $recent = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $stale = ActsInSchool::userWithRole($a, Role::Facilitator);
    inSchool($a, fn () => Staff::factory()->create());
    $recent->forceFill(['last_login_at' => now()->subDays(2)])->save();
    $stale->forceFill(['last_login_at' => now()->subDays(40)])->save();

    $usage = app(OwnerUsage::class)->all();

    expect($usage[$a->id])->toBe(['students' => 2, 'staff' => 3, 'active_users' => 1, 'sms_sent' => 0])
        ->and($usage[$b->id])->toBe(['students' => 0, 'staff' => 0, 'active_users' => 0, 'sms_sent' => 0]);

    $page = ownerSchoolsPage($owner);
    // The row's cells as text: name, address, status, then students, staff and active users.
    // (Entities decoded: a generated school name may hold an apostrophe.)
    $row = trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(tableRowOf($page, $a->id)), ENT_QUOTES | ENT_HTML5)));

    expect(str_starts_with($row, $a->name))->toBeTrue()
        ->and($row)->toContain('Active 2 3 1');
    expect($page)->not->toContain('Zangmo');
    expect($page)->not->toContain('Wangchuk-Unique');
});

it('deactivates and reactivates a school, audited in platform_audit_events', function (): void {
    [$a] = twoSchools();
    $owner = platformOwner();
    $staff = ActsInSchool::userWithRole($a, Role::SchoolAdmin);

    http()->actingAs($owner);
    $snapshot = LivewireHttp::snapshot(http()->get('/owner'));
    $snapshot = LivewireHttp::nextSnapshot(LivewireHttp::call($snapshot, 'askRowAction', ['deactivate', $a->id])->assertOk());
    LivewireHttp::call($snapshot, 'confirmRowAction')->assertOk();

    expect($a->refresh()->is_active)->toBeFalse();
    $event = PlatformAuditEvent::query()->where('action', 'owner.school.deactivated')->sole();
    expect($event->school_id_ref)->toBe($a->id)
        ->and($event->actor_user_id)->toBe($owner->id)
        ->and($event->before)->toBe(['is_active' => true])
        ->and($event->after)->toBe(['is_active' => false]);

    // Its staff are refused while it is inactive.
    http()->actingAs($staff);
    http()->get("/s/{$a->slug}")->assertForbidden();

    http()->actingAs($owner);
    $snapshot = LivewireHttp::snapshot(http()->get('/owner'));
    $snapshot = LivewireHttp::nextSnapshot(LivewireHttp::call($snapshot, 'askRowAction', ['activate', $a->id])->assertOk());
    LivewireHttp::call($snapshot, 'confirmRowAction')->assertOk();

    expect($a->refresh()->is_active)->toBeTrue()
        ->and(PlatformAuditEvent::query()->where('action', 'owner.school.activated')->where('school_id_ref', $a->id)->count())->toBe(1);

    http()->actingAs($staff);
    http()->get("/s/{$a->slug}")->assertOk();
});

it('offers deactivate only on an active school and activate only on an inactive one', function (): void {
    [$a] = twoSchools();
    Auth::guard('web')->setUser(platformOwner());

    Livewire::test(Schools::class)->call('runRowAction', 'activate', $a->id)->assertForbidden();
    expect($a->refresh()->is_active)->toBeTrue()
        ->and(PlatformAuditEvent::query()->count())->toBe(0);
});

it('shows Open school only while a grant is active', function (): void {
    [$a, $b] = twoSchools();
    $owner = platformOwner();
    $open = "/s/{$a->slug}";

    expect(ownerSchoolsPage($owner))->not->toContain($open);

    $grant = grantSupport($a);
    $page = ownerSchoolsPage($owner);
    expect(tableRowOf($page, $a->id))->toContain($open)->toContain(__('owner.schools.open'))
        ->and(tableRowOf($page, $b->id))->not->toContain("/s/{$b->slug}");

    inSchool($a, fn () => $grant->forceFill(['revoked_at' => now()->subMinute()])->save());
    expect(ownerSchoolsPage($owner))->not->toContain($open);

    // Expired (the database's own clock decides which grants the owner list shows).
    grantSupport($a, ['expires_at' => now()->subMinute()]);
    expect(ownerSchoolsPage($owner))->not->toContain($open);
});

it('shows no Open school for a deactivated school, even with a live grant', function (): void {
    [$a] = twoSchools();
    $owner = platformOwner();
    grantSupport($a);
    expect(app(SupportGrantsActive::class)->all())->toHaveKey($a->id);

    $a->forceFill(['is_active' => false])->save();

    expect(app(SupportGrantsActive::class)->all())->not->toHaveKey($a->id)
        ->and(ownerSchoolsPage($owner))->not->toContain("/s/{$a->slug}");
});

it('answers a school that loses a race for its slug as slug_taken, writing nothing', function (): void {
    Auth::guard('web')->setUser(platformOwner());
    // Another request creates a school with the same slug between this one's check and its insert.
    $raced = false;
    School::creating(function (School $school) use (&$raced): void {
        if (! $raced) {
            $raced = true;
            // Quietly: the other request's school would be seeded in its own request, not inside this transaction.
            School::factory()->createQuietly(['slug' => $school->slug]);
        }
    });

    expect(refusedWith(fn () => app(CreateSchool::class)->handle('Raced', 'raced-slug', 'Asia/Thimphu', 'Pema', 'pema@example.com', null)))
        ->toBe('slug|owner.school.slug_taken');
    expect($raced)->toBeTrue()
        ->and(PlatformAuditEvent::query()->count())->toBe(0);
});

/** The row's cells as text, whitespace collapsed. */
function ownerRowText(string $page, School $school): string
{
    return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(tableRowOf($page, $school->id)), ENT_QUOTES | ENT_HTML5)));
}

it('the owner panel shows SMS sent, in messages', function (): void {
    [$a, $b] = twoSchools();
    $owner = platformOwner();
    inSchool($a, function (): void {
        $usage = app(SmsUsage::class);
        $now = app(SchoolClock::class)->now();
        DB::transaction(function () use ($usage, $now): void {
            // Two messages, of five segments and two: the panel counts messages, as the cap does.
            $usage->record(5, Money::chhetrum(100), $now);
            $usage->record(2, Money::zero(), $now);
            // Last month is not this month's count.
            $usage->record(40, Money::zero(), $usage->monthOf($now)->subDay());
        });
    });

    $usage = app(OwnerUsage::class)->all();
    expect($usage[$a->id]['sms_sent'])->toBe(2)
        ->and($usage[$b->id]['sms_sent'])->toBe(0);

    $page = ownerSchoolsPage($owner);
    expect($page)->toContain(e(__('owner.schools.sms_sent')))
        ->and(ownerRowText($page, $a))->toContain('Active 0 0 0 2')
        ->and(ownerRowText($page, $b))->toContain('Active 0 0 0 0');
});

it('the owner sets a school\'s SMS cap, audited in platform_audit_events', function (): void {
    [$a] = twoSchools();
    $owner = platformOwner();

    // The row action opens the cap editor for that school.
    http()->actingAs($owner);
    $snapshot = LivewireHttp::snapshot(http()->get('/owner'));
    $opened = LivewireHttp::call($snapshot, 'askRowAction', ['sms_cap', $a->id])->assertOk()->assertSee(__('owner.sms_cap.title'));
    $snapshot = LivewireHttp::nextSnapshot($opened);

    $refused = LivewireHttp::call($snapshot, 'saveSmsCap', [], ['cap' => 'many'])->assertOk()->assertSee(__('owner.sms_cap.invalid'));
    expect($a->refresh()->sms_monthly_cap)->toBeNull();

    LivewireHttp::call(LivewireHttp::nextSnapshot($refused), 'saveSmsCap', [], ['cap' => '500'])->assertOk();

    expect($a->refresh()->sms_monthly_cap)->toBe(500);
    $event = PlatformAuditEvent::query()->where('action', 'owner.school.sms_cap_set')->sole();
    expect($event->school_id_ref)->toBe($a->id)
        ->and($event->actor_user_id)->toBe($owner->id)
        ->and($event->before)->toBe(['sms_monthly_cap' => null])
        ->and($event->after)->toBe(['sms_monthly_cap' => 500]);

    // Cleared, the school goes back to the default rate; the same value again writes nothing.
    Auth::guard('web')->setUser($owner);
    app(SetSmsCap::class)->handle($a, null);
    app(SetSmsCap::class)->handle($a, null);
    expect($a->refresh()->sms_monthly_cap)->toBeNull()
        ->and(PlatformAuditEvent::query()->where('action', 'owner.school.sms_cap_set')->count())->toBe(2);

    expect(refusedWith(fn () => app(SetSmsCap::class)->handle($a, -1)))->toBe('cap|owner.sms_cap.invalid');

    // Only the owner.
    Auth::guard('web')->setUser(ActsInSchool::userWithRole($a, Role::SchoolAdmin));
    expect(fn () => app(SetSmsCap::class)->handle($a, 10))->toThrow(AuthorizationException::class);
    Auth::guard('web')->setUser($owner);
    $mounted = Livewire::test(Schools::class)->call('askRowAction', 'sms_cap', $a->id)->set('cap', '10');
    Auth::guard('web')->setUser(ActsInSchool::userWithRole($a, Role::Principal));
    $mounted->call('saveSmsCap')->assertForbidden();
    expect($a->refresh()->sms_monthly_cap)->toBeNull();
});

it('shows the cap in force, the fixed number or the default rate times students', function (): void {
    [$a, $b] = twoSchools();
    $owner = platformOwner();
    inSchool($a, fn () => Student::factory()->count(2)->create());
    $b->forceFill(['sms_monthly_cap' => 40])->save();

    $page = ownerSchoolsPage($owner);

    expect(ownerRowText($page, $a))->toContain(__('owner.schools.sms_cap_default', ['cap' => 6]))
        ->and(ownerRowText($page, $b))->toContain('40')
        ->and(ownerRowText($page, $b))->not->toContain(__('owner.schools.sms_cap_default', ['cap' => 40]));
});
