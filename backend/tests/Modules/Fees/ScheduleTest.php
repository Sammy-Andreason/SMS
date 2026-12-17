<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\SaveScheduleDraft;
use App\Modules\Fees\Actions\StartScheduleDraft;
use App\Modules\Fees\Actions\SwitchFeesOn;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeeScheduleLine;
use App\Modules\Fees\Models\FeeSchedulePlanTerm;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\ScheduleStatus;
use App\Modules\Fees\Support\SchedulePrices;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActsInSchool;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * $school with Books setup complete, its 2026 year current (1 March to 15 December) and class V, and fees switched
 * on by its accountant (signed in), so the year has its first draft.
 *
 * @return array{year: AcademicYear, five: SchoolClass, draft: FeeScheduleVersion, tuition: FeeHead, accountant: User}
 */
function scheduleSchool(School $school): array
{
    $accountant = feesBooksOf($school);
    $fixtures = yearAndClassV();
    app(SwitchFeesOn::class)->handle(CarbonImmutable::parse('2026-11-01'));

    return [
        ...$fixtures,
        'draft' => FeeScheduleVersion::query()->where('academic_year_id', $fixtures['year']->id)->sole(),
        'tuition' => FeeHead::query()->where('code', 'TUI')->sole(),
        'accountant' => $accountant,
    ];
}

/** Publishes $draft from $month with the grid it holds (as the screen submits it). */
function publishSchedule(FeeScheduleVersion $draft, string $month): void
{
    $draft->load(['lines', 'terms']);
    $lines = array_map(fn (array $line): array => ['head_id' => $line['head_id'], 'class_id' => $line['class_id'], 'amount' => $line['amount']], $draft->priceLines());
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse($month), $lines, $draft->rates());
}

/**
 * A version's lines as [head code, class name or null, amount], sorted.
 *
 * @return list<array{string, string|null, string}>
 */
function scheduleLines(FeeScheduleVersion $version): array
{
    $lines = array_map(fn (FeeScheduleLine $line): array => [
        FeeHead::query()->findOrFail($line->fee_head_id)->code,
        $line->class_id === null ? null : SchoolClass::query()->findOrFail($line->class_id)->name,
        $line->amount->format(),
    ], FeeScheduleLine::query()->where('fee_schedule_version_id', $version->id)->get()->all());
    sort($lines);

    return $lines;
}

/**
 * @param  list<array{head_id: string, class_id: string|null, amount: Money}>  $lines
 * @param  array<string, string>  $rates
 */
function saveDraft(FeeScheduleVersion $draft, array $lines, array $rates = []): void
{
    app(SaveScheduleDraft::class)->handle($draft, $lines, $rates);
}

/**
 * Publishes $draft from March 2026 with $lines and $rates, as the screen submits them.
 *
 * @param  array<array-key, array{head_id: string, class_id: string|null, amount: Money}>  $lines
 * @param  array<string, string>  $rates
 */
function publishGrid(FeeScheduleVersion $draft, array $lines, array $rates = []): void
{
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'), $lines, $rates);
}

/** @return array<string, string> plan => rate */
function scheduleRates(FeeScheduleVersion $version): array
{
    $rates = [];
    foreach (FeeSchedulePlanTerm::query()->where('fee_schedule_version_id', $version->id)->get() as $term) {
        $rates[$term->plan->value] = $term->discount_rate;
    }
    ksort($rates);

    return $rates;
}

