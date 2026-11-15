<?php

declare(strict_types=1);

namespace Tests\Support\Money;

use App\Modules\Ledger\Actions\ApplyChartTemplate;
use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\AssertionFailedError;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Fixtures\Modules\FixturePosting\Actions\ReverseFixtureDocument;
use Tests\Fixtures\Modules\FixturePosting\FixtureDocument;
use Tests\Fixtures\Modules\FixturePosting\FixtureSubledger;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Throwable;

/**
 * The money property harness (design 10.2): a small school with its 2027 books, and $steps random operations
 * (Operations::all()) applied through the real Actions, each from one generator seeded with $seed, a minute apart on
 * the clock. After every step LedgerChecker checks the books (ledger:verify of the step's month, of the whole school
 * every ten steps and at the end, and the run's own model) and a replay
 * must have changed nothing. A refusal (a FieldError: a closed month, a second close) is a valid outcome; a broken
 * invariant or any other error fails the run with the seed, the step and the trail of steps, so the run can be
 * repeated exactly. Runs inside the test's transaction, on the real database (insert-only and period triggers, and
 * the deferred balance check, which LedgerChecker runs as a commit would).
 */
final class MoneyProperty
{
    /** How many of the last steps a failure message shows. */
    private const int TRAIL = 25;

    /** Every so many steps (and after the last), the whole school is checked, not only the step's month. */
    private const int WHOLE_EVERY = 10;

    public readonly Randomizer $rng;

    /** @var list<string> */
    public array $students = [];

    public string $cashAccountId = '';

    /** @var list<FiscalPeriod> January to July 2027, the months the operations post into, close and reopen */
    public array $months = [];

    /** @var array<string, array{document: FixtureDocument, journal: JournalRef, reversed: bool}> by document id */
    public array $documents = [];

    public ?Step $last = null;

    /** @var array<string, int> the journals the books should hold, as "source type, source id, event" => 1 (property 5) */
    public array $expectedJournals = [];

    public FixtureSubledger $subledger;

    private School $school;

    private User $accountant;

    private User $principal;

    private function __construct(public readonly int $seed)
    {
        $this->rng = new Randomizer(new Mt19937($seed));
    }

    /**
     * Runs $steps random steps from $seed; throws an AssertionFailedError naming the seed on a broken invariant or an
     * unexpected refusal. Returns what the steps did: how many were taken (an operation with nothing to do takes
     * none), done and refused, and how many of each operation were done.
     *
     * @return array{taken: int, done: int, refused: int, doneBy: array<string, int>}
     */
    public static function run(int $seed, int $steps): array
    {
        $run = new self($seed);
        $run->setUp();

        try {
            return $run->steps($steps);
        } finally {
            Carbon::setTestNow();
        }
    }

    private function setUp(): void
    {
        $this->school = School::factory()->create();
        $this->accountant = ActsInSchool::userWithRole($this->school, Role::Accountant);
        $this->principal = ActsInSchool::userWithRole($this->school, Role::Principal);
        ActsInSchool::as($this->school);
        app(ApplyChartTemplate::class)->handle();
        app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2027-01-01'));
        LedgerChart::switchOverOn('2027-01-01');

        $this->months = array_values(FiscalPeriod::query()->where('starts_on', '<=', '2027-07-01')->orderBy('starts_on')->get()->all());
        $this->cashAccountId = app(MoneyAccounts::class)->list(MoneyKind::Cash)[0]->id ?? throw new LogicException('The chart has no cash account.');
        $this->subledger = FixtureSubledger::install();
        foreach (range(1, 4) as $ignored) {
            $this->students[] = $student = (string) Str::uuid7();
            $this->subledger->owed[$student] = 0;
        }

        // Mid-July in Thimphu: today is in the last month the operations use.
        Carbon::setTestNow(CarbonImmutable::parse('2027-07-15 09:00', 'Asia/Thimphu'));
    }

