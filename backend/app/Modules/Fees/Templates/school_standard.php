<?php

declare(strict_types=1);

use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Models\FeeHead;

/*
 * The standard school's fee setup (design 3.2; defaults D8 to D11): fixed reference data, copied into a school by
 * SwitchFeesOn once, the first time fees are switched on; after that the school owns its lists. The schedule's
 * default prices (Nu. 14,000 a month for tuition) go into the first draft of a year that has no published schedule
 * (StartScheduleDraft); the calendar's instalments and dates into each year's fee calendar (CreateFeeCalendar).
 *
 * Each head is [code, name, basis, applies to, income account system key, head system key], in list order. Every
 * head's concessions post to the account whose system key is `concession_account` (`fees.concessions`). Plain rows,
 * read by Support\FeesTemplate::rows().
 */

return [
    'heads' => [
        ['TUI', 'Tuition', FeeBasis::Plan, FeeAppliesTo::All, 'fees.income.tuition', null],
        // D10: once, on a student's first enrolment at the school.
        ['ADM', 'Admission', FeeBasis::OnceOnAdmission, FeeAppliesTo::All, 'fees.income.admission', null],
        ['DEV', 'Development', FeeBasis::OncePerYear, FeeAppliesTo::All, 'fees.income.development', null],
        // D9: assigned per student by the office (boarders), billed with the student's plan.
        ['HOS', 'Hostel', FeeBasis::Plan, FeeAppliesTo::Selected, 'fees.income.hostel', null],
        ['MES', 'Mess', FeeBasis::Plan, FeeAppliesTo::Selected, 'fees.income.mess', null],
        ['ENR', 'Enrichment program', FeeBasis::AdHoc, FeeAppliesTo::All, 'fees.income.enrichment', null],
        ['MIS', 'Miscellaneous', FeeBasis::AdHoc, FeeAppliesTo::All, 'fees.income.miscellaneous', null],
        // What a student owed on the switch-over date (C15 posts it against opening balance equity, not income).
        ['OPB', 'Opening balance', FeeBasis::AdHoc, FeeAppliesTo::All, 'fees.income.miscellaneous', FeeHead::OPENING_BALANCE],
    ],

    // D8: the contra-income account every head's concessions go to.
    'concession_account' => 'fees.concessions',

    // D11.
    'concession_types' => ['Scholarship', 'Staff child', 'Sibling', 'Hardship'],
    // D11: a concession is on Tuition unless another head is chosen (the propose form's default head, by code).
    'concession_head' => 'TUI',

    'schedule' => [
        // D1, the owner's required default: tuition Nu. 14,000 a month (in chhetrum), the same for every class (a null
        // class). For a plan head the amount is one month's price; for a once head it is the whole amount.
        'lines' => [
            ['head' => 'TUI', 'class' => null, 'amount' => 1_400_000],
        ],
        // D2: no plan discount (rates as numeric(9,6) takes them, by FeePlan value).
        'plan_terms' => ['monthly' => '0', 'quarterly' => '0', 'half_yearly' => '0', 'annual' => '0'],
    ],

    'calendar' => [
        // D4: each instalment is issued on this day of its first month and due on this day of it (no grace days).
        'issue_day' => 1,
        'due_day' => 10,
        // D2: each plan's instalments in a year and the months each covers, by FeePlan value: 12 of one month, 4 of
        // three (pilot plan F1.1), 2 of six, 1 of twelve, so Nu. 14,000, Nu. 42,000, Nu. 84,000 and Nu. 168,000
        // (CreateFeeCalendar in C3; the schedule screen's totals).
        'plans' => ['monthly' => [12, 1], 'quarterly' => [4, 3], 'half_yearly' => [2, 6], 'annual' => [1, 12]],
    ],
];
