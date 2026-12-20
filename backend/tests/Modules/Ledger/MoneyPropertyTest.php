<?php

declare(strict_types=1);

use Pest\Mutate\Plugins\Mutate;
use PHPUnit\Framework\Assert;
use Tests\Support\Money\ChecksBooksAfterEach;
use Tests\Support\Money\MoneyProperty;
use Tests\Support\Money\Operation;
use Tests\Support\Money\Operations;

/*
 * The money property (design 10.2): random fee operations, closes, reopens and replays through the real Actions keep
 * the books right after every step (LedgerChecker: every property of 10.2 that applies). Fixed seeds here;
 * `composer test:nightly` (NIGHTLY=1, the CI `nightly` job) runs random ones. A failure names its seed and the whole
 * batch: NIGHTLY_SEED_LIST=<the batch, in order> reruns it exactly, and MoneyProperty::run(<seed>, <steps>) repeats
 * one seed. Every operation that drives an Action (Operations::all(), so one added later is held to it too) must be
 * done at least once, not only picked: across the fixed seeds, and across a nightly batch (ruling C16: each random
 * seed is checked after every step, but "every operation done" is the batch's, and the run prints per seed the
 * operations it missed). An operation that always refuses, or never finds anything to do, fails here. The fixed seeds
 * must also each do at least half their steps and make twelve charges (a run that mostly refuses proves little); a
 * nightly seed is held to the invariants only (review N7).
 *
 * Each seed is its own test (a dataset), so its own database transaction (review I6 a: one transaction for many seeds
 * made each seed slower than the one before); the last test of the file judges "every operation done" from what the
 * seed tests added up, and is skipped on a run of part of the batch. The nightly entry point is the same file:
 * `composer test:nightly` (NIGHTLY=1; NIGHTLY_SEEDS, NIGHTLY_STEPS and NIGHTLY_SEED_LIST as before) prints the batch and
 * the line that runs it again first, then each seed's missed operations; a seed that fails prints the line that runs it
 * alone.
 */

/** At least this many charges a fixed-seed run, so the fee operations are more than a token. */
const MONEY_CHARGES_FLOOR = 12;

/**
 * What the fixed seeds must have done between them, besides every operation: count => what it is.
 *
 * @var array<string, string>
 */
