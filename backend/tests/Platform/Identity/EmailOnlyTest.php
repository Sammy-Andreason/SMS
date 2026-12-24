<?php

declare(strict_types=1);

use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\Role;
use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\Jobs\SendLoginCode;
use App\Platform\Identity\Jobs\SendNewDeviceNotice;
use App\Platform\Identity\Livewire\OtpLogin;
use App\Platform\Identity\Mail\LoginCodeMail;
use App\Platform\Identity\Mail\NewDeviceMail;
use App\Platform\Identity\Models\LoginCode;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use App\Platform\Identity\SignIn;
use App\Platform\Identity\Sms\SmsSender;
use App\Platform\Notifications\Notifier;
use App\Platform\Owner\Actions\CreateSchool;
use App\Platform\Owner\Livewire\Schools;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;

/*
 * The platform sends no SMS (owner, 2026-12-07 and 2026-12-24): `sms.enabled` is off unless a gateway is set up. Sign-in
 * codes go by email alone, whoever signs in needs an email, and nothing on the screens speaks of SMS. The tests of SMS
 * itself install a gateway (fakeSmsInstall()), which switches it on.
 */
beforeEach(function (): void {
    Mail::fake();
});

afterEach(function (): void {
    ActsInSchool::none();
});

/**
 * @param  array<mixed>  $data
 * @return array<string, mixed>
 */
function emailOnlyData(array $data): array
{
    return array_filter($data, is_string(...), ARRAY_FILTER_USE_KEY);
}

it('is off by default, with no gateway ready', function (): void {
    expect(config('sms.enabled'))->toBeFalse()
        ->and(app(Notifier::class)->smsReady())->toBeFalse()
        ->and(fn () => app(SmsSender::class)->send('+97517123456', 'x'))->toThrow(LogicException::class);
});

it('emails a login code in production with no SMS gateway', function (): void {
    config(['mail.default' => 'smtp']);
    app()->detectEnvironment(fn (): string => 'production');

    app()->call([new SendLoginCode(IdentifierType::Email, 'pema@example.com', '123456'), 'handle']);

    Mail::assertSent(LoginCodeMail::class, 1);
});

it('tells the emails, never a phone, of a new device in production', function (): void {
    $user = User::factory()->create();
    UserIdentifier::factory()->create(['user_id' => $user->id, 'type' => IdentifierType::Email, 'value' => 'pema@example.com', 'verified_at' => now()]);
    UserIdentifier::factory()->create(['user_id' => $user->id, 'type' => IdentifierType::Phone, 'value' => '+97577000002', 'verified_at' => now()]);
    app()->detectEnvironment(fn (): string => 'production');

    app()->call([new SendNewDeviceNotice($user->id, IdentifierType::Email, 'used@example.com', '2026-12-24 08:05 UTC'), 'handle']);

    Mail::assertSent(NewDeviceMail::class, 1);
});

it('refuses a phone number at sign-in, on the web and in the app', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->create(['phone' => '+97517000031', 'email' => 'mother@example.com']));

    Livewire::test(OtpLogin::class)
        ->assertSeeText('Email')->assertDontSeeText('mobile number')
        ->set('identifier', '17000031')->call('requestCode')
        ->assertSet('codeSent', false)
        ->assertHasErrors(['identifier' => [__('auth.identifier_invalid')]]);
    http()->postJson('/api/v1/auth/request-code', ['identifier' => '17000031'])->assertStatus(422)->assertJsonValidationErrors('identifier');
    http()->postJson('/api/v1/auth/verify-code', [
        'identifier' => '17000031', 'code' => '123456', 'device_id' => '01a29e3d-7f0d-762d-a204-0105d7f5f921', 'device_name' => 'Phone',
    ])->assertStatus(422)->assertJsonValidationErrors('identifier');
    app()->terminate();
    expect(LoginCode::query()->count())->toBe(0)
        ->and(app(SignIn::class)->wouldSendCode(identifierOf('17000031')))->toBeFalse()
        ->and((string) __('auth.identifier_invalid'))->not->toContain('mobile');

    // The same person's email works.
    http()->postJson('/api/v1/auth/request-code', ['identifier' => 'mother@example.com'])->assertStatus(202);
    app()->terminate();
    expect(LoginCode::query()->pluck('identifier_value')->all())->toBe(['mother@example.com']);
});

it('needs an email on a staff member who holds a role', function (): void {
    [$a] = twoSchools();
    $save = fn (array $data, ?Staff $staff = null): Staff => inSchool($a, fn (): Staff => app(SaveStaff::class)->handle(emailOnlyData($data), $staff));

    expect(refusedWith(fn () => $save(['name' => 'Karma', 'phone' => '17123456', 'roles' => [Role::Librarian]])))->toBe('email|people.staff.email_required')
        ->and(inSchool($a, fn (): int => Staff::query()->count()))->toBe(0);

    // With no role there is nothing to sign in to: a record alone needs no email, until a role is given.
    $driver = $save(['name' => 'Driver', 'phone' => '17123456', 'roles' => []]);
    expect(refusedWith(fn () => $save(['roles' => [Role::Librarian]], $driver)))->toBe('email|people.staff.email_required');
    $save(['roles' => [Role::Librarian], 'email' => 'driver@example.com'], $driver);
    expect(refusedWith(fn () => $save(['email' => ''], $driver)))->toBe('email|people.staff.email_required');

    // A record stored before the rule can still be edited where neither its email nor its roles are given.
    inSchool($a, fn () => $driver->forceFill(['email' => null])->save());
    expect($save(['staff_no' => 'D-1'], $driver)->staff_no)->toBe('D-1');
});

it('needs a student\'s own email, not a phone, to let them sign in', function (): void {
    [$a] = twoSchools();
    $student = inSchool($a, fn () => Student::factory()->create(['phone' => null, 'email' => null]));
    $save = fn (array $data): Student => inSchool($a, fn (): Student => app(SaveStudent::class)->handle(emailOnlyData($data), $student));

    expect(refusedWith(fn () => $save(['phone' => '17998877', 'login_enabled' => true])))->toBe('login_enabled|people.student.login_needs_contact');
    expect($save(['email' => 'pema@example.com', 'login_enabled' => true])->login_enabled)->toBeTrue();
});

it('needs an email for a school\'s first admin and for a platform owner', function (): void {
    Auth::guard('web')->setUser(platformOwner());
    expect(refusedWith(fn () => app(CreateSchool::class)->handle('New', 'new-school', 'Asia/Thimphu', 'Pema', null, '17123456')))
        ->toBe('admin_email|owner.school.admin_contact_required')
        ->and(Artisan::call('sms:make-owner', ['name' => 'X', '--phone' => '17123456']))->not->toBe(0)
        ->and(User::query()->where('display_name', 'X')->exists())->toBeFalse();
});

it('shows the owner no SMS count or cap', function (): void {
    twoSchools();
    Auth::guard('web')->setUser(platformOwner());

    Livewire::test(Schools::class)->assertOk()->assertSeeText(__('owner.schools.website_domain'))->assertDontSeeText('SMS');
});
