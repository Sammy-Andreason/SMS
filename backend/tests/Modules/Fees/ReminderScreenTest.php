<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\SaveReminderSettings;
use App\Modules\Fees\Actions\SendFeeReminders;
use App\Modules\Fees\Livewire\NeedsAttention\CapStopped;
use App\Modules\Fees\Livewire\Reminders;
use App\Modules\Fees\Livewire\RemindersLog;
use App\Modules\Fees\Models\FeeReminder;
use App\Modules\Fees\ReminderOutcome;
use App\Modules\Fees\Support\ReminderSettings;
use App\Modules\Fees\Support\ReminderText;
use App\Modules\People\GuardianRole;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Sms\SmsSender;
use App\Platform\Notifications\DeliveryStatus;
use App\Platform\Notifications\SmsUsage;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    fakeSmsInstall();
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeePayments::school() with Pema's March tuition overdue (due 10 March), her mother Deki Lhamo primary on
 * +97517000001, Karma enrolled in V-A from April (nothing overdue in March), a cap of 100, and the school's clock at
 * 10:30 on 13 March 2026 (Pema's first step).
 *
 * @return array{school: School, section: Section}
 */
function rsSchool(): array
{
    ['school' => $school, 'section' => $section, 'pema' => $pema] = FeePayments::school();
    $school->forceFill(['sms_monthly_cap' => 100])->save();
    $mother = Guardian::factory()->create(['name' => 'Deki Lhamo', 'phone' => '+97517000001']);
    GuardianStudent::factory()->create(['guardian_id' => $mother->id, 'student_id' => $pema->student_id, 'role' => GuardianRole::Mother, 'is_primary' => true]);
    $karma = FeeEnrolments::enrol($section, 'Karma', '2026-04-01');
    FeeDues::generate($karma, '2026-04-01');
    // The SMS path (`fees.reminders.channel`, P24): AppRemindersTest has the app's.
    SchoolSetting::factory()->create(['key' => 'fees.reminders.channel', 'value' => 'sms']);
    // Reminders start off (owner decision D2): accounts switched them on.
    SchoolSetting::factory()->create(['key' => 'fees.reminders.enabled', 'value' => true]);
    Carbon::setTestNow(CarbonImmutable::parse('2026-03-13 10:30', 'Asia/Thimphu')->utc());
    app()->forgetInstance(SmsUsage::class);

    return ['school' => $school, 'section' => $section];
}

it('previews who would get a reminder today', function (): void {
    rsSchool();

    Livewire::test(Reminders::class)->assertOk()
        ->assertSeeText('Pema Dorji')
        ->assertSeeText('Deki Lhamo')
        ->assertSeeText('Nu. 14,000.00')
        ->assertDontSeeText('Karma Dorji')
        // The text each would get, and what it costs: one SMS segment.
        ->assertSeeText('Dear parent, fees of Nu. 14,000 for Pema are overdue since 10 Mar.')
        ->assertSeeText(trans_choice('fees.reminders.segments', 1, ['count' => 1]))
        ->assertSeeText(__('fees.reminders.preview_count', ['count' => 1]))
        // This month's SMS against the cap: none yet of 100.
        ->assertSeeText(__('fees.reminders.usage', ['sent' => 0, 'cap' => 100]))
        // The guardian's phone is not shown (privacy, carry 11).
        ->assertDontSeeText('+97517000001');

    // Once the day's run has sent it: no one left today, one SMS of 100, and the log has it.
    app(SendFeeReminders::class)->handle(app(SchoolClock::class)->today());
    app()->forgetInstance(SmsUsage::class);
    Livewire::test(Reminders::class)->assertOk()
        ->assertSeeText(__('fees.reminders.preview_none'))
        ->assertSeeText(__('fees.reminders.usage', ['sent' => 1, 'cap' => 100]));
    Livewire::test(RemindersLog::class)->assertOk()
        ->assertSeeText('Pema Dorji')
        ->assertSeeText('Deki Lhamo')
        ->assertSeeText(__('fees.reminders.outcome.sent'))
        ->assertDontSeeText('+97517000001');
});

it('shows only a page of the preview and of the log (review M11)', function (): void {
    ['section' => $section] = rsSchool();
    // Twenty more students overdue since 10 March: 21 owed today, 20 listed, and the rest counted.
    Carbon::setTestNow('2026-11-15 10:00:00');
    foreach (range(1, 20) as $n) {
        FeeDues::generate(FeeEnrolments::enrol($section, 'Student'.$n), '2026-03-01');
    }
    Carbon::setTestNow(CarbonImmutable::parse('2026-03-13 10:30', 'Asia/Thimphu')->utc());

    $page = Livewire::test(Reminders::class)->assertOk()
        ->assertSeeText(__('fees.reminders.preview_count', ['count' => 21]))
        ->assertSeeText(__('fees.reminders.preview_more', ['count' => 1]));
    expect(substr_count($page->html(), 'wire:key="preview-'))->toBe(Reminders::PREVIEW);

    // Thirty earlier reminders of other students: the log shows a page of them (25, the kit's).
    FeeReminder::factory()->count(30)->create();
    $log = Livewire::test(RemindersLog::class)->assertOk();
    expect(substr_count($log->html(), __('fees.reminders.outcome.skipped_no_phone')))->toBe(26);
});

it('says nothing will be sent while reminders are off (review M8)', function (): void {
    rsSchool();
    app(SaveReminderSettings::class)->handle(false, '3, 10, 20', 30, '10:00', ReminderText::DEFAULT, 'sms');

    Livewire::test(Reminders::class)->assertOk()
        ->assertSeeText(__('fees.reminders.preview_off'))
        ->assertDontSeeText('Pema Dorji')
        ->assertDontSeeText(__('fees.reminders.preview_count', ['count' => 1]));
});

it('shows a reminder the gateway refused as failed, and finds it under Failed (review M6)', function (): void {
    rsSchool();
    app()->instance(SmsSender::class, new class implements SmsSender
    {
        public function send(string $e164, string $message): void
        {
            throw new RuntimeException('The gateway refused it.');
        }
    });
    app(SendFeeReminders::class)->handle(app(SchoolClock::class)->today());
    $row = FeeReminder::query()->with('delivery')->sole();
    expect($row->outcome)->toBe(ReminderOutcome::Sent)
        ->and($row->delivery?->status)->toBe(DeliveryStatus::Failed)
        ->and($row->failedToSend())->toBeTrue();

    Livewire::test(RemindersLog::class)->assertOk()
        ->assertSeeText(__('fees.reminders.outcome.failed').' ('.__('fees.reminders.delivery.failed').')')
        ->assertSeeHtml('ui-pill-warn');
    Livewire::test(RemindersLog::class)->set('filterValues', ['outcome' => 'failed'])->assertSeeText('Pema Dorji');
    Livewire::test(RemindersLog::class)->set('filterValues', ['outcome' => 'sent'])->assertDontSeeText('Pema Dorji');
});

it('saves the settings from the screen and shows a refusal under its field', function (): void {
    rsSchool();

    Livewire::test(Reminders::class)
        ->assertSet('days', '3, 10, 20')
        ->assertSet('repeatDays', '30')
        ->assertSet('sendAt', '10:00')
        ->assertSet('enabled', true)
        ->set('days', '10, 3')
        ->call('save')
        ->assertHasErrors(['days']);
    Livewire::test(Reminders::class)
        ->set('days', '2, 7')
        ->set('repeatDays', '14')
        ->set('template', 'Fees of Nu. {amount} for {first_name} are overdue. {school_short_name}')
        ->call('save')
        ->assertHasNoErrors();

    expect(app(Settings::class)->get('fees.reminders.days'))->toBe(['2', '7'])
        ->and(app(Settings::class)->int('fees.reminders.repeat_days'))->toBe(14);

    Livewire::test(Reminders::class)->set('repeatDays', 'often')->call('save')->assertHasErrors(['repeatDays']);
    Livewire::test(Reminders::class)->set('template', 'For {full_name}')->call('save')->assertHasErrors(['template']);

    // Every field wrong at once: each refusal shows under its own field in one save, not one a save (browser test
    // M19), and nothing is saved.
    Livewire::test(Reminders::class)->set('channel', 'sms')->set('days', '10, 3')->set('repeatDays', 'often')->set('sendAt', '10:30')->set('template', '')
        ->call('save')
        ->assertSee(__('fees.reminders.days_invalid', ['max' => (string) ReminderSettings::MAX_DAYS]))
        ->assertSee(__('fees.reminders.repeat_invalid', ['max' => (string) ReminderSettings::MAX_REPEAT]))
        ->assertSee(__('fees.reminders.send_at_invalid'))
        ->assertSee(__('fees.reminders.template_required', ['max' => (string) ReminderSettings::MAX_TEMPLATE]))
        ->assertHasErrors(['days', 'repeatDays', 'sendAt', 'template']);
    expect(app(Settings::class)->get('fees.reminders.days'))->toBe(['2', '7']);
});

it('refuses the reminders screens to a facilitator and support, and the log to the school admin and the principal', function (): void {
    ['school' => $school] = rsSchool();

    foreach ([Role::Facilitator, Role::Support, Role::SchoolAdmin, Role::Principal] as $role) {
        $role === Role::Support ? ActsInSchool::asSupport($school) : ActsInSchool::signedIn($school, FeeConcessions::userWith($school, $role));
        http()->get(route('fees.reminders.log', ['school' => $school]))->assertForbidden();
        Livewire::test(RemindersLog::class)->assertForbidden();
        // The schedule is the money settings' too (design 6.1, E1 review I2): the school admin and the principal set it.
        if (in_array($role, [Role::SchoolAdmin, Role::Principal], true)) {
            http()->get(route('fees.reminders', ['school' => $school]))->assertOk()->assertDontSee(route('fees.reminders.log', ['school' => $school]));
        } else {
            http()->get(route('fees.reminders', ['school' => $school]))->assertForbidden();
            Livewire::test(Reminders::class)->assertForbidden();
        }
    }

    ActsInSchool::signedIn($school, FeeConcessions::userWith($school, Role::Accountant));
    http()->get(route('fees.reminders', ['school' => $school]))->assertOk();
    http()->get(route('fees.reminders.log', ['school' => $school]))->assertOk();
});

it('lists the runs the cap stopped in Needs attention, linked to the log', function (): void {
    ['school' => $school] = rsSchool();
    $school->forceFill(['sms_monthly_cap' => 0])->save();
    app()->forgetInstance(SmsUsage::class);
    app(SendFeeReminders::class)->handle(app(SchoolClock::class)->today());

    expect(FeeReminder::query()->sole()->outcome)->toBe(ReminderOutcome::SkippedCap);
    Livewire::test(CapStopped::class)->assertOk()
        ->assertSeeText('Pema Dorji')
        ->assertSeeText(__('fees.attention.tabs.cap', ['count' => 1]))
        ->assertSeeText(__('fees.attention.cap_log_link'))
        ->assertSeeHtml(route('fees.reminders.log', ['school' => $school]));
    http()->get(route('fees.attention.cap', ['school' => $school]))->assertOk();
});

it('refuses the cap tab of Needs attention to a facilitator and to support (C13 review M11)', function (): void {
    ['school' => $school] = rsSchool();
    $school->forceFill(['sms_monthly_cap' => 0])->save();
    app()->forgetInstance(SmsUsage::class);
    app(SendFeeReminders::class)->handle(app(SchoolClock::class)->today());

    // The route holds fees.charge.adjust (and Livewire keeps it on every update): a facilitator and support are
    // refused, the school admin too; the accountant opens it.
    foreach ([Role::Facilitator, Role::Support, Role::SchoolAdmin] as $role) {
        $role === Role::Support ? ActsInSchool::asSupport($school) : ActsInSchool::signedIn($school, FeeConcessions::userWith($school, $role));
        http()->get(route('fees.attention.cap', ['school' => $school]))->assertForbidden();
    }
    ActsInSchool::signedIn($school, FeeConcessions::userWith($school, Role::Accountant));
    http()->get(route('fees.attention.cap', ['school' => $school]))->assertOk()->assertSeeText('Pema Dorji');
});

it('says no SMS gateway is set up instead of failing, under the production binding (phase C review I5)', function (): void {
    rsSchool();
    app()->forgetInstance(SmsSender::class);
    config(['sms.driver' => 'log']);
    app()->detectEnvironment(fn (): string => 'production');

    Livewire::test(Reminders::class)->assertOk()
        ->assertSeeText(__('fees.reminders.no_gateway'))
        // Who would be reminded once one is: still previewed.
        ->assertSeeText('Pema Dorji');
});

it('says nothing of a gateway when one is set up', function (): void {
    rsSchool();

    Livewire::test(Reminders::class)->assertOk()->assertDontSeeText(__('fees.reminders.no_gateway'));
});

it('opens the reminder settings to the money settings\' holders too, and to no one with neither (E1 review I2)', function (): void {
    ['school' => $school] = rsSchool();
    $slug = $school->slug;
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    $admin = ActsInSchool::userWithRole($school, Role::SchoolAdmin);
    ActsInSchool::none();

    // The principal and the school admin (settings.money.manage, design 6.1) open the screen; a role with neither
    // permission is refused at the route.
    http()->actingAs($principal)->get("/s/{$slug}/fees/reminders")->assertOk();
    http()->actingAs($admin)->get("/s/{$slug}/fees/reminders")->assertOk();
    foreach ([Role::Facilitator, Role::Librarian, Role::Support] as $role) {
        http()->actingAs(ActsInSchool::userWithRole($school, $role))->get("/s/{$slug}/fees/reminders")->assertForbidden();
    }

    // And the principal saves, through SaveReminderSettings' own checks.
    ActsInSchool::signedIn($school, $principal);
    Livewire::test(Reminders::class)->set('days', '5, 3')->call('save')->assertHasErrors(['days']);
    Livewire::test(Reminders::class)->set('days', '5, 15')->call('save')->assertHasNoErrors();
    expect(app(Settings::class)->fresh('fees.reminders.days')->list('fees.reminders.days'))->toBe(['5', '15']);

    // The screen's permission is held by exactly the roles that hold either of the settings' permissions.
    $holders = fn (string $permission): array => array_values(array_filter(Role::cases(), fn (Role $role): bool => app(PermissionRegistry::class)->allows($role, $permission)));
    expect($holders('fees.reminder.schedule'))->toEqualCanonicalizing(array_values(array_unique([...$holders('fees.reminder.manage'), ...$holders('settings.money.manage')], SORT_REGULAR)));
});
