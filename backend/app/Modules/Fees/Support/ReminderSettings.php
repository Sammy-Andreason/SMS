<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Platform\Identity\SmsSwitch;
use App\Platform\Settings\Settings;
use LogicException;

/**
 * The school's overdue reminder settings (D30; module.php), read as the sender uses them. `fees.reminders.days` is
 * a list setting, which holds strings (Phase A): days() reads them as days, and parseDays() is the one rule of what
 * a list may be (whole days above nothing, ascending, each once), which SaveReminderSettings checks on save.
 */
final readonly class ReminderSettings
{
    public const string ENABLED = 'fees.reminders.enabled';

    public const string DAYS = 'fees.reminders.days';

    public const string REPEAT = 'fees.reminders.repeat_days';

    public const string SEND_AT = 'fees.reminders.send_at';

    public const string TEMPLATE = 'fees.reminders.template';

    public const string OPENING_ARREARS = 'fees.opening_arrears_reminders';

    /** How reminders go (Stage 2 part 3, P24): CHANNEL_APP (inbox, push and email; the default) or CHANNEL_SMS. */
    public const string CHANNEL = 'fees.reminders.channel';

    public const string CHANNEL_APP = 'app';

    public const string CHANNEL_SMS = 'sms';

    /** The most reminder days a school may list (the setting's rule, and SaveReminderSettings'). */
    public const int MAX_DAYS = 10;

    /** The longest repeat after the last step, in days. */
    public const int MAX_REPEAT = 365;

    /** The longest text a school may write. */
    public const int MAX_TEMPLATE = 480;

    /**
     * The fewest days between two reminders sent to a family (review M3, ruled on the owner's behalf): a step that
     * falls due sooner waits. A rule of the sender, not a school's setting.
     */
    public const int MIN_GAP_DAYS = 7;

    /** A whole hour of the day (`10:00`): the run is queued hourly, so only the hour is honoured (review I1). */
    public const string SEND_AT_PATTERN = '/^([01]\d|2[0-3]):00$/';

    public function __construct(private Settings $settings) {}

    /** @return list<string> the channels a school may choose, in the screen's order: SMS only while it is on (SmsSwitch) */
    public static function channels(): array
    {
        return SmsSwitch::on() ? [self::CHANNEL_APP, self::CHANNEL_SMS] : [self::CHANNEL_APP];
    }

    public function enabled(): bool
    {
        return $this->settings->bool(self::ENABLED);
    }

    /** @return list<int> the steps' days after the oldest overdue due day */
    public function days(): array
    {
        return self::parseDays($this->settings->list(self::DAYS))
            ?? throw new LogicException('The stored reminder days are not ascending whole days above nothing.');
    }

    public function repeatDays(): int
    {
        return $this->settings->int(self::REPEAT);
    }

    /** `HH:00`, the school's hour the day's run starts from. */
    public function sendAt(): string
    {
        return $this->settings->string(self::SEND_AT);
    }

    /** The hour of sendAt(), 0 to 23. */
    public function sendHour(): int
    {
        // `HH:00` (SEND_AT_PATTERN) read as an int stops at the colon.
        return (int) $this->sendAt();
    }

    public function template(): string
    {
        return $this->settings->string(self::TEMPLATE);
    }

    /** One of channels(): a stored `sms` reads as `app` while SMS is off. */
    public function channel(): string
    {
        return SmsSwitch::on() ? $this->settings->string(self::CHANNEL) : self::CHANNEL_APP;
    }

    /** Whether reminders go by the app (inbox, push and email) rather than by SMS. */
    public function byApp(): bool
    {
        return $this->channel() === self::CHANNEL_APP;
    }

    public function openingArrears(): bool
    {
        return $this->settings->bool(self::OPENING_ARREARS);
    }

    /**
     * $days as whole days, or null unless there are one to MAX_DAYS and each is a whole number above nothing,
     * larger than the one before (so each is there once).
     *
     * @param  list<string>  $days
     * @return list<int>|null
     */
    public static function parseDays(array $days): ?array
    {
        $parsed = [];
        foreach ($days as $day) {
            // The (int) in the comparison is for the type alone: PHP compares a numeric string with an int as numbers.
            if (preg_match('/^[1-9]\d{0,2}$/', $day) !== 1 || ($parsed !== [] && (int) $day <= $parsed[array_key_last($parsed)])) { // @pest-mutate-ignore: RemoveIntegerCast
                return null;
            }
            $parsed[] = (int) $day;
        }

        return $parsed === [] || count($parsed) > self::MAX_DAYS ? null : $parsed;
    }
}
