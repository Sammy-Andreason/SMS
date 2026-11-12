<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\Jobs\SendNewDeviceNotice;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\Mail\NewDeviceMail;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use App\Platform\Tenancy\Jobs\PlatformJob;
use App\Platform\Tenancy\Jobs\Queues;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Mail::fake();
    fakeSmsInstall();
    app(LoginCodeService::class)->generateCodeUsing(fn (): string => '123456');
});

/**
 * Texts that are not login codes.
 *
 * @return list<array{to: string, message: string}>
 */
function noticeTexts(): array
{
    return array_values(array_filter(fakeSms()->sent, fn (array $sms): bool => ! str_contains($sms['message'], 'login code')));
}

it('sends no notice on the first ever sign-in', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->create(['phone' => '+97517000001', 'email' => 'other@example.com']));
    Queue::fake([SendNewDeviceNotice::class]);
    $device = (string) Str::uuid();

    apiSignIn('17000001', $device);
    // The same device again is not a new device either.
    apiSignIn('17000001', $device);

    Queue::assertNotPushed(SendNewDeviceNotice::class);
});

it('notifies the other contact on the guardian record when a new device signs in', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->create(['phone' => '+97517000001', 'email' => 'other@example.com']));
    apiSignIn('17000001', (string) Str::uuid());
    Mail::assertNothingSent();

    apiSignIn('17000001', (string) Str::uuid(), 'Pema’s tablet');

    Mail::assertSentCount(1);
    Mail::assertSent(NewDeviceMail::class, fn (NewDeviceMail $mail): bool => $mail->hasTo('other@example.com') && $mail->deviceName === 'Pema’s tablet');
    // The number just used is not told about itself.
    expect(noticeTexts())->toBe([]);
});

it('notifies the user\'s other verified identifiers, by text for a phone', function (): void {
    $user = User::factory()->create(['last_login_at' => now()->subDay()]);
    UserIdentifier::factory()->create(['user_id' => $user->id, 'type' => IdentifierType::Email, 'value' => 'pema@example.com', 'verified_at' => now()]);
    UserIdentifier::factory()->create(['user_id' => $user->id, 'type' => IdentifierType::Phone, 'value' => '+97577000002', 'verified_at' => now()]);
    // An unproved claim is not notified.
    UserIdentifier::factory()->create(['user_id' => $user->id, 'type' => IdentifierType::Phone, 'value' => '+97577000003', 'verified_at' => null]);

    apiSignIn('pema@example.com', (string) Str::uuid(), 'Pixel 8');

    expect(noticeTexts())->toBe([['to' => '+97577000002', 'message' => __('auth.new_device_sms', ['device' => 'Pixel 8'])]]);
    Mail::assertNotSent(NewDeviceMail::class);
});

it('does not notify a co-guardian', function (): void {
    [$a] = twoSchools();
    inSchool($a, function (): void {
        Guardian::factory()->create(['phone' => '+97517000001', 'email' => 'mother@example.com']);
        Guardian::factory()->create(['phone' => '+97517000002', 'email' => 'father@example.com']);
    });
    // The co-guardian has signed in before, so has a user, a verified identifier and a token.
    apiSignIn('17000002', (string) Str::uuid());
    apiSignIn('17000001', (string) Str::uuid());
    fakeSmsInstall();
    Mail::fake();

    apiSignIn('17000001', (string) Str::uuid());

    Mail::assertSentCount(1);
    Mail::assertSent(NewDeviceMail::class, fn (NewDeviceMail $mail): bool => $mail->hasTo('mother@example.com'));
    expect(noticeTexts())->toBe([]);
});

it('queues the notice as an encrypted platform job on the notifications queue', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->create(['phone' => '+97517000001', 'email' => 'other@example.com']));
    apiSignIn('17000001', (string) Str::uuid());
    Queue::fake([SendNewDeviceNotice::class]);

    apiSignIn('17000001', (string) Str::uuid());

    Queue::assertPushedOn(Queues::NOTIFICATIONS, SendNewDeviceNotice::class);
    expect(class_parents(SendNewDeviceNotice::class))->toContain(PlatformJob::class)
        ->and(class_implements(SendNewDeviceNotice::class))->toContain(ShouldBeEncrypted::class);
});
