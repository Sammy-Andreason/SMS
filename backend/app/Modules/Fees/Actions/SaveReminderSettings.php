<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Support\ReminderSettings;
use App\Modules\Fees\Support\ReminderText;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Actions\SaveSetting;
use Closure;

/**
 * Saves the school's overdue reminder settings together (D30; the Reminders screen): on or off, how they go (the
 * channel: `app` or `sms`, ReminderSettings::channels(); Stage 2 part 3, P24), the days of the
 * steps (as typed, `3, 10, 20`: one to ReminderSettings::MAX_DAYS whole days above nothing, ascending, each once;
 * stored as the list setting's strings), the repeat after the last (1 to MAX_REPEAT days), the hour it is sent from
 * (a whole hour, `10:00`: the run is queued hourly, review I1), and the text (up to MAX_TEMPLATE characters). The
 * text may hold only ReminderText's placeholders (carry 11: nothing about the student beyond the first name and the
 * amount). The limits are ReminderSettings' constants, which the settings' own rules use too.
 *
 * Who may: whoever holds fees.reminder.manage or settings.money.manage (design 6.1 lists both, carry 5). The settings
 * registry holds that: each reminder setting names both permissions, any one of which SaveSetting accepts, so the
 * guard rail stays on the setting itself and a direct SaveSetting is held to the same rule; it is asked first
 * (SaveSetting::authorize), so a refused caller learns nothing of its input. Refusals are FieldErrors on `channel`,
 * `days`, `repeat_days`, `send_at` or `template`; nothing is saved then. The text is checked whatever the channel:
 * it is kept for a school that turns to SMS later. Audited through the settings.
 */
final readonly class SaveReminderSettings
{
    private const array KEYS = [ReminderSettings::ENABLED, ReminderSettings::CHANNEL, ReminderSettings::DAYS, ReminderSettings::REPEAT, ReminderSettings::SEND_AT, ReminderSettings::TEMPLATE];

    public function __construct(private SaveSetting $save) {}

    public function handle(bool $enabled, string $days, int $repeatDays, string $sendAt, string $template, string $channel): void
    {
        foreach ($this->checks($days, $repeatDays, $sendAt, $template, $channel) as $check) {
            $check();
        }

        $this->save->many([
            ReminderSettings::ENABLED => $enabled,
            ReminderSettings::CHANNEL => $channel,
            ReminderSettings::DAYS => array_map(trim(...), explode(',', $days)),
            ReminderSettings::REPEAT => $repeatDays,
            ReminderSettings::SEND_AT => $sendAt,
            ReminderSettings::TEMPLATE => trim($template),
        ]);
    }

    /**
     * What handle() checks before it saves, one closure a rule, in order, each throwing its FieldError: the screen runs
     * them all at once (HandlesFieldErrors::checkAll), so every refusal shows under its field in one save (browser test
     * M19). The permission comes first and is no FieldError: a refused caller learns nothing of its input.
     *
     * @return list<Closure(): void>
     */
    public function checks(string $days, int $repeatDays, string $sendAt, string $template, string $channel): array
    {
        return [
            fn () => $this->save->authorize(self::KEYS),
            function () use ($channel): void {
                if (! in_array($channel, ReminderSettings::channels(), true)) {
                    throw new FieldError('channel', 'fees.reminders.channel_invalid');
                }
            },
            function () use ($days): void {
                if (ReminderSettings::parseDays(array_map(trim(...), explode(',', $days))) === null) {
                    throw new FieldError('days', 'fees.reminders.days_invalid', ['max' => (string) ReminderSettings::MAX_DAYS]);
                }
            },
            function () use ($repeatDays): void {
                if ($repeatDays < 1 || $repeatDays > ReminderSettings::MAX_REPEAT) {
                    throw new FieldError('repeat_days', 'fees.reminders.repeat_invalid', ['max' => (string) ReminderSettings::MAX_REPEAT]);
                }
            },
            function () use ($sendAt): void {
                if (preg_match(ReminderSettings::SEND_AT_PATTERN, $sendAt) !== 1) {
                    throw new FieldError('send_at', 'fees.reminders.send_at_invalid');
                }
            },
            function () use ($template): void {
                $template = trim($template);
                if ($template === '' || mb_strlen($template) > ReminderSettings::MAX_TEMPLATE) {
                    throw new FieldError('template', 'fees.reminders.template_required', ['max' => (string) ReminderSettings::MAX_TEMPLATE]);
                }
                if (ReminderText::unknownPlaceholders($template) !== []) {
                    throw new FieldError('template', 'fees.reminders.template_placeholder', ['placeholders' => implode(', ', ReminderText::PLACEHOLDERS)]);
                }
            },
        ];
    }
}