it('switching fees on starts a draft with Nu. 14,000 for every class', function (): void {
    [$a] = twoSchools();
    ['year' => $year, 'five' => $five, 'draft' => $draft, 'tuition' => $tuition] = scheduleSchool($a);

    // D1 and D2: one line, tuition for every class at Nu. 14,000 a month; every plan with no discount. A draft,
    // dated from the year's first month until it is published.
    expect($draft->status)->toBe(ScheduleStatus::Draft)
        ->and($draft->effective_from->toDateString())->toBe('2026-03-01')
        ->and(scheduleLines($draft))->toBe([['TUI', null, 'Nu. 14,000.00']])
        ->and(scheduleRates($draft))->toBe(['annual' => '0.000000', 'half_yearly' => '0.000000', 'monthly' => '0.000000', 'quarterly' => '0.000000'])
        ->and(auditTextIn($a, $draft->id)[0])->toStartWith('fees.schedule.created ');

    // A draft prices nothing: nothing is charged until it is published (R2).
    expect(SchedulePrices::forYear($year->id)->unitPrice($tuition->id, $five->id, CarbonImmutable::parse('2026-04-01')))->toBeNull();

    // The start page again (the day-one correction) makes no second draft, nor after the draft is published.
    app(SwitchFeesOn::class)->handle(CarbonImmutable::parse('2026-12-01'));
    expect(FeeScheduleVersion::query()->count())->toBe(1);
    publishSchedule($draft, '2026-03-01');
    app(SwitchFeesOn::class)->handle(CarbonImmutable::parse('2026-11-01'));
    expect(FeeScheduleVersion::query()->count())->toBe(1);

    // Published, it prices every class at Nu. 14,000 from March, for the year's twelve fee months.
    $book = SchedulePrices::forYear($year->id);
    expect($book->unitPrice($tuition->id, $five->id, CarbonImmutable::parse('2026-03-01'))?->amount->chhetrum)->toBe(1_400_000)
        ->and($book->unitPrice($tuition->id, $five->id, CarbonImmutable::parse('2027-02-01'))?->amount->chhetrum)->toBe(1_400_000)
        ->and($book->discountRate(FeePlan::Annual, CarbonImmutable::parse('2026-03-01')))->toBe('0.000000');

    // Another school sees none of it.
    expect(inSchool(School::factory()->create(), fn (): int => FeeScheduleVersion::query()->count()))->toBe(0);
});

it('a school with no current year starts its draft from the schedule screen\'s action', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    app(SwitchFeesOn::class)->handle(CarbonImmutable::parse('2026-11-01'));
    expect(FeeScheduleVersion::query()->count())->toBe(0);

    ['year' => $year] = yearAndClassV();
    $draft = app(StartScheduleDraft::class)->handle($year);

    // The template's prices, and asking again gives the same draft: a year has one.
    expect(scheduleLines($draft))->toBe([['TUI', null, 'Nu. 14,000.00']])
        ->and(app(StartScheduleDraft::class)->handle($year)->id)->toBe($draft->id)
        ->and(FeeScheduleVersion::query()->count())->toBe(1);
});

it('saves a draft: a class price over every class, the plan discounts, and refuses what it cannot price', function (): void {
    [$a] = twoSchools();
    ['five' => $five, 'draft' => $draft, 'tuition' => $tuition] = scheduleSchool($a);
    $development = FeeHead::query()->where('code', 'DEV')->sole();
    $line = fn (FeeHead $head, ?SchoolClass $class, int $ngultrum): array => ['head_id' => $head->id, 'class_id' => $class?->id, 'amount' => Money::ngultrum($ngultrum)];

    saveDraft($draft, [$line($tuition, null, 14_000), $line($tuition, $five, 15_000), $line($development, null, 3_000)], ['half_yearly' => '0.05', 'annual' => '0.1']);
    expect(scheduleLines($draft))->toBe([['DEV', null, 'Nu. 3,000.00'], ['TUI', null, 'Nu. 14,000.00'], ['TUI', 'V', 'Nu. 15,000.00']])
        ->and(scheduleRates($draft))->toBe(['annual' => '0.100000', 'half_yearly' => '0.050000', 'monthly' => '0.000000', 'quarterly' => '0.000000']);

    // The list is the whole price list: a line left out is removed (audited), one changed is updated.
    $classLine = FeeScheduleLine::query()->where('class_id', $five->id)->sole();
    saveDraft($draft, [$line($tuition, null, 14_500), $line($development, null, 3_000)]);
    expect(scheduleLines($draft))->toBe([['DEV', null, 'Nu. 3,000.00'], ['TUI', null, 'Nu. 14,500.00']])
        ->and(auditTextIn($a, $classLine->id)[1])->toStartWith('fees.schedule_line.deleted ');

    $mess = FeeHead::query()->where('code', 'MES')->sole();
    $mess->forceFill(['archived_at' => now()])->save();
    $archivedClass = SchoolClass::factory()->create(['name' => 'Old', 'archived_at' => now()]);
    $refusals = [
        // An ad hoc head is never generated, so it has no schedule price; nor has an archived head.
        refusedWith(fn () => saveDraft($draft, [$line(FeeHead::query()->where('code', 'MIS')->sole(), null, 100)])),
        refusedWith(fn () => saveDraft($draft, [$line($mess, null, 100)])),
        refusedWith(fn () => saveDraft($draft, [$line($tuition, $archivedClass, 100)])),
        // A head with no price is left out, never given 0.
        refusedWith(fn () => saveDraft($draft, [$line($tuition, null, 0)])),
        refusedWith(fn () => saveDraft($draft, [$line($tuition, null, 14_000), $line($tuition, null, 15_000)])),
        refusedWith(fn () => saveDraft($draft, [], ['annual' => '1'])),
        refusedWith(fn () => saveDraft($draft, [], ['annual' => '0.1234567'])),
        refusedWith(fn () => saveDraft($draft, [], ['annual' => '-0.1'])),
        refusedWith(fn () => saveDraft($draft, [], ['weekly' => '0'])),
    ];
    expect($refusals)->toBe([
        '0|fees.schedule.head_invalid',
        '0|fees.schedule.head_invalid',
        '0|fees.schedule.class_invalid',
        '0|fees.schedule.amount_positive',
        '1|fees.schedule.line_duplicate',
        'plan_rates.annual|fees.schedule.rate_invalid',
        'plan_rates.annual|fees.schedule.rate_invalid',
        'plan_rates.annual|fees.schedule.rate_invalid',
        'plan_rates|fees.schedule.plan_invalid',
    ])->and(scheduleLines($draft))->toBe([['DEV', null, 'Nu. 3,000.00'], ['TUI', null, 'Nu. 14,500.00']]);

    // fees.setup.manage: the principal does not set prices.
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Principal));
    expect(fn () => saveDraft($draft, []))->toThrow(AuthorizationException::class);
});