const MONEY_REQUIRED_COUNTS = [
    // The concessions approved are written with later charges, and posted (P3).
    'concession adjustments' => 'concession written with a charge',
    // A payment for siblings, and one that left money in advance (so the advance tie-out has something to tie).
    'sibling payments' => 'payment for siblings',
    'payments with advance' => 'payment that left money in advance',
    // Advance used later (P8), by the apply advance operation too, and a payment for a closed month entered on today's
    // date (D19).
    'advance applied' => 'advance applied',
    'advance applied alone' => 'advance applied by the apply advance operation',
    'payments posted on today' => 'payment posted on today\'s date',
    // A void that reversed a later P8, and one that reversed a P9 of a release made while it stood (C9).
    'voids reversing a P8' => 'void reversing an advance applied',
    'voids reversing a P9' => 'void reversing a release',
    // A cancellation that released money paid, one that reversed a concession first, and a write-off (C10a).
    'cancellations releasing' => 'cancellation releasing a payment',
    'concessions reversed' => 'concession reversed by a cancellation',
    'write-offs' => 'write-off approved',
    // A cancellation by month, a concession written again on a part kept, and released money put back (C10a fix 1).
    'cancellations by month' => 'cancellation by month',
    'concessions written again' => 'concession written again',
    'released money put back' => 'released money put back',
    // A refund paid (P10), and a paid one voided, its journal reversed (C10b).
    'refunds paid' => 'refund paid',
    'paid refunds voided' => 'paid refund voided',
    // A student back in the month they left, the month after, and later (C16 carry 4); a plan set for two (N7).
    'returns in the month left' => 'return in the month left',
    'returns the month after' => 'return the month after leaving',
    'returns later' => 'return after a month away',
    'plans set for two' => 'plan set for two students at once',
    // Pilot plan F1.2 (the controller's extra b): a student put on the quarterly plan, so its charges are tied too.
    'quarterly plans set' => 'student put on the quarterly plan',
    // An instalment a published price change falls inside, issued as two charges (phase C review I2, re-review R3).
    'split instalments issued' => 'split instalment issued',
    // A bill at the limit, one approved when it was submitted, one sent to the principal, and one dated in a month
    // closed by the time it was approved, posted on today (E2a, ruling 5).
    'bills at the limit' => 'bill at the approval limit',
    'bills approved on submit' => 'bill approved when it was submitted',
    'bills sent to the principal' => 'bill sent to the principal',
    // Pilot plan B1.1: one above the principal's limit, sent to the director (and so decided by them when it is).
    'bills sent to a director' => 'bill sent to a director',
    // Pilot plan B2.2a: a security deposit carrying the journal number of a standing fee payment, as the same transfer.
    'deposits on a fee payment\'s transfer' => 'deposit on a fee payment\'s transfer',
    // Pilot plan B2.4b (its review, F3): a release that kept damages (P21) and one that used fees (P22 and the advance
    // it paid at once); B2.5: a paid release voided, its P20 reversed with the rest.
    'deposit releases with damages' => 'deposit release that kept damages',
    'deposit releases with fees' => 'deposit release that used fees',
    'paid deposit releases voided' => 'paid deposit release voided',
    'bills posted on today' => 'bill posted on today\'s date',
    // An approved bill voided by the principal, its journal reversed; one waiting withdrawn by its maker; an opening
    // bill recorded (P12), and one voided while the switch-over month was open (E2b).
    'approved bills voided' => 'approved bill voided',
    'bills withdrawn' => 'waiting bill withdrawn by its maker',
    'opening bills' => 'opening bill recorded',
    'opening bills voided' => 'opening bill voided',
    // Bills paid: one, several at once, a part, with tax deducted, in cash and by cheque, and a paid day in a closed
    // month posted on today; a payment voided, and one whose month was closed by then, reversed on today (E3).
    'bill payments of one bill' => 'payment of one bill',
    'bill payments of several bills' => 'payment of several bills of one supplier',
    'bill part payments' => 'part payment of a bill',
    'bill payments with tax deducted' => 'bill payment with tax deducted',
    'bill payments in cash' => 'bill paid in cash',
    'bill payments by cheque' => 'bill paid by cheque',
    'bill payments posted on today' => 'bill payment posted on today\'s date',
    'bill payments voided' => 'bill payment voided',
    'bill payment voids reversed on today' => 'bill payment voided after its month closed',
    'petty cash vouchers' => 'petty cash voucher recorded',
    'petty cash vouchers posted on today' => 'petty cash voucher posted on today\'s date',
    'petty cash vouchers voided' => 'petty cash voucher voided',
    'petty cash voids reversed on today' => 'petty cash voucher voided after its month closed',
    // Money into the float and out of it, and a bank charge and bank interest (F1).
    'petty cash top-ups' => 'petty cash top-up',
    'transfers out of petty cash' => 'transfer out of petty cash',
    // The cash guard lets a payout through, not only refuses (full test fix review M4): beside a bill paid in cash
    // above, a transfer out of cash on hand and a refund paid in cash. A deposit refund paid in cash is counted
    // ("deposit releases paid in cash") but not required: no fixed seed pays one in cash, and DepositRefundPaidTest
    // holds both its success and its refusal.
    'transfers out of cash on hand' => 'transfer out of cash on hand',
    'refunds paid in cash' => 'refund paid in cash',
    'bank charges' => 'bank charge',
    'bank interest' => 'bank interest',
    // The opening check settled before the switch-over month was closed (G4).
    'openings settled at the close' => 'opening settled at the close',
    // G5: every operation of design 10.2 counted where it took effect, and a bank charge or interest for a closed month
    // posted on today's date (the Phase F carry: F1 re-review m4).
    'bills approved' => 'bill approved by the principal',
    'transfers' => 'transfer recorded',
    'bank adjustments' => 'bank charge or interest recorded',
    'bank adjustments posted on today' => 'bank adjustment posted on today\'s date',
    'manual journals reversed' => 'manual journal reversed',
    'months closed' => 'month closed through the checklist',
    // Pilot plan F2.2: a plan discount earned by money received in time, and posted (P23).
    'plan discounts given' => 'plan discount given for paying in time',
    // Pilot plan F2.3: a plan discount taken back by a void, a release, a cancellation or a write-off (P23 reversed).
    'plan discounts taken back' => 'plan discount taken back',
    // Pilot plan F3.1: a leaver settled under the half-year rule, and one who keeps a plan discount through it (R198).
    'leavers settled under the half-year rule' => 'leaver settled under the half-year rule',
    'plan discounts kept by a half-year leaver' => 'half-year leaver keeping a plan discount',
];

