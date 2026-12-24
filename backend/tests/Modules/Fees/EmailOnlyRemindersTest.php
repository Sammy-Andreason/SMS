<?php

declare(strict_types=1);

use App\Modules\Fees\Livewire\NeedsAttention\DefaultPlans;
use App\Modules\Fees\Livewire\Reminders;
use App\Modules\Fees\Livewire\RemindersLog;
use App\Modules\Fees\Queries\NeedsAttention;
use App\Modules\Fees\Support\ReminderSettings;
use App\Platform\Settings\Models\SchoolSetting;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeePayments;

/* With no SMS gateway (`sms.enabled` off, the default) reminders go by the app and by email alone; see EmailOnlyTest. */
afterEach(function (): void {
    ActsInSchool::none();
});

it('offers no SMS on the reminders screen, and reads a stored SMS choice as the app', function (): void {
    FeePayments::school();
    SchoolSetting::factory()->create(['key' => ReminderSettings::CHANNEL, 'value' => 'sms']);

    expect(app(ReminderSettings::class)->byApp())->toBeTrue()
        ->and(ReminderSettings::channels())->toBe([ReminderSettings::CHANNEL_APP]);

    $screen = Livewire::test(Reminders::class);
    $screen->assertOk()
        ->assertSet('channel', ReminderSettings::CHANNEL_APP)
        ->assertDontSeeText('SMS')->assertDontSeeText(__('fees.reminders.template'));
    $screen->set('channel', ReminderSettings::CHANNEL_SMS)->call('save');
    $screen->assertHasErrors(['channel' => [__('fees.reminders.channel_invalid')]]);
    $screen->set('channel', ReminderSettings::CHANNEL_APP)->call('save');
    $screen->assertHasNoErrors();
    Livewire::test(RemindersLog::class)->assertOk()->assertDontSeeText('SMS');
});

it('lists nothing stopped by an SMS cap in Needs attention', function (): void {
    FeePayments::school();

    expect(NeedsAttention::counts())->not->toHaveKey('cap')
        ->and(NeedsAttention::kinds())->not->toHaveKey('cap');
    Livewire::test(DefaultPlans::class)->assertOk()->assertDontSeeText('SMS');
});
