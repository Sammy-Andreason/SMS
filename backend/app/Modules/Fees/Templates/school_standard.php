<?php

declare(strict_types=1);

use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Models\FeeHead;

/*
 * The standard school's fee setup (design 3.2; defaults D8 to D11): fixed reference data, copied into a school by
 * SwitchFeesOn once, the first time fees are switched on; after that the school owns its lists. C2 adds the
 * schedule's default prices (Nu. 14,000 a month for tuition) and C3 the calendar's defaults.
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
];