/**
 * What explains a seed that closes no month (G4 review minor 1): a close refused as blocked, counted by its check, or
 * refused as the month had not ended (July, today's month; G fix wave A).
 */
const MONEY_CLOSE_BLOCKS = ['closes blocked by the opening', 'closes blocked by an earlier month open', 'closes blocked by another check', 'closes refused as not ended'];

/**
 * The fixed seeds: a few that together do every operation and count, in this order. When the generator changes,
 * find another over a time-capped run of candidate seeds (the plan's as-built blocks say which were checked).
 *
 * @return array<string, array{int, int}>
 */
function moneySeeds(): array
{
    // L4 added the opening journal operations: 4 and 29. Seed 24 met a second re-issue refused as "not the return"
    // instead of "nothing to re-issue", fixed in Fees (L3 fix round 3). All of seeds 1 to 60 pass.
    // E2a added the bill operations (add, approve, reject), which changes what every seed does: seeds 1 to 60 (160
    // steps, each run on its own) all pass, and 4, 29 and 37 between them do every operation and count; 24 no longer
    // adds anything they do not, so 37 takes its place. E2a fix round 1 (every maker of a bill kept): seeds 1 to 60
    // checked again, all pass, and 4, 29 and 37 still do every operation and count.
    // E2b added "void a bill" and "add an opening bill": seeds 1 to 60 (160 steps, each in its own process) all pass,
    // and 6, 29 and 50 between them do every operation and count (4, 29 and 37 now miss four of the counts).
    // E3 added "pay bills" and "void a bill payment": seeds 1 to 60 at 160 steps (each in its own process) all pass, as
    // do 61 to 120 at 160 steps and 1 to 60 at 240. A split instalment, rare before (2 of 60 seeds), is reached by none
    // of those; a search from 121 at 160 steps first finds one at 148 (121 to 148 all pass). 1, 136 and 148 between
    // them do every operation and count (6, 29 and 50 now miss nine between them).
    // E4 added "spend petty cash" and "void a petty cash voucher": seeds 1 to 60 at 160 steps (each in its own process)
    // all pass. A split instalment is issued by 1 seed of the 60 (18), and no three seeds do every operation and count,
    // so the set is four: 18, 27, 29 and 36 (1, 136 and 148 no longer cover it).
    // Phase E fix wave item 5 added "confirm an opening bill" (interim seeds 97, 165, 172 and 209). Item 6 gave each
    // module a fixed share of the draws (Operations::SHARES) and the run a Payables record of its own, which moved
    // every seed again: seeds 1 to 160 at 160 steps, each its own test, all pass (8.9 s a seed on average, 13.2 s at
    // most), and 28, 40, 82, 140 and 154 between them do every operation and count (a petty cash void reversed on
    // today is the rarest: 3 seeds of the 160).
    // F1 added Banking's four operations (transfer money, void a transfer, record a bank adjustment, void a bank
    // adjustment) in its held-back share, which moved every seed again: seeds 1 to 120 at 160 steps, each its own test,
    // all pass (14.0 s a seed on average, 19.9 s at most). No three or four of them do every operation and count
    // between them (a bill payment posted on today is the rarest: 2 seeds of the 120, then a petty cash void reversed
    // on today, 3); 3, 10, 34, 38 and 78 do.
    // F1 fix round 1 posts a bank adjustment on today's date a quarter of the time (one more draw), which moved every
    // seed again: seeds 1 to 120 at 160 steps, each its own test, all pass (14.6 s a seed on average, 20.8 s at most);
    // no three or four of them cover everything (a bill payment posted on today: 3 seeds of 120), and 1, 13, 25, 80 and
    // 91 do.
    // Phase F fix wave B added "record outstanding items at switch-over" and "void outstanding items" (review I-3),
    // which moved every seed again: seeds 1 to 60 at 160 steps, each its own test, all pass; 1, 3, 22, 37 and 44
    // between them do every operation and count (a bill payment void reversed on today is the rarest: 1 seed of the 60).
    // G4 closes and reopens through the checklist, in order (the next month mostly, the latest closed to reopen), and
    // settles the opening check before the switch-over month is closed; ordered closes move every seed from the first
    // close on (1, 3, 22, 37 and 44 now miss a split instalment, a petty cash voucher posted on today, and a petty cash
    // void and a bill payment void reversed on today). Seeds 1 to 160 at 160 steps, each its own test, all pass; no four
    // of them do every operation and count (a bill payment void reversed on today: 1 seed of the 160, 159; a bill
    // payment posted on today: 2), and 18, 37, 53, 141 and 159 do (an opening settled at the close too).
    // G5 added counts only (no draw changed, so every seed does what it did): bills approved, transfers, bank
    // adjustments, manual journals reversed and months closed, which the five reach, and a bank adjustment posted on
    // today, which none of them does; seed 2 does (a survey of seeds 1 to 44: 2, 9, 10 and 43 do), so it joins
    // them as a sixth.
    // Pilot plan B2.2a added "take a deposit" (and the count of one on a fee payment's transfer), which moved every
    // seed again: seeds 1 to 90 at 160 steps, each its own test, all pass; 1, 8, 14, 30, 36 and 90 between them do
    // every operation and count (a split instalment, a bill payment posted on today and a bill payment void reversed on
    // today are the rarest: 2 seeds of the 90 each).
    // Pilot plan B2.2b added "void a deposit", which moved every seed again: seeds 1 to 180 at 160 steps, each its own
    // test, all pass and each does half its steps and twelve charges. None of 1 to 90 posts a bill payment on today
    // (91 and 107 of the 180 do); a bill payment void reversed on today is reached by 2 seeds (66, 74), a split
    // instalment by 4. 25, 66, 91, 113 and 140 between them do every operation and count (1, 8, 14, 30, 36 and 90 no
    // longer re-issue a returned student's months).
    // Pilot plan B2.3 added "record an opening deposit", which moved every seed again: seeds 1 to 180 at 160 steps,
    // each its own test (6 parallel files), all pass and each does half its steps and twelve charges. A bill payment
    // posted on today is reached by 2 seeds (74, 146), a bill payment void reversed on today by 2 (8, 129), a split
    // instalment by 5. 4, 8, 74, 106 and 160 between them do every operation and count, found by an exact cover
    // search (25, 66, 91, 113 and 140 no longer do).
    // Pilot plan B2.4b added "ask to release a deposit", "approve a deposit release" and "reject a deposit release",
    // which moved every seed again: seeds 1 to 360 at 160 steps, each its own test, all keep the books right (38 and
    // 129 do fewer than half their steps or too few charges), but none posts a bill payment on today's date. That path
    // needs a bill paid on a day of a closed month and the step's choice to post it on today; the choice, a quarter of
    // the time before, is now half the time (ruling R125). Then seeds 1 to 180: a bill payment posted on today is
    // reached by 3 (8, 37, 49), a bill payment void reversed on today by 3 (2, 14, 158); 2, 49, 55, 91 and 147 between
    // them do every operation and count, found by an exact cover search (4, 8, 74, 106 and 160 no longer do).
    // Pilot plan B2.5 added "pay a deposit release" and "void a deposit release", and required a release that kept
    // damages, one that used fees (B2.4b review F3) and a paid release voided, which moved every seed again: seeds 1
    // to 180 at 160 steps, each its own test, all keep the books right (107 makes too few charges). A paid release
    // voided is reached by 6 (40, 71, 89, 98, 145, 179), a bill payment void reversed on today by 4, a bill payment
    // posted on today by 4; 3, 13, 42, 143 and 145 between them do every operation and count (exact cover search).
    // Pilot plan F1.1 added the quarterly plan, which "set a plan" picks among four, and that moved every seed again
    // (3, 13, 42, 143 and 145 no longer void a payment that reversed a release). Seeds 1 to 180 at 160 steps, each its
    // own test (6 parallel files): 56 and 82 met a replayed void of a void release signed in as the principal. F1.2's
    // fix (ruling C-9) made VoidDepositRelease refuse a void release as voided already, whoever retries it, so the
    // harness keeps its original sign-in (the accountant for a requested release, the principal otherwise). Then all
    // keep the books right (107 makes too few charges). A bill payment void reversed on today is reached by 4, a bill
    // payment posted on today by 4, a paid release voided by 6; 8, 13, 16, 89 and 101 between them do every operation
    // and count (exact cover search).
    // Pilot plan F2.2 added "pay a pay-by charge in time" and the count "plan discounts given", and on even seeds the
    // school publishes pay-by days and puts Pema on annual (ruling R169), which moved every seed again (8, 13, 16, 89
    // and 101 no longer do every operation). Seeds 1 to 180 at 160 steps, each its own test, all keep the books right
    // (52, 173 and 180 make too few charges); a split instalment is reached by 1 (88), a bill payment posted on today
    // by 2, a petty cash voucher posted on today by 3; 4, 5, 16, 23, 24, 88 and 97 between them do every operation and
    // count (exact cover search).
    // Stage 2 part 3 F5 added "confirm a payment claim", which moved every seed again (the six missed a returned
    // student's months away settled and an opening bill confirmed). Seeds 1 to 320 at 160 steps, each its own test:
    // all pass but 252, which meets "A re-issue cancels no more than it reversed" in CancelCharge at step 127, as it
    // does with each claim posted by the web form's RecordPayment instead (so not the claim's; reported in F5), and
    // 312 once, out of shared memory under load, green on a rerun. The rarest: a bill payment posted on today (276
    // and 293), a petty cash void reversed on today (208, 216 and 295) and a bill payment void reversed on today (5
    // seeds). 36, 247, 293 and 295 between them do every operation and count.
    // The merge of Stage 2 into the pilot plan (ruling R176) put both lines' operations in one pool, which moved every
    // seed again (the eleven of both sides never re-issued a returned student's months). Seeds 1 to 180 at 160 steps,
    // each its own test (6 parallel files): all keep the books right (3, 52, 54, 60, 100 and 102 do fewer than half
    // their steps or too few charges). A split instalment is reached by 1 (143), a bill payment posted on today by 2,
    // a bill payment void reversed on today by 2; 21, 50, 74, 105, 108 and 143 between them do every operation and
    // count (exact cover search).
    // Pilot plan F2.3 lifted R168 (cancel, settle, re-issue and settle away now reach charges with a discount in
    // force), made a void and a release settle plan discounts, and added "plan discounts taken back": every seed moved
    // (21, 50, 74, 105, 108, 143 no longer did a bank adjustment posted on today). Seeds 1 to 180 at 160 steps, each its
    // own test, all keep the books right (3, 52, 54, 60, 102 fall under the floor); 16, 108, 131, 141, 143 and 156 do
    // every operation and count. Then a release by hand moved surplus in-time money back as a void does: the 90 even
    // seeds of the 180 (the odd ones give no discount) checked again, all keep the books right, the cover unchanged.
    // No seed gave a discount after a void or release, or moved in-time money back for one (PlanDiscountLostTest
    // covers both).
    // Pilot plan F3.1: a seed a multiple of six charges leavers through the half-year (only 108 and 156 of the six
    // move), and every settlement is checked never to cancel, ask or take back anything on a charge with a plan
    // discount in force and no concession (R198). The 60 multiples of six from 6 to 360 at 160 steps, each its own
    // test (6 parallel files), all keep the books right (54, 60, 102 and 324 fall under the floor); a half-year
    // settlement that cancelled something is reached by 8 of them (156 among them), a half-year leaver whose
    // discounted charge the settlement read and left whole by 6, 66, 84, 138, 204, 252 and 348. The six still do every
    // operation and count; 6 is added for the new one.
    // Pilot plan F3.2: a returned student's months away start after the half-year they left in, on a seed charging
    // leavers through it, so 108 and 156 came back inside it and no longer settled any (none of the seven did). Seeds 1
    // to 180 at 160 steps, each its own test (6 parallel files): all keep the books right (3, 52, 54, 60 and 102 fall
    // under the floor); 20 settle a returned student's months away, and 40 joins the seven, which still do the rest.
    // Z1: seed 6 took a shorter path (119 steps, no half-year leaver keeping a discount) when a demo seed had run
    // before it in the same process: "pay a pay-by charge in time" picked by position from
    // Outstanding::planDiscountFacts(), which read its charges with no order, so the table's row order after the demo
    // seed's rolled-back writes chose another charge at step 1. The read is now in id order, and the run freezes the
    // clock before it makes its school and seeds Faker with the seed: seed 6 replays the same 123 steps every time.
    return ['seed 6' => [6, 160], 'seed 16' => [16, 160], 'seed 40' => [40, 160], 'seed 108' => [108, 160], 'seed 131' => [131, 160], 'seed 141' => [141, 160], 'seed 143' => [143, 160], 'seed 156' => [156, 160]];
}

