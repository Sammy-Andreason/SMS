<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * An overdue reminder's text (design 9.2, D30): the school's template (`fees.reminders.template`) with its
 * placeholders filled. Only these four exist, so the text can hold nothing about the student beyond the first name
 * and what is overdue (carry 11): no full name, no class, no balance detail.
 *
 * The values are kept short so the default text stays one SMS segment where the names allow (G16): the amount in
 * whole ngultrum with the thousands grouped (`14,000`; chhetrum only when there are some, `14,000.50`); the day as
 * `10 Mar`, with the year only when it is not this year's (`10 Dec 2025`). With a school short name of 20 (the
 * most it may be) and Nu. 14,000, a first name of up to 11 letters fits one segment (RemindersTest pins it).
 */
final class ReminderText
{
    /** D30's text (design 9.2), the setting's default. */
    public const string DEFAULT = 'Dear parent, fees of Nu. {amount} for {first_name} are overdue since {date}. Please pay and share the journal number with the accounts office. {school_short_name}';

    /** @var list<string> the placeholders a template may hold */
    public const array PLACEHOLDERS = ['{amount}', '{first_name}', '{date}', '{school_short_name}'];

    public static function render(string $template, Money $amount, string $firstName, CarbonImmutable $since, CarbonImmutable $today, string $shortName): string
    {
        return str_replace(self::PLACEHOLDERS, [$amount->formatShort(), $firstName, self::day($since, $today), $shortName], $template);
    }

    /**
     * The `{...}` words of $template that are not placeholders (a typo, or a value the text may not hold).
     *
     * @return list<string>
     */
    public static function unknownPlaceholders(string $template): array
    {
        preg_match_all('/\{[^{}]*\}/', $template, $found);

        return array_values(array_unique(array_diff($found[0], self::PLACEHOLDERS)));
    }

    /** The overdue day as a reminder says it, by SMS or by the app: `10 Mar`, or `10 Dec 2025` in another year. */
    public static function day(CarbonImmutable $since, CarbonImmutable $today): string
    {
        return $since->format($since->year === $today->year ? 'j M' : 'j M Y');
    }
}
