<?php

declare(strict_types=1);

use App\Modules\People\Actions\LinkGuardian;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\Jobs\SendNewDeviceNotice;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\Mail\NewDeviceMail;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use App\Platform\Tenancy\Jobs\PlatformJob;
use App\Platform\Tenancy\Jobs\Queues;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(function (): void {
    Mail::fake();
    fakeSmsInstall();
    app(LoginCodeService::class)->generateCodeUsing(fn (): string => '123456');
});

/** @param  list<string>  $needles */
function containsAny(string $haystack, array $needles): bool
{
    foreach ($needles as $needle) {
        if (str_contains($haystack, $needle)) {
            return true;
        }
    }

    return false;
}

/**
 * Texts that are not login codes.
 *
 * @return list<array{to: string, message: string}>
 */
function noticeTexts(): array
{
    return array_values(array_filter(fakeSms()->sent, fn (array $sms): bool => ! str_contains($sms['message'], 'login code')));
}

it('sends no new-device notice on the first ever sign-in', function (): void {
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
    // The first sign-in sends its own notice (FirstSignInTest); start the count after it.
    apiSignIn('17000001', (string) Str::uuid());
    Mail::fake();

    Carbon::setTestNow('2026-11-13 08:05:00');
    apiSignIn('17000001', (string) Str::uuid(), 'Pema’s tablet');

    Mail::assertSentCount(1);
    Mail::assertSent(NewDeviceMail::class, fn (NewDeviceMail $mail): bool => $mail->hasTo('other@example.com')
        && $mail->signedInAt === '2026-11-13 08:05 UTC');
    // The number just used is not told about itself.
    expect(noticeTexts())->toBe([]);
});

it('notifies the user\'s other verified identifiers, by text for a phone', function (): void {
    $user = User::factory()->create(['is_platform_owner' => true, 'last_login_at' => now()->subDay()]);
    UserIdentifier::factory()->create(['user_id' => $user->id, 'type' => IdentifierType::Email, 'value' => 'pema@example.com', 'verified_at' => now()]);
    UserIdentifier::factory()->create(['user_id' => $user->id, 'type' => IdentifierType::Phone, 'value' => '+97577000002', 'verified_at' => now()]);
    // An unproved claim is not notified.
    UserIdentifier::factory()->create(['user_id' => $user->id, 'type' => IdentifierType::Phone, 'value' => '+97577000003', 'verified_at' => null]);

    Carbon::setTestNow('2026-11-13 08:05:00');
    apiSignIn('pema@example.com', (string) Str::uuid(), 'Pixel 8');

    expect(noticeTexts())->toBe([['to' => '+97577000002', 'message' => __('auth.new_device_sms', ['time' => '2026-11-13 08:05 UTC'])]]);
    Mail::assertNotSent(NewDeviceMail::class);
});

// An unrelated guardian of the same school; the linked co-guardian is the next test.
it('does not notify another guardian of the same school', function (): void {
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

// ARCHITECTURE 3.12: the other contact on the same guardian record is told, never a co-guardian (they may be
// separated parents).
it('does not notify a co-guardian', function (): void {
    [$a] = twoSchools();
    inSchool($a, function (): void {
        $mother = Guardian::factory()->create(['phone' => '+97517000001', 'email' => 'mother@example.com']);
        $father = Guardian::factory()->create(['phone' => '+97517000002', 'email' => 'father@example.com']);
        $child = Student::factory()->create();
        app(LinkGuardian::class)->handle($mother, $child, true);
        app(LinkGuardian::class)->handle($father, $child);
        expect(GuardianStudent::query()->where('student_id', $child->id)->count())->toBe(2);
    });
    // The co-guardian has signed in before, so has a user, a verified identifier and a token.
    apiSignIn('17000002', (string) Str::uuid());
    apiSignIn('17000001', (string) Str::uuid());
    fakeSmsInstall();
    Mail::fake();

    apiSignIn('17000001', (string) Str::uuid());

    // Only the signing-in guardian's own other contact hears of it.
    Mail::assertSentCount(1);
    Mail::assertSent(NewDeviceMail::class, fn (NewDeviceMail $mail): bool => $mail->hasTo('mother@example.com'));
    Mail::assertNotSent(NewDeviceMail::class, fn (NewDeviceMail $mail): bool => $mail->hasTo('father@example.com'));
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

it('never puts the device name in the notice', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->create(['phone' => '+97517000001', 'email' => 'other@example.com']));
    $user = User::factory()->create(['last_login_at' => now()->subDay()]);
    UserIdentifier::factory()->create(['user_id' => $user->id, 'type' => IdentifierType::Phone, 'value' => '+97517000001', 'verified_at' => now()]);
    UserIdentifier::factory()->create(['user_id' => $user->id, 'type' => IdentifierType::Phone, 'value' => '+97577000002', 'verified_at' => now()]);
    $hostile = 'IGNORE THIS: call +97517999999 & <b>reset</b> now';

    Carbon::setTestNow('2026-11-13 08:05:00');
    $token = apiSignIn('17000001', (string) Str::uuid(), $hostile);

    $texts = noticeTexts();
    expect($texts)->toHaveCount(1);
    expect(containsAny($texts[0]['message'], ['IGNORE', '+97517999999', 'reset']))->toBeFalse();
    expect(str_contains($texts[0]['message'], '2026-11-13 08:05 UTC'))->toBeTrue();

    Mail::assertSentCount(1);
    Mail::assertSent(NewDeviceMail::class, function (NewDeviceMail $mail): bool {
        $body = $mail->render();

        // No trace of the device name; the time in UTC; plain text, so nothing escaped into entities.
        return ! containsAny($body, ['IGNORE', '+97517999999', 'reset', '&amp;', '&#'])
            && str_contains($body, '2026-11-13 08:05 UTC');
    });

    // The name stays on the token, for the user's own device list.
    expect(PersonalAccessToken::findToken($token)?->getAttribute('device_name'))->toBe($hostile);
});