it('publishes exactly the grid it is given, in one go, and refuses an empty one', function (): void {
    [$a] = twoSchools();
    ['five' => $five, 'draft' => $draft, 'tuition' => $tuition] = scheduleSchool($a);

    // Ruling M3: a draft that prices nothing is not published (the year would charge nothing from that month).
    expect(refusedWith(fn () => publishGrid($draft, [])))->toBe('form|fees.schedule.no_lines')
        ->and($draft->refresh()->status)->toBe(ScheduleStatus::Draft)
        ->and(scheduleLines($draft))->toBe([['TUI', null, 'Nu. 14,000.00']]);

    // A refused line refuses the publish too, and changes nothing.
    expect(refusedWith(fn () => publishGrid($draft, ['cell' => ['head_id' => $tuition->id, 'class_id' => null, 'amount' => Money::zero()]])))->toBe('cell|fees.schedule.amount_positive')
        ->and($draft->refresh()->status)->toBe(ScheduleStatus::Draft);

    // What the publisher submitted is what is published (ruling I1), whatever the draft held.
    publishGrid($draft, [
        ['head_id' => $tuition->id, 'class_id' => null, 'amount' => Money::ngultrum(14_000)],
        ['head_id' => $tuition->id, 'class_id' => $five->id, 'amount' => Money::ngultrum(15_000)],
    ], ['annual' => '0.05']);
    expect($draft->refresh()->status)->toBe(ScheduleStatus::Published)
        ->and(scheduleLines($draft))->toBe([['TUI', null, 'Nu. 14,000.00'], ['TUI', 'V', 'Nu. 15,000.00']])
        ->and(scheduleRates($draft)['annual'])->toBe('0.050000');
});

it('a new draft copied from a published version leaves out heads and classes archived since', function (): void {
    [$a] = twoSchools();
    ['year' => $year, 'five' => $five, 'draft' => $draft, 'tuition' => $tuition] = scheduleSchool($a);
    $hostel = FeeHead::query()->where('code', 'HOS')->sole();
    saveDraft($draft, [
        ['head_id' => $tuition->id, 'class_id' => null, 'amount' => Money::ngultrum(14_000)],
        ['head_id' => $tuition->id, 'class_id' => $five->id, 'amount' => Money::ngultrum(15_000)],
        ['head_id' => $hostel->id, 'class_id' => null, 'amount' => Money::ngultrum(5_000)],
    ]);
    publishSchedule($draft, '2026-03-01');

    $hostel->forceFill(['archived_at' => now()])->save();
    $five->forceFill(['archived_at' => now()])->save();

    // As the template path does: a copy prices only what can still be priced, so the draft saves as it starts.
    $next = app(StartScheduleDraft::class)->handle($year);
    expect(scheduleLines($next))->toBe([['TUI', null, 'Nu. 14,000.00']]);
});