/**
 * The closes refused as blocked, by the check that held them, as the nightly run prints them.
 *
 * @param  array<string, int>  $counts
 */
function moneyCloseBlocks(array $counts): string
{
    $blocks = array_filter(array_intersect_key($counts, array_flip(MONEY_CLOSE_BLOCKS)));

    return $blocks === [] ? 'no close blocked' : implode(', ', array_map(fn (string $why, int $times): string => "{$why}: {$times}", array_keys($blocks), $blocks));
}

/**
 * The operations of Operations::all() that drive an Action and were not done in $done.
 *
 * @param  array<string, int>  $done
 * @return list<string>
 */
function operationsMissed(array $done): array
{
    $driving = array_map(fn (Operation $operation): string => $operation->name, array_filter(Operations::all(), fn (Operation $operation): bool => $operation->action !== null));

    return array_values(array_diff($driving, array_keys(array_filter($done))));
}

/**
 * What the seeds run so far in this process did between them (review I6 a): each seed is its own test, so its own
 * database transaction, and adds what it did here; the last test of the file reads it. Given a seed and what it did,
 * adds them; the tally so far either way.
 *
 * @param  array<string, int>|null  $ran
 * @return array{seeds: list<int>, done: array<string, int>}
 */
function moneyTally(?int $seed = null, ?array $ran = null): array
{
    /** @var array{seeds: list<int>, done: array<string, int>} $tally */
    static $tally = ['seeds' => [], 'done' => []];
    if ($seed !== null && $ran !== null) {
        $tally['seeds'][] = $seed;
        foreach ($ran as $name => $count) {
            $tally['done'][$name] = ($tally['done'][$name] ?? 0) + $count;
        }
    }

    return $tally;
}

