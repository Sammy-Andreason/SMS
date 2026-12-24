<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire;

use App\Modules\Fees\Actions\SaveReminderSettings;
use App\Modules\Fees\Actions\SendFeeReminders;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Queries\PlanDiscountOffers;
use App\Modules\Fees\Support\ReminderRecipient;
use App\Modules\Fees\Support\ReminderSettings;
use App\Modules\Fees\Support\ReminderText;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Platform\Notifications\Channels\SmsChannel;
use App\Platform\Notifications\Notifier;
use App\Platform\Notifications\SmsUsage;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/fees/reminders` (design 7.1, 9.2, D30, D31; C13): overdue reminders on or off, how they go (Stage 2 part 3,
 * P24: "In the app and by email", the default, or "By SMS"), the days of the steps, the
 * repeat after the last, the time of day, and the text with its placeholders (SaveReminderSettings); a preview of who
 * would get one today, read as the run reads it (SendFeeReminders::due(): the same arrears, steps and recipients),
 * a page of it (PREVIEW) with how many in all (the arrears and their reminders read in one statement, the
 * reminders only those of the students in arrears, by the unique index: review M7; nothing at all while off, M8),
 * each with the text they would get and its SMS segments (G16); this month's SMS count against the school's cap;
 * and a warning while no SMS gateway is set up (phase C review I5). The SMS parts (the cap, the gateway warning, the
 * text and its segments) show only while the form's choice is SMS; by the app the preview names every guardian the
 * app tells (no phone needed, P25; owner decision D3) with the notice's fixed text (P26). The screen follows the choice on the form, not
 * the saved one (P93), so each choice shows what it means before it is saved. While SMS is off (SmsSwitch) there is no
 * choice to make, and none is shown. The log is its own page
 * (RemindersLog). Never a guardian's phone.
 * fees.reminder.schedule (the accountant's, the principal's and the school admin's: the holders of either setting
 * permission, E1 review I2), checked on mount and on save; the Action checks the settings' own permissions. The log is
 * linked for fees.reminder.manage only.
 */
#[Layout('ui::layouts.school')]
class Reminders extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** How many of today's reminders the preview lists. */
    public const int PREVIEW = 20;

    /** Action fields, and the settings' own keys (a refusal of a setting's rule, review M9), shown under another name here. */
    private const array FIELDS = [
        'repeat_days' => 'repeatDays', 'send_at' => 'sendAt',
        ReminderSettings::ENABLED => 'enabled', ReminderSettings::DAYS => 'days', ReminderSettings::REPEAT => 'repeatDays',
        ReminderSettings::SEND_AT => 'sendAt', ReminderSettings::TEMPLATE => 'template', ReminderSettings::CHANNEL => 'channel',
    ];

    public bool $enabled = true;

    /** How reminders go: `app` or `sms` (ReminderSettings::channels()). */
    public string $channel = ReminderSettings::CHANNEL_APP;

    /** The days of the steps as typed: `3, 10, 20`. */
    public string $days = '';

    public string $repeatDays = '';

    public string $sendAt = '';

    public string $template = '';

    public function mount(): void
    {
        $this->requirePermission(FeesPermission::REMINDER_SCHEDULE);

        $settings = app(ReminderSettings::class);
        $this->enabled = $settings->enabled();
        $this->channel = $settings->channel();
        $this->days = implode(', ', $settings->days());
        $this->repeatDays = (string) $settings->repeatDays();
        $this->sendAt = $settings->sendAt();
        $this->template = $settings->template();
    }

    public function save(): void
    {
        $this->requirePermission(FeesPermission::REMINDER_SCHEDULE);

        $repeat = ctype_digit(trim($this->repeatDays)) ? (int) trim($this->repeatDays) : 0;
        $action = app(SaveReminderSettings::class);
        // Every field's refusal at once (browser test M19); the Action checks them all again as it saves.
        if ($this->checkAll($action->checks($this->days, $repeat, trim($this->sendAt), $this->template, $this->channel), self::FIELDS)
            && $this->attempt(fn () => $action->handle($this->enabled, $this->days, $repeat, trim($this->sendAt), $this->template, $this->channel), fields: self::FIELDS)) {
            $this->showSaved(__('fees.reminders.saved'));
        }
    }

    public function render(): View
    {
        $clock = app(SchoolClock::class);
        $today = $clock->today();
        $sender = app(SendFeeReminders::class);
        $sms = app(SmsChannel::class);
        $usage = app(SmsUsage::class);

        // Switched off, nothing is sent, so nobody is previewed (review M8).
        $on = app(ReminderSettings::class)->enabled();
        $due = $on ? $sender->due($today) : [];
        $shown = array_slice($due, 0, self::PREVIEW);
        $ids = array_map(fn ($one): string => $one->studentId, $shown);
        $students = Student::query()->whereIn('id', $ids)->get()->keyBy('id');
        $bySms = $this->channel === ReminderSettings::CHANNEL_SMS;
        // A live offer beside the overdue amount (final review C, B3; ruling C-10), whichever channel the text goes by.
        $offers = PlanDiscountOffers::byStudent($ids, CalendarDay::of($today));
        // By SMS the one guardian with a phone; by the app every current guardian (owner decision D3).
        $guardians = $bySms ? array_map(fn (Guardian $guardian): array => [$guardian], ReminderRecipient::forStudents($ids)) : ReminderRecipient::everyone($ids);

        $rows = [];
        foreach ($shown as $one) {
            $student = $students[$one->studentId] ?? null;
            if ($student === null) {
                continue;
            }
            $text = $bySms ? $sender->text($one, $student->first_name, $today) : $sender->notice($one, $student->first_name, $today)->body;
            $rows[] = [
                'student' => $student->fullName(),
                'url' => route('fees.students.show', ['school' => app(CurrentSchool::class)->require(), 'student' => $student->id]),
                'guardian' => isset($guardians[$one->studentId]) ? implode(', ', array_map(fn (Guardian $guardian): string => $guardian->name, $guardians[$one->studentId])) : null,
                'step' => $one->step,
                'amount' => $one->amount->format().(isset($offers[$one->studentId]) ? ' · '.$offers[$one->studentId] : ''),
                'since' => $one->since->translatedFormat('j F Y'),
                'text' => $text,
                'segments' => $bySms ? $sms->segments($text) : null,
            ];
        }

        return view('fees::livewire.reminders', [
            'on' => $on,
            'bySms' => $bySms,
            'channels' => array_combine(ReminderSettings::channels(), array_map(fn (string $channel): string => (string) __('fees.reminders.channel_'.$channel), ReminderSettings::channels())),
            // By SMS with no SMS gateway set up (phase C review I5): the run reminds nobody, and the screen says why.
            'noGateway' => $bySms && ! app(Notifier::class)->smsReady(),
            'rows' => $rows,
            'total' => count($due),
            'more' => count($due) - count($rows),
            'sent' => $usage->sentThisMonth(),
            'cap' => $usage->cap(),
            'placeholders' => implode(', ', ReminderText::PLACEHOLDERS),
            'logUrl' => $this->addUrlFor(FeesPermission::REMINDER_MANAGE, 'fees.reminders.log'),
        ])->title(__('fees.reminders.title'));
    }
}