it('a published version cannot be changed', function (): void {
    [$a] = twoSchools();
    ['five' => $five, 'draft' => $draft, 'tuition' => $tuition] = scheduleSchool($a);
    publishSchedule($draft, '2026-03-01');
    $line = FeeScheduleLine::query()->where('fee_schedule_version_id', $draft->id)->sole();
    $term = FeeSchedulePlanTerm::query()->where('fee_schedule_version_id', $draft->id)->where('plan', FeePlan::Annual)->sole();
    expect(DB::connection()->getConfig('username'))->toBe('sms_app');

    // The Actions refuse first, with their own message.
    expect(refusedWith(fn () => app(SaveScheduleDraft::class)->handle($draft, [], ['annual' => '0.1'])))->toBe('form|fees.schedule.not_draft')
        ->and(refusedWith(fn () => publishSchedule($draft, '2026-04-01')))->toBe('form|fees.schedule.not_draft');

    // As sms_app, the database refuses the version, its lines and its terms: any column, back to draft, a delete.
    expectViolation(fn () => $draft->forceFill(['effective_from' => '2026-04-01'])->save(), 'fee_schedule_versions_freeze');
    expectViolation(fn () => $draft->forceFill(['status' => ScheduleStatus::Draft, 'published_at' => null, 'published_by_user_id' => null])->save(), 'fee_schedule_versions_freeze');
    expect(fn () => DB::transaction(fn () => $draft->delete()))->toThrow(QueryException::class, 'permission denied');

    expectViolation(fn () => $line->forceFill(['amount' => Money::ngultrum(1)])->save(), 'fee_schedule_lines_published');
    expectViolation(fn () => $line->delete(), 'fee_schedule_lines_published');
    expectViolation(fn () => FeeScheduleLine::query()->create(['fee_schedule_version_id' => $draft->id, 'fee_head_id' => $tuition->id, 'class_id' => $five->id, 'amount' => Money::ngultrum(1)]), 'fee_schedule_lines_published');

    expectViolation(fn () => $term->forceFill(['discount_rate' => '0.5'])->save(), 'fee_schedule_plan_terms_published');
    expectViolation(fn () => $term->forceFill(['pay_by_days' => 30])->save(), 'fee_schedule_plan_terms_published');
    expectViolation(fn () => $term->delete(), 'fee_schedule_plan_terms_published');
    expectViolation(fn () => FeeSchedulePlanTerm::query()->create(['fee_schedule_version_id' => $draft->id, 'plan' => FeePlan::Annual, 'discount_rate' => '0.5']), 'fee_schedule_plan_terms_published');

    // Nor can a line be moved out of a draft into the published version, or from it into a draft.
    $next = app(StartScheduleDraft::class)->handle($draft->academicYear);
    $draftLine = FeeScheduleLine::query()->where('fee_schedule_version_id', $next->id)->sole();
    expectViolation(fn () => $draftLine->forceFill(['fee_schedule_version_id' => $draft->id, 'class_id' => $five->id])->save(), 'fee_schedule_lines_published');
    expectViolation(fn () => $line->forceFill(['fee_schedule_version_id' => $next->id])->save(), 'fee_schedule_lines_published');

    // A draft's lines and terms stay the school's to change, and to remove.
    $draftLine->refresh()->forceFill(['amount' => Money::ngultrum(15_000)])->save();
    $draftLine->delete();
    expect(scheduleLines($draft))->toBe([['TUI', null, 'Nu. 14,000.00']])
        ->and(scheduleLines($next))->toBe([]);
});

it('publishing writes fees.schedule.published and refuses a month outside the year\'s fee months', function (): void {
    [$a] = twoSchools();
    ['year' => $year, 'draft' => $draft, 'accountant' => $accountant] = scheduleSchool($a);

    // The year starts on 1 March 2026: its fee months are March 2026 to February 2027 (R4), whatever its last day.
    expect(refusedWith(fn () => publishSchedule($draft, '2026-02-01')))->toBe('effective_from|fees.schedule.month_outside_year')
        ->and(refusedWith(fn () => publishSchedule($draft, '2027-03-01')))->toBe('effective_from|fees.schedule.month_outside_year')
        ->and(refusedWith(fn () => publishSchedule($draft, '2026-04-15')))->toBe('effective_from|fees.schedule.not_first_of_month')
        ->and($draft->refresh()->status)->toBe(ScheduleStatus::Draft);

    // fees.setup.manage.
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Principal));
    expect(fn () => publishSchedule($draft, '2026-03-01'))->toThrow(AuthorizationException::class);
    ActsInSchool::signedIn($a, $accountant);

    publishSchedule($draft, '2026-03-01');
    expect($draft->status)->toBe(ScheduleStatus::Published)
        ->and($draft->effective_from->toDateString())->toBe('2026-03-01')
        ->and($draft->published_by_user_id)->toBe($accountant->id)
        ->and($draft->published_at?->toIso8601String())->toBe('2026-11-15T10:00:00+00:00');

    $published = array_values(array_filter(auditTextIn($a, $draft->id), fn (string $row): bool => str_starts_with($row, 'fees.schedule.published ')));
    expect($published)->toHaveCount(1)
        ->and($published[0])->toContain('"status":"published"')->toContain('"published_by_user_id":"'.$accountant->id.'"')
        // Publishing is its own event, not also an update.
        ->and(array_filter(auditTextIn($a, $draft->id), fn (string $row): bool => str_starts_with($row, 'fees.schedule.updated ')))->toBe([]);

    // The year's last fee month, February 2027, is in it: a price can change for the January and February tail.
    $tail = app(StartScheduleDraft::class)->handle($year);
    publishSchedule($tail, '2027-02-01');
    expect($tail->status)->toBe(ScheduleStatus::Published)
        ->and($tail->effective_from->toDateString())->toBe('2027-02-01');
});