/**
 * The nightly batch (`composer test:nightly`): ten random seeds of 300 steps by default; NIGHTLY_SEEDS and NIGHTLY_STEPS
 * change them (a short local run), and NIGHTLY_SEED_LIST=a,b,c runs those seeds instead, in that order (a failed batch
 * again, review I3). The batch and the line that runs it again are printed before any seed runs.
 *
 * @return array<string, array{int, int}>
 */
function nightlySeeds(): array
{
    $steps = max(1, (int) (getenv('NIGHTLY_STEPS') ?: 300));
    $list = array_values(array_filter(array_map(intval(...), explode(',', (string) getenv('NIGHTLY_SEED_LIST')))));
    $seeds = $list !== [] ? $list : array_map(fn (): int => random_int(1, PHP_INT_MAX), range(1, max(1, (int) (getenv('NIGHTLY_SEEDS') ?: 10))));
    fwrite(STDERR, 'money property: seeds '.implode(', ', $seeds).", {$steps} steps each; to run this batch again: ".nightlyAgain($seeds, $steps)."\n");

    $batch = [];
    foreach ($seeds as $seed) {
        $batch["seed {$seed}"] = [$seed, $steps];
    }

    return $batch;
}

/** @param  list<int>  $seeds */
function nightlyAgain(array $seeds, int $steps): string
{
    return 'NIGHTLY_SEED_LIST='.implode(',', $seeds)." NIGHTLY_STEPS={$steps} composer test:nightly";
}

