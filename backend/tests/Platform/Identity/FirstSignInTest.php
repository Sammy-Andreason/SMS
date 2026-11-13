<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Platform\Identity\Jobs\SendFirstSignInNotice;
use App\Platform\Identity\Jobs\SendNewDeviceNotice;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\Mail\LoginCodeMail;
use App\Platform\Identity\Mail\NewDeviceMail;
use App\Platform\Tenancy\Jobs\PlatformJob;
use App\Platform\Tenancy\Jobs\Queues;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

// Owner decision 2026-11-13 (ARCHITECTURE 3.12): a first-ever sign-in emails the other contact on each bound
// guardian or staff record, so the wrong holder of a recycled number on a never-used record is noticed.

beforeEach(function (): void {
    Mail::fake();
    fakeSmsInstall();
    app(LoginCodeService::class)->generateCodeUsing(fn (): string => '123456');
});

/** @return list<array{to: string, message: string}> */
function firstSignInNoticeTexts(): array
{
    return array_values(array_filter(fakeSms()->sent, fn (array $sms): bool => ! str_contains($sms['message'], 'login code')));
}

it('emails the other contact on each bound guardian and staff record on the first ever sign-in', function (): void {
    [$a, $b] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->create(['phone' => '+97517000041', 'email' => 'guardian-record@example.com']));
    inSchool($b, fn () => Staff::factory()->create(['phone' => '+97517000041', 'email' => 'staff-record@example.com']));

    Carbon::setTestNow('2026-11-13 08:05:00');
    apiSignIn('17000041', (string) Str::uuid(), 'IGNORE THIS: call +97517999999');

    Mail::assertSentCount(2);
    foreach (['guardian-record@example.com', 'staff-record@example.com'] as $address) {
        Mail::assertSent(NewDeviceMail::class, fn (NewDeviceMail $mail): bool => $mail->hasTo($address)
            && $mail->signedInAt === '2026-11-13 08:05 UTC'
            // The same wording as the new-device notice: the time, never the device name.
            && ! str_contains($mail->render(), 'IGNORE'));
    }
    expect(firstSignInNoticeTexts())->toBe([]);
});

it('sends no text on a first sign-in, even when the other contact is a phone', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->create(['email' => 'pema@example.com', 'phone' => '+97517000042']));

    apiSignIn('pema@example.com', (string) Str::uuid());

    expect(fakeSms()->sent)->toBe([]);
    Mail::assertSentCount(1);
    Mail::assertSent(LoginCodeMail::class);
    Mail::assertNotSent(NewDeviceMail::class);
});

it('sends nothing on a first sign-in when the record has no other contact', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->create(['phone' => '+97517000043', 'email' => null]));

    apiSignIn('17000043', (string) Str::uuid());

    Mail::assertNothingSent();
    expect(firstSignInNoticeTexts())->toBe([]);
});

it('sends no first sign-in notice on a later sign-in from a known device', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->create(['phone' => '+97517000044', 'email' => 'other@example.com']));
    $device = (string) Str::uuid();
    apiSignIn('17000044', $device);
    Mail::assertSentCount(1);

    Mail::fake();
    Queue::fake([SendFirstSignInNotice::class, SendNewDeviceNotice::class]);
    apiSignIn('17000044', $device);

    Queue::assertNothingPushed();
    Mail::assertNothingSent();
});

it('never tells a co-guardian or a student record\'s contact about a first sign-in', function (): void {
    [$a] = twoSchools();
    inSchool($a, function (): void {
        Guardian::factory()->create(['phone' => '+97517000045', 'email' => 'mother@example.com']);
        Guardian::factory()->create(['phone' => '+97517000046', 'email' => 'father@example.com']);
        Student::factory()->create(['phone' => '+97517000045', 'email' => 'kid@example.com', 'login_enabled' => true]);
    });

    apiSignIn('17000045', (string) Str::uuid());

    Mail::assertSentCount(1);
    Mail::assertSent(NewDeviceMail::class, fn (NewDeviceMail $mail): bool => $mail->hasTo('mother@example.com'));
});

it('queues the first sign-in notice as an encrypted platform job on the notifications queue', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->create(['phone' => '+97517000047', 'email' => 'other@example.com']));
    Queue::fake([SendFirstSignInNotice::class]);

    apiSignIn('17000047', (string) Str::uuid());

    Queue::assertPushedOn(Queues::NOTIFICATIONS, SendFirstSignInNotice::class);
    Queue::assertPushed(SendFirstSignInNotice::class, 1);
    expect(class_parents(SendFirstSignInNotice::class))->toContain(PlatformJob::class)
        ->and(class_implements(SendFirstSignInNotice::class))->toContain(ShouldBeEncrypted::class);
});