    /** @return array{taken: int, done: int, refused: int, doneBy: array<string, int>} */
    private function steps(int $steps): array
    {
        $summary = ['taken' => 0, 'done' => 0, 'refused' => 0, 'doneBy' => []];
        $operations = Operations::all();
        $weights = array_sum(array_map(fn (Operation $operation): int => $operation->weight, $operations));
        $trail = [];

        for ($number = 1; $number <= $steps; $number++) {
            Carbon::setTestNow(now()->addMinute());
            $step = $this->nextStep($operations, $weights);
            if ($step === null) {
                continue;
            }

            $before = $step->isReplay ? self::fingerprint() : null;
            $summary['taken']++;
            try {
                ($step->apply)();
                $outcome = 'done';
                $summary['done']++;
                $summary['doneBy'][$step->operation] = ($summary['doneBy'][$step->operation] ?? 0) + 1;
            } catch (FieldError $refused) {
                $outcome = "refused ({$refused->field}|{$refused->messageKey})";
                $summary['refused']++;
                if (! in_array("{$refused->field}|{$refused->messageKey}", $step->refusals, true)) {
                    $this->fail($number, $trail, $step, ["An unexpected refusal: {$refused->field}|{$refused->messageKey}."]);
                }
            } catch (Throwable $e) {
                $this->fail($number, $trail, $step, [$e::class.': '.$e->getMessage()]);
            }

            $problems = LedgerChecker::problems($this, $number % self::WHOLE_EVERY === 0 ? null : $step->month);
            if ($before !== null && self::fingerprint() !== $before) {
                $problems[] = 'Replaying the previous operation changed the books.';
            }
            if ($problems !== []) {
                $this->fail($number, $trail, $step, $problems);
            }

            $trail[] = "#{$number} {$step->description}: {$outcome}";
            if (! $step->isReplay) {
                $this->last = $step;
            }
        }

        $problems = LedgerChecker::problems($this);
        if ($problems !== []) {
            throw new AssertionFailedError(implode("\n", ["The money property failed with seed {$this->seed} after the last step:", ...$problems, ...array_slice($trail, -self::TRAIL)]));
        }

        return $summary;
    }

    /** @param  list<Operation>  $operations */
    private function nextStep(array $operations, int $weights): ?Step
    {
        $roll = $this->rng->getInt(1, $weights);
        foreach ($operations as $operation) {
            $roll -= $operation->weight;
            if ($roll <= 0) {
                return ($operation->next)($this);
            }
        }

        throw new LogicException('No operation was picked.');
    }

    /**
     * @param  list<string>  $trail
     * @param  list<string>  $problems
     */
    private function fail(int $number, array $trail, Step $step, array $problems): never
    {
        throw new AssertionFailedError(implode("\n", [
            "The money property failed with seed {$this->seed} at step {$number}, {$step->description}:",
            ...array_map(fn (string $problem): string => "  - {$problem}", $problems),
            'The steps before it:',
            ...array_slice($trail, -self::TRAIL),
        ]));
    }

    /** What the books hold: every journal and line, and every month's status and events. */
    public static function fingerprint(): string
    {
        return md5((string) json_encode([
            DB::select('select id, journal_no from journals order by id'),
            DB::select('select id from journal_lines order by id'),
            DB::select('select id, status from fiscal_periods order by id'),
            DB::select('select id from ledger_period_events order by id'),
            DB::select('select counter_key, scope, next_value from document_counters order by counter_key, scope'),
        ]));
    }

    /**
     * One of $values, by the run's generator.
     *
     * @template T
     *
     * @param  list<T>  $values
     * @return T
     */
    public function pick(array $values): mixed
    {
        return $values[$this->rng->getInt(0, count($values) - 1)];
    }

    /** The run's month that $date lies in. */
    public function monthOf(CarbonImmutable $date): FiscalPeriod
    {
        foreach ($this->months as $month) {
            if ($month->starts_on->lte($date) && $month->ends_on->gte($date)) {
                return $month;
            }
        }

        throw new LogicException("{$date->toDateString()} is in none of the run's months.");
    }

    /** A date in one of the run's months. */
    public function date(): CarbonImmutable
    {
        return $this->pick($this->months)->starts_on->addDays($this->rng->getInt(0, 27));
    }

    /** Records a document posted (again, when replayed: then nothing changes). */
    public function posted(FixtureDocument $document, JournalRef $journal): void
    {
        if (isset($this->documents[$document->id])) {
            return;
        }

        $this->documents[$document->id] = ['document' => $document, 'journal' => $journal, 'reversed' => false];
        $this->expectedJournals[FixtureDocument::SOURCE_TYPE." {$document->id} recorded"] = 1;
        $this->subledger->owed[$document->studentId] += $document->owedChange();
    }

    /** Records a document voided (again, when replayed or already voided: then nothing changes). */
    public function reversed(string $documentId): void
    {
        $entry = $this->documents[$documentId];
        if ($entry['reversed']) {
            return;
        }

        $this->documents[$documentId]['reversed'] = true;
        $this->expectedJournals[FixtureDocument::SOURCE_TYPE." {$documentId} ".ReverseFixtureDocument::EVENT] = 1;
        $this->subledger->owed[$entry['document']->studentId] -= $entry['document']->owedChange();
    }

    public function signInAccountant(): void
    {
        ActsInSchool::signedIn($this->school, $this->accountant);
    }

    public function signInPrincipal(): void
    {
        ActsInSchool::signedIn($this->school, $this->principal);
    }
}