it('refuses a second published version with the same effective month', function (): void {
    [$a] = twoSchools();
    ['year' => $year, 'draft' => $draft, 'tuition' => $tuition, 'accountant' => $accountant] = scheduleSchool($a);
    app(SaveScheduleDraft::class)->handle($draft, [['head_id' => $tuition->id, 'class_id' => null, 'amount' => Money::ngultrum(14_000)]], ['annual' => '0.05']);
    publishSchedule($draft, '2026-03-01');

    // The next draft starts from the latest published version, not the template.
    $second = app(StartScheduleDraft::class)->handle($year);
    expect($second->id)->not->toBe($draft->id)
        ->and(scheduleLines($second))->toBe([['TUI', null, 'Nu. 14,000.00']])
        ->and(scheduleRates($second)['annual'])->toBe('0.050000');

    expect(refusedWith(fn () => publishSchedule($second, '2026-03-01')))->toBe('effective_from|fees.schedule.month_taken')
        ->and($second->refresh()->status)->toBe(ScheduleStatus::Draft);

    // The database holds it too: one published version per year and month, and one draft per year.
    expectViolation(fn () => FeeScheduleVersion::query()->create([
        'academic_year_id' => $year->id, 'effective_from' => '2026-03-01', 'status' => ScheduleStatus::Published,
        'published_at' => now(), 'published_by_user_id' => $accountant->id,
    ]), 'fee_schedule_versions_published_month_unique');
    expectViolation(fn () => FeeScheduleVersion::query()->create([
        'academic_year_id' => $year->id, 'effective_from' => '2026-03-01', 'status' => ScheduleStatus::Draft,
    ]), 'fee_schedule_versions_one_draft_unique');

    // Another month is fine; the September price then applies from September.
    app(SaveScheduleDraft::class)->handle($second, [['head_id' => $tuition->id, 'class_id' => null, 'amount' => Money::ngultrum(15_000)]], []);
    publishSchedule($second, '2026-09-01');
    $book = SchedulePrices::forYear($year->id);
    $five = SchoolClass::query()->where('name', 'V')->sole();
    expect($book->unitPrice($tuition->id, $five->id, CarbonImmutable::parse('2026-08-01'))?->amount->format())->toBe('Nu. 14,000.00')
        ->and($book->unitPrice($tuition->id, $five->id, CarbonImmutable::parse('2026-09-01'))?->amount->format())->toBe('Nu. 15,000.00')
        // And a new year's first draft starts from the last published prices, from its own first month.
        ->and(scheduleLines($next = app(StartScheduleDraft::class)->handle(AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']))))->toBe([['TUI', null, 'Nu. 15,000.00']])
        ->and($next->effective_from->toDateString())->toBe('2027-03-01');
});

it('keeps a plan term\'s pay-by days within 0 to 366 and on a discount, in the database too (pilot plan F2.1)', function (): void {
    [$a] = twoSchools();
    ['draft' => $draft] = scheduleSchool($a);
    $term = FeeSchedulePlanTerm::query()->where('fee_schedule_version_id', $draft->id)->where('plan', FeePlan::Annual)->sole();

    // A writer that skipped SaveScheduleDraft meets the CHECKs.
    expectViolation(fn () => $term->forceFill(['discount_rate' => '0.05', 'pay_by_days' => 367])->save(), 'fee_schedule_plan_terms_pay_by_days_range');
    expectViolation(fn () => $term->forceFill(['discount_rate' => '0.05', 'pay_by_days' => -1])->save(), 'fee_schedule_plan_terms_pay_by_days_range');
    expectViolation(fn () => $term->forceFill(['discount_rate' => '0', 'pay_by_days' => 30])->save(), 'fee_schedule_plan_terms_pay_by_needs_rate');

    // Through the Action, the change is audited with the term.
    app(SaveScheduleDraft::class)->handle($draft, [], ['annual' => '0.05'], ['annual' => 30]);
    expect(auditTextIn($a, $term->id)[1] ?? '')->toContain('"pay_by_days":30');
});