$nightly = getenv('NIGHTLY') === '1';
$batch = $nightly ? nightlySeeds() : moneySeeds();

/*
 * One test per seed (review I6 a): each seed runs in its own database transaction, so a seed's checks read its own
 * school's rows only and the run takes as long as its seeds apart (one transaction for many seeds made each seed slower
 * than the last). Each run checks its own school after every step and at its end (LedgerChecker); the after-each check
 * would add nothing.
 */
it('property: random operations keep the books right, seed by seed', function (int $seed, int $steps) use ($nightly): void {
    ChecksBooksAfterEach::leaveUnchecked('each run checks its own books after every step and at its end');
    try {
        $summary = MoneyProperty::run($seed, $steps);
    } catch (Throwable $e) {
        if ($nightly) {
            fwrite(STDERR, "money property failed at seed {$seed}; to run it alone: NIGHTLY_SEED_LIST={$seed} NIGHTLY_STEPS={$steps} composer test:nightly\n");
        }

        throw $e;
    }

    expect($summary['done'] + $summary['refused'])->toBe($summary['taken'], "seed {$seed}: a step neither done nor refused");
    $ran = [...$summary['doneBy'], ...$summary['counts']];
    if ($nightly) {
        // A nightly seed is held to the invariants only (review N7); what it missed is printed for the batch.
        $missed = operationsMissed($ran);
        fwrite(STDERR, "  seed {$seed}: {$summary['done']} of {$summary['taken']} steps done; missed: ".($missed === [] ? 'none' : implode('; ', $missed))
            ."; months closed: {$summary['counts']['months closed']} of {$summary['counts']['month closes tried']} tried; ".moneyCloseBlocks($summary['counts'])."\n");
    } else {
        expect($summary['taken'])->toBeGreaterThan(0, "seed {$seed}")
            ->and($summary['done'] * 2)->toBeGreaterThanOrEqual($summary['taken'], "seed {$seed}: fewer than half the steps were done")
            ->and($summary['charges'])->toBeGreaterThanOrEqual(MONEY_CHARGES_FLOOR, "seed {$seed}: dues generation made too few charges");
    }
    // A seed that tried to close a month and closed none says why (G4 review minor 1): each refusal is counted by the
    // blocking check that held it; none counted would be a close refused for a reason the run cannot name.
    if ($summary['counts']['month closes tried'] > 0 && $summary['counts']['months closed'] === 0) {
        expect(array_sum(array_intersect_key($summary['counts'], array_flip(MONEY_CLOSE_BLOCKS))))->toBeGreaterThan(0, "seed {$seed}: no month closed, and no blocking check named");
    }
    moneyTally($seed, $ran);
})->with($batch);

