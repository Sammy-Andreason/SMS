<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Fees\Support\FeesStartState;
use App\Modules\Fees\Support\FeesTemplate;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Fees' start page, as the accountant confirms it (design 7.1, plan note N1). In one transaction: the fees start
 * month (`fees.start_month`, D53) and whether opening arrears get reminders (`fees.opening_arrears_reminders`), then,
 * the first time only, the template's heads and concession types (Templates/school_standard.php, D8 to D11), each
 * head through SaveFeeHead, so its accounts are checked and held as a screen's save would. Then, after it commits,
 * fees are switched on if they were never switched (SwitchModule::switchOnAtSetup, R2): fees already on need
 * nothing, and fees the school admin switched off stay off for them to switch back on.
 *
 * In the same transaction, the current academic year gets its first fee schedule draft from the template
 * (StartScheduleDraft: tuition Nu. 14,000 a month for every class, D1), unless it has a schedule already. Nothing is
 * charged until a version is published and a calendar made (R2).
 *
 * Run again, it is the day-one correction (ruling C1): the start month and the reminders choice are saved again,
 * nothing is seeded twice, until the first fee enrolment exists (`start_month`, `fees.start.frozen`).
 *
 * Needs fees.setup.manage. Refused while Books setup is not complete (`form`, `fees.start.books_not_set_up`), first,
 * whatever the month; for no start month (`start_month`, `fees.start.month_required`: the start page sends null for
 * none chosen); for a start month that is not a first of month (`start_month`, `fees.start.not_first_of_month`) or
 * is before the switch-over date (`fees.start.before_switch_over`: what was owed before it comes in as opening
 * balances); and when a template head's account is gone from the chart (`form`, `fees.start.template_account_missing`),
 * seeding nothing.
 * A head or type the school already made under a template code or name refuses it too (`fees.start.template_clash`).
 * Two runs at once are serialised by the school's settings lock (SaveSetting, taken first), so the second sees the
 * first's heads and seeds nothing.
 */
final readonly class SwitchFeesOn
{
    public function __construct(
        private CurrentSchool $current,
        private BooksSetup $books,
        private ChartAccounts $accounts,
        private FeesStartState $start,
        private SaveFeeHead $saveHead,
        private SaveConcessionType $saveType,
        private SaveSetting $saveSetting,
        private SwitchModule $switchModule,
        private StartScheduleDraft $startDraft,
    ) {}

    public function handle(?CarbonImmutable $startMonth, bool $remindOpeningArrears = false): void
    {
        $this->current->require();
        AccessContext::require(FeesPermission::SETUP);

        $switchOver = $this->books->switchOverDate() ?? throw new FieldError('form', 'fees.start.books_not_set_up');
        $startMonth ??= throw new FieldError('start_month', 'fees.start.month_required');
        self::checkStartMonth($startMonth, $switchOver);

        Transactions::run(function () use ($startMonth, $remindOpeningArrears): void {
            // The settings first: SaveSetting takes the school's settings lock, held to the commit, so a second run
            // at the same moment waits here and then finds the template already copied.
            $this->saveSetting->many([
                FeesStartState::START_MONTH => $startMonth->toDateString(),
                FeesStartState::OPENING_ARREARS_REMINDERS => $remindOpeningArrears,
            ]);

            // Then the fees-start lock, which EnsureFeeEnrolment takes before it reads the start month: a first fee
            // enrolment committed before this point is seen here, and one after it reads the month saved here.
            FeeEnrolmentLocks::feesStart($this->current->require()->id);
            if ($this->start->isFrozen()) {
                throw new FieldError('start_month', 'fees.start.frozen');
            }

            if (! $this->start->isSeeded()) {
                $this->seed();
            }

            // The current year's first schedule draft, with the template's prices (Nu. 14,000 a month, D1), unless
            // the year has a schedule already. A school with no current year starts it from the schedule screen.
            $year = AcademicYear::current();
            if ($year !== null && ! FeeScheduleVersion::query()->where('academic_year_id', $year->id)->exists()) {
                $this->startDraft->handle($year);
            }
        });

        // Fees are set up whatever happens here: off stays off (the start page then says so).
        try {
            $this->switchModule->switchOnAtSetup('fees');
        } catch (AuthorizationException|FieldError) {
            // Nothing to undo.
        }
    }

    /** A first of month, not before the switch-over date (D53). */
    private static function checkStartMonth(CarbonImmutable $startMonth, CarbonImmutable $switchOver): void
    {
        if ($startMonth->day !== 1) {
            throw new FieldError('start_month', 'fees.start.not_first_of_month');
        }

        if ($startMonth->toDateString() < $switchOver->toDateString()) {
            throw new FieldError('start_month', 'fees.start.before_switch_over');
        }
    }

    private function seed(): void
    {
        $template = FeesTemplate::rows();
        $concessions = $this->templateAccount($template['concession_account']);

        try {
            foreach ($template['heads'] as [$code, $name, $basis, $appliesTo, $incomeKey, $systemKey]) {
                $this->saveHead->handle([
                    'code' => $code, 'name' => $name, 'basis' => $basis, 'applies_to' => $appliesTo,
                    'income_account_id' => $this->templateAccount($incomeKey), 'concession_account_id' => $concessions,
                ], systemKey: $systemKey);
            }

            foreach ($template['concession_types'] as $name) {
                $this->saveType->handle(['name' => $name]);
            }
        } catch (FieldError $e) {
            // A template account archived or no longer income (the school's chart has moved away from the template),
            // or a head or type the school already made under a template code or name (fees switched on by the
            // school admin before this page ran).
            throw match ($e->field) {
                'income_account_id', 'concession_account_id' => self::accountMissing(),
                'code', 'name' => new FieldError('form', 'fees.start.template_clash'),
                default => $e,
            };
        }
    }

    /** The live account with the template's system key, or the refusal. */
    private function templateAccount(string $systemKey): string
    {
        return $this->accounts->idForSystemKey($systemKey) ?? throw self::accountMissing();
    }

    private static function accountMissing(): FieldError
    {
        return new FieldError('form', 'fees.start.template_account_missing');
    }
}
