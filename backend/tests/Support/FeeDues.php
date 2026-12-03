<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Fees\Actions\CreateFeeCalendar;
use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\StartScheduleDraft;
use App\Modules\Fees\Actions\SwitchFeesOn;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\Support\GenerateResult;
use App\Modules\Ledger\Actions\CompleteBooksSetup;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;

/**
 * The dues generation tests' fixtures (GenerateDuesTest, GenerateDuesJobTest, the screens). Needs a test clock in
 * November 2026 for the setup.
 */
final class FeeDues
{
    /**
     * The first of two schools with Books setup complete (financial years from 1 January 2026, switched over on
     * $switchOver), its 2026 year (1 March to 15 December) with class V and section V-A, fees switched on from
     * $startMonth by its accountant (signed in), the year's default fee calendar, and the first schedule published
     * from March 2026 (unless $publish is false: a draft only): tuition at Nu. 14,000 a month, and the heads of
     * $prices (head code => ngultrum) too.
     *
     * @param  array<string, int>  $prices
     * @return array{school: School, year: AcademicYear, accountant: User, section: Section}
     */
    public static function school(string $switchOver = '2026-03-01', string $startMonth = '2026-03-01', array $prices = [], ?int $lastIssueMonth = null, bool $publish = true): array
    {
        [$school] = twoSchools();
        $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
        ActsInSchool::signedIn($school, $accountant);
        app(CompleteBooksSetup::class)->handle(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse($switchOver), ['Bank of Bhutan']);
        $year = yearAndClassV()['year'];
        app(SwitchFeesOn::class)->handle(CarbonImmutable::parse($startMonth));
        app(CreateFeeCalendar::class)->handle($year, $lastIssueMonth);

        $draft = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->with(['lines', 'terms'])->sole();
        $lines = array_map(fn (array $line): array => ['head_id' => $line['head_id'], 'class_id' => $line['class_id'], 'amount' => $line['amount']], $draft->priceLines());
        foreach ($prices as $code => $ngultrum) {
            $lines[] = ['head_id' => self::head($code)->id, 'class_id' => null, 'amount' => Money::ngultrum($ngultrum)];
        }
        if ($publish) {
            app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'), $lines, $draft->rates());
        }

        $section = sectionIn($year, SchoolClass::query()->where('name', 'V')->sole(), 'A');

        return ['school' => $school, 'year' => $year, 'accountant' => $accountant, 'section' => $section];
    }

    /**
     * A new version of $year's schedule published from $from (StartScheduleDraft copies the prices in force), with
     * $headCode's line repriced at $amount: its every-class line, or its line for $classId.
     */
    public static function republish(AcademicYear $year, string $from, string $headCode, Money $amount, ?string $classId = null): void
    {
        $draft = app(StartScheduleDraft::class)->handle($year)->load(['lines', 'terms']);
        $head = self::head($headCode)->id;
        $lines = array_map(fn (array $line): array => ['head_id' => $line['head_id'], 'class_id' => $line['class_id'],
            'amount' => $line['head_id'] === $head && $line['class_id'] === $classId ? $amount : $line['amount']], $draft->priceLines());
        app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse($from), $lines, $draft->rates());
    }

    public static function head(string $code): FeeHead
    {
        return FeeHead::query()->where('code', $code)->sole();
    }

    public static function generate(Enrolment $enrolment, string $asOf): GenerateResult
    {
        return app(GenerateDues::class)->handle($enrolment->id, CarbonImmutable::parse($asOf));
    }

    /** Publishes the year's draft from March 2026 with the prices it holds (as the schedule screen does). */
    public static function publish(AcademicYear $year): void
    {
        $draft = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->where('status', 'draft')->with(['lines', 'terms'])->sole();
        $lines = array_map(fn (array $line): array => ['head_id' => $line['head_id'], 'class_id' => $line['class_id'], 'amount' => $line['amount']], $draft->priceLines());
        app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'), $lines, $draft->rates());
    }

    /**
     * The enrolment's charges as [head code, covers, months, amount, issued_on, due_on], in the order made.
     *
     * @return list<array{string, string, int|null, string, string, string}>
     */
    public static function rows(Enrolment $enrolment): array
    {
        return array_values(FeeCharge::query()->where('enrolment_id', $enrolment->id)->with('head')->orderBy('id')->get()
            ->map(fn (FeeCharge $charge): array => [
                $charge->head->code,
                ($charge->covers_from?->toDateString() ?? '').'..'.($charge->covers_to?->toDateString() ?? ''),
                $charge->months,
                $charge->amount->format(),
                $charge->issued_on->toDateString(),
                $charge->due_on->toDateString(),
            ])->all());
    }

    /** The total of the enrolment's charges. */
    public static function total(Enrolment $enrolment): Money
    {
        return Money::sum(FeeCharge::query()->where('enrolment_id', $enrolment->id)->get()->map(fn (FeeCharge $charge): Money => $charge->amount)->all());
    }
}
