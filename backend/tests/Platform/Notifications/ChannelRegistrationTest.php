<?php

declare(strict_types=1);

use App\Platform\Database\SchemaInspector;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Notifications\Channel;
use App\Platform\Notifications\Models\NotificationDelivery;
use App\Platform\Notifications\NotificationType;
use App\Platform\Tenancy\Models\School;
use Tests\Fixtures\Modules\Good\GoodServiceProvider;

/** @param  list<string>  $channels */
function manifestNotifying(array $channels): ModuleManifest
{
    return ModuleManifest::fromArray([
        'key' => 'probe', 'tier' => 'feature', 'provider' => GoodServiceProvider::class,
        'notifications' => ['probe.ping' => ['channels' => $channels]],
    ]);
}

it('refuses a manifest whose type names push without inbox', function (): void {
    expect(fn () => manifestNotifying(['push', 'email']))->toThrow(InvalidArgumentException::class, 'push');
    expect(fn () => manifestNotifying(['push']))->toThrow(InvalidArgumentException::class, 'push');
});

it('accepts inbox, push and email and keeps sms valid', function (): void {
    expect(Channel::Inbox->value)->toBe('inbox')
        ->and(Channel::Push->value)->toBe('push')
        ->and(manifestNotifying(['inbox', 'push', 'email'])->notifications['probe.ping']['channels'])->toBe(['inbox', 'push', 'email'])
        ->and(manifestNotifying(['inbox'])->notifications['probe.ping']['channels'])->toBe(['inbox'])
        ->and(manifestNotifying(['sms'])->notifications['probe.ping']['channels'])->toBe(['sms'])
        ->and(manifestNotifying(['push', 'inbox'])->notifications['probe.ping']['channels'])->toBe(['push', 'inbox']);
    expect(fn () => manifestNotifying(['fax']))->toThrow(InvalidArgumentException::class, 'fax');
});

it('registers the eight notification types with their channels', function (): void {
    $expected = [
        'attendance.absent' => [Channel::Inbox, Channel::Push, Channel::Email],
        'attendance.present_after_all' => [Channel::Inbox, Channel::Push, Channel::Email],
        'attendance.child_leave_asked' => [Channel::Inbox, Channel::Push],
        'attendance.child_leave_answered' => [Channel::Inbox, Channel::Push, Channel::Email],
        'discipline.note_added' => [Channel::Inbox, Channel::Push, Channel::Email],
        'discipline.serious_note' => [Channel::Inbox, Channel::Push, Channel::Email],
        'discipline.note_acknowledged' => [Channel::Inbox, Channel::Push],
        'discipline.note_withdrawn' => [Channel::Inbox, Channel::Push, Channel::Email],
    ];

    foreach ($expected as $type => $channels) {
        expect(NotificationType::named($type)->channels)->toBe($channels, $type);
    }
});

it('lets the notification_deliveries channel CHECK take inbox and push', function (): void {
    expect(SchemaInspector::violations(['notification_deliveries']))->toBe([]);

    $school = School::factory()->create();
    foreach ([Channel::Inbox, Channel::Push] as $channel) {
        $stored = inSchool($school, fn (): ?Channel => NotificationDelivery::factory()->create(['channel' => $channel])->fresh()?->channel);
        expect($stored)->toBe($channel);
    }
});
