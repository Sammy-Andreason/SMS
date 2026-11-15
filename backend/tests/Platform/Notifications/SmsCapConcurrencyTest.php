<?php

declare(strict_types=1);

use App\Platform\Notifications\DeliveryStatus;
use App\Platform\Notifications\Notifier;
use App\Platform\Notifications\Recipient;
use App\Platform\Notifications\SmsCapReached;
use App\Platform\Notifications\SmsUsage;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Fixtures;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

beforeEach(function (): void {
    Fixtures::enableNotifications();
    fakeSmsInstall();
});

/**
 * Another request's send in a second process: it meters one message (of one segment) on the month's row and writes its queued
 * delivery, then holds its transaction open (RaceHolder), as a send that has not committed yet.
 */
function startSendHolder(School $school, string $month): RaceHolder
{
    return RaceHolder::start('sms_cap_race_holder', <<<'PHP'
        // SmsUsage's own statement, metering one message of one segment within a cap of 1 message.
        $pdo->prepare($c['meter'])->execute([$c['usage_id'], $c['school'], $c['month'], 1, 0, 1, 1]);
        $pdo->prepare("insert into notification_deliveries (id, school_id, type, channel, recipient_kind, recipient_id, to_value, status, segments, cost_amount, created_at, updated_at)
            values (?, ?, 'notice.reminder', 'sms', 'guardian', ?, '+97517123456', 'queued', 1, 0, now(), now())")
            ->execute([$c['delivery_id'], $c['school'], $c['recipient_id']]);
        PHP, [
        'school' => $school->id, 'month' => $month, 'usage_id' => (string) Str::uuid7(), 'meter' => SmsUsage::METER,
        'delivery_id' => (string) Str::uuid7(), 'recipient_id' => (string) Str::uuid7(),
    ]);
}

/*
 * Two connections, as two requests, outside the test's wrapping transaction. With a cap of 1 the other process takes
 * the last place and has not committed; this send must wait for it and then be skipped, not read the old count and
 * send a second SMS.
 */
it('two sends at once cannot both take the last place under the cap', function (bool $rowExists): void {
    $school = null;
    $holder = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create(['sms_monthly_cap' => 1]);
        app(CurrentSchool::class)->set($school);
        $month = app(SchoolClock::class)->today()->startOfMonth()->toDateString();
        // Steady state: the month's row is committed before the race. Otherwise both race to create it.
        if ($rowExists) {
            DB::table('sms_usage_monthly')->insert(['id' => (string) Str::uuid7(), 'school_id' => $school->id, 'month' => $month, 'count' => 0, 'segments' => 0, 'cost_amount' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }

        $holder = startSendHolder($school, $month);
        $started = microtime(true);
        $skipped = false;
        try {
            app(Notifier::class)->send('notice.reminder', new Recipient('guardian', (string) Str::uuid7(), '+97517654321'), 'Second send.');
        } catch (SmsCapReached) {
            $skipped = true;
        }
        $waited = microtime(true) - $started;
        $holder->output();

        expect($skipped)->toBeTrue()
            ->and($waited)->toBeGreaterThan(0.3) // it waited for the other send's commit
            ->and(fakeSms()->sent)->toBe([])
            ->and(DB::table('notification_deliveries')->orderBy('status')->pluck('status')->all())->toBe([DeliveryStatus::Queued->value, DeliveryStatus::SkippedCap->value])
            ->and(DB::table('sms_usage_monthly')->pluck('count')->all())->toBe([1])
            ->and(DB::table('sms_usage_monthly')->pluck('segments')->all())->toBe([1]);
    } finally {
        $holder?->close();
        if ($school instanceof School) {
            // The app role may not delete deliveries (a frozen Fact); the table's owner may.
            DB::connection('pgsql_owner')->transaction(function () use ($school): void {
                $owner = DB::connection('pgsql_owner');
                $owner->select("select set_config('app.school_id', ?, true)", [$school->id]);
                $owner->table('notification_deliveries')->delete();
                $owner->table('sms_usage_monthly')->delete();
            });
        }
        RaceConnection::close($school, fn () => null);
    }
})->with([
    'the month already has a row' => [true],
    'the first send of the month' => [false],
]);