/*
 * Every operation done across the batch (ruling C16), and for the fixed seeds every count: read from what the seed
 * tests above added, so it runs last in this file. A run that picked its tests (a filter, a mutant's run) cannot judge
 * the whole and is skipped; any other run with a seed missing fails here (a seed that failed has failed already).
 */
it('property: every operation is done across the batch', function () use ($batch, $nightly): void {
    $tally = moneyTally();
    $expected = array_map(fn (array $seed): int => $seed[0], array_values($batch));
    $ran = $tally['seeds'];
    sort($expected);
    sort($ran);
    if ($ran !== $expected) {
        $argv = array_values(array_filter((array) ($_SERVER['argv'] ?? []), is_string(...)));
        $mutating = getenv(Mutate::ENV_MUTATION_TESTING);
        if (MoneyProperty::picksTests($argv, is_string($mutating) ? $mutating : null)) {
            Assert::markTestSkipped('Judged only after every seed of the batch ran in this process (this run picked its tests).');
        }
        Assert::fail('The batch check needs every seed of the batch run before it in this process; missing: '.implode(', ', array_diff($expected, $ran)).' (a seed that failed, or a change of test order or distribution).');
    }

    expect(operationsMissed($tally['done']))->toBe([], 'operations not done across the '.count($expected).($nightly ? ' nightly' : ' fixed').' seeds');
    if (! $nightly) {
        foreach (MONEY_REQUIRED_COUNTS as $count => $what) {
            expect($tally['done'][$count] ?? 0)->toBeGreaterThan(0, "no {$what} across the fixed seeds");
        }
    }
});
