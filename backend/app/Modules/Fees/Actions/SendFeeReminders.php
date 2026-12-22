<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Calculation\ReminderSchedule;
use App\Modules\Fees\Models\FeeReminder;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Fees\Queries\NeedsAttention;
use App\Modules\Fees\Queries\PlanDiscountOffers;
use App\Modules\Fees\Queries\ReminderClaims;
use App\Modules\Fees\Queries\StudentsInArrears;
use App\Modules\Fees\ReminderOutcome;
use App\Modules\Fees\Support\ReminderDue;
use App\Modules\Fees\Support\ReminderRecipient;
use App\Modules\Fees\Support\ReminderSettings;
use App\Modules\Fees\Support\ReminderText;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Platform\Audit\AuditWriter;
use App\Platform\Database\ScrubbedFailure;
use App\Platform\Database\Transactions;
use App\Platform\Identity\SubjectKind;
use App\Platform\Money\Money;
use App\Platform\Notifications\AppNotice;
use App\Platform\Notifications\Notifier;
use App\Platform\Notifications\Recipient;
use App\Platform\Notifications\SmsCapReached;
use App\Platform\Settings\PlatformSettings;
use App\Platform\Settings\Settings;
use Carbon\CarbonImmutable;
use Closure;
use Throwable;

/**
 * The day's overdue reminders (design 9.2, D30, D31; C13), run by SendFeeRemindersJob. Every student in arrears
 * (StudentsInArrears, read now: those waiting to be settled left out) owed a step today (ReminderSchedule: the last
 * step reached, not taken since its day for the same oldest due day, and not within ReminderSettings::MIN_GAP_DAYS of
 * the last SMS sent) is sent one SMS, through the Notifier, to the guardian ReminderRecipient names, with the
 * school's text (ReminderText: the first name and the amount, nothing more). One student at a time, in student id
 * order, each in its own transaction: the student's claim (ReminderClaims) first, then the student's arrears and
 * reminders read again (paid meanwhile, or written by another run: nothing), the student FOR KEY SHARE (the row's
 * foreign key), the send and the `fee_reminders` row. So two runs at once, or a second the same day, send nothing
 * twice.
 *
 * At the school's SMS cap (D31) the Notifier writes a `skipped_cap` delivery and throws SmsCapReached: it is caught
 * inside the student's transaction, the `skipped_cap` reminder written there naming that delivery, and the
 * transaction commits, so neither is lost (SmsCapReached; carry 7); then the run stops for the day, and Needs
 * attention lists it (NeedsAttention::capStopped()). A send that fails with any other error is recorded `failed` (no
 * delivery), and its step is owed again the next run. Any other error with one student (review M2) rolls that
 * student's transaction back, is reported and counted `failed`, and the run goes on: one bad row never stops the
 * school's reminders.
 *
 * By the app (`fees.reminders.channel` = `app`, the default; Stage 2 part 3, P24 to P26), the same students, steps,
 * claims and rows, but each is told through Notifier::notify() as `fees.overdue_reminder_app`: an inbox row for
 * every current guardian, each once, with no phone needed (P25, owner decision D3: ReminderRecipient::everyone(); the
 * row names the first), a push to each phone they are signed in on (the
 * type, the school and the student only), and an email when they have one (the fixed subject, naming no child).
 * The text is the fixed `fees.notice.overdue.*` lines (notice()): the school's template is the SMS's only (P26).
 * Recorded `notified`, or `skipped_no_parent` for a student with no current guardian; any error `failed`, reported
 * as the SMS's are. No SMS gateway is needed and the SMS cap does not apply.
 *
 * Writes one `fees.reminder.run` audit event with the counts (design 6.4: counts, not one per SMS), which is also the
 * day's "done" mark (SendFeeRemindersJob::isDue). Switched off (`fees.reminders.enabled`), it does nothing. By SMS
 * with no SMS gateway set up (Notifier::smsReady(), phase C review I5) it reminds nobody, writes no reminder, and its
 * audit says `no_gateway`; the Reminders screen says so too. A job's
 * Action: there is no person to check a permission of (the settings are SaveReminderSettings').
 */
final readonly class SendFeeReminders
{
    /** The notification type of a reminder by the app (module.php: inbox, push and email). */
    public const string APP_TYPE = 'fees.overdue_reminder_app';

    /** What the app opens from a reminder: the child's fees (its id is the student's). */
    public const string NOTICE_TARGET = 'fees.child';

    public function __construct(
        private Notifier $notifier,
        private ReminderSettings $reminders,
        private Settings $settings,
        private AuditWriter $audit,
    ) {}

    /**
     * $progress, when given, is told the counts after each student (the job keeps them for a timeout's audit).
     *
     * @param  (Closure(array<string, mixed>): void)|null  $progress
     * @return array{enabled: bool, as_of: string, no_gateway: bool, in_arrears: int, due: int, sent: int, skipped_no_phone: int, skipped_cap: int, failed: int, notified: int, skipped_no_parent: int, already: int, stopped_at_cap: bool}
     */
    public function handle(CarbonImmutable $today, ?Closure $progress = null): array
    {
        $counts = ['enabled' => $this->reminders->enabled(), 'as_of' => $today->toDateString(), 'no_gateway' => false, 'in_arrears' => 0, 'due' => 0, 'sent' => 0, 'skipped_no_phone' => 0, 'skipped_cap' => 0, 'failed' => 0, 'notified' => 0, 'skipped_no_parent' => 0, 'already' => 0, 'stopped_at_cap' => false];
        if (! $counts['enabled']) {
            return $counts;
        }
        // By SMS with no SMS gateway set up (phase C review I5): nobody is reminded and no step is used up; the run's
        // audit says so, and the steps are owed the first run after a gateway is set up. The app needs none.
        $byApp = $this->reminders->byApp();
        if (! $byApp && ! $this->notifier->smsReady()) {
            $counts['no_gateway'] = true;
            $this->audit->record(ReminderOutcome::RUN_AUDIT, after: $counts);

            return $counts;
        }

        // Who waits to be settled, read once for the run (C13 review N2): each student's re-read under its claim uses
        // it too (see remind()).
        $waiting = NeedsAttention::awaitingSettlement();
        $arrears = StudentsInArrears::withReminders($today, null, $waiting);
        $due = $this->due($today, $arrears);
        $counts['in_arrears'] = count($arrears);
        $counts['due'] = count($due);

        foreach ($due as $one) {
            try {
                $outcome = $this->remind($one->studentId, $today, $waiting, $byApp);
            } catch (Throwable $e) {
                // Never the error itself: a query's bindings may hold the guardian's phone (review M10).
                report(ScrubbedFailure::of("Fee reminder for student [{$one->studentId}]", $e));
                $outcome = ReminderOutcome::Failed;
            }
            $counts[$outcome === null ? 'already' : $outcome->value]++;
            if ($progress !== null) {
                $progress($counts);
            }
            if ($outcome === ReminderOutcome::SkippedCap) {
                $counts['stopped_at_cap'] = true;

                break;
            }
        }

        $this->audit->record(ReminderOutcome::RUN_AUDIT, after: $counts);

        return $counts;
    }

    /**
     * Who is owed a reminder on $today, and which step: the preview's list and the run's (the Reminders screen shows
     * it). Those with a reminder written today already are not.
     *
     * @param  array<string, array{amount: Money, since: CarbonImmutable, lastTaken: CarbonImmutable|null, lastSent: CarbonImmutable|null, doneToday: bool}>|null  $arrears  StudentsInArrears::withReminders($today), when read already
     * @return list<ReminderDue>
     */
    public function due(CarbonImmutable $today, ?array $arrears = null): array
    {
        $today = CarbonImmutable::parse($today->toDateString());
        $arrears ??= StudentsInArrears::withReminders($today);
        // Nobody in arrears: nobody is due, and the reminder days are not read (stored days that fall back stop a run
        // only when someone is in arrears).
        if ($arrears === []) {
            return [];
        }

        $days = $this->reminders->days();
        $repeat = $this->reminders->repeatDays();
        $due = [];
        foreach ($arrears as $studentId => $owed) {
            if ($owed['doneToday']) {
                continue;
            }
            $step = ReminderSchedule::stepDue($owed['since'], $today, $days, $repeat, $owed['lastTaken'], $owed['lastSent'], ReminderSettings::MIN_GAP_DAYS);
            if ($step !== null) {
                // The cast is for the type alone: a student id key is a UUID, never read as an int.
                $due[] = new ReminderDue((string) $studentId, $step, $owed['amount'], $owed['since']); // @pest-mutate-ignore: RemoveStringCast
            }
        }

        return $due;
    }

    /** The text $one's reminder is sent with today. */
    public function text(ReminderDue $one, string $firstName, CarbonImmutable $today): string
    {
        return ReminderText::render($this->reminders->template(), $one->amount, $firstName, $one->since, $today, $this->settings->string(PlatformSettings::SHORT_NAME));
    }

    /**
     * What $one's reminder by the app says (P26): the fixed `fees.notice.overdue.*` lines with the first name, the
     * amount (Money::format) and the overdue day (ReminderText::day), opening the child's fees; and, while a plan
     * discount of the child's can still be earned, its offer (`fees.notice.overdue.offer`, PlanDiscountOffers; ruling
     * C-10). The SMS keeps the school's template, which may hold only its four placeholders (R190). The title and body
     * are the inbox's and the email's text; the email's subject names no child and no amount, and a push carries
     * neither (the Notifier).
     */
    public function notice(ReminderDue $one, string $firstName, CarbonImmutable $today): AppNotice
    {
        $values = ['first_name' => $firstName, 'amount' => $one->amount->format(), 'date' => ReminderText::day($one->since, $today)];
        // The overdue amount holds a pay-by charge at full price while its discount can still be earned (ruling C-10).
        $offer = PlanDiscountOffers::byStudent([$one->studentId], $today)[$one->studentId] ?? null;
        $body = (string) __('fees.notice.overdue.body', $values); // @pest-mutate-ignore: RemoveStringCast

        // The (string) casts are for the type alone: each key is a line of lang/en.json, so __() gives a string.
        return new AppNotice(
            (string) __('fees.notice.overdue.title', $values), // @pest-mutate-ignore: RemoveStringCast
            $offer === null ? $body : $body.' '.__('fees.notice.overdue.offer', ['offer' => $offer]),
            self::NOTICE_TARGET,
            $one->studentId,
            $one->studentId,
            (string) __('fees.notice.overdue.subject'), // @pest-mutate-ignore: RemoveStringCast
        );
    }

    /**
     * One student's reminder in its own transaction: what it came to, or null when it was not owed after all. The
     * arrears are read again under the claim (a payment, a request or another run since the list was read), but who
     * waits to be settled is the run's $waiting (C13 review N2): it changes only when a student leaves or comes back,
     * and the rule it serves (no reminder while a settlement is due to cancel part of the charges) is a courtesy the
     * run's own reading of it keeps; the money owed is still read afresh.
     *
     * @param  list<string>  $waiting
     */
    private function remind(string $studentId, CarbonImmutable $today, array $waiting, bool $byApp): ?ReminderOutcome
    {
        return Transactions::run(function () use ($studentId, $today, $waiting, $byApp): ?ReminderOutcome {
            ReminderClaims::claim($studentId, $today);
            // Read again under the claim: paid, a request made, or written by another run, since the list was read.
            $one = $this->due($today, StudentsInArrears::withReminders($today, [$studentId], $waiting))[0] ?? null;
            if ($one === null) {
                return null;
            }
            // The lock order of a student's fee work (design 5.5): the student FOR KEY SHARE first. The reminder's own
            // insert takes the same lock through its foreign key, so leaving it out changes only when the lock is
            // taken, which no single test can see; it keeps the order every fee writer shares.
            FeeEnrolmentLocks::students([$studentId]); // @pest-mutate-ignore: RemoveMethodCall,RemoveArrayItem
            $student = Student::query()->findOrFail($studentId);
            $guardian = $byApp ? null : ReminderRecipient::forStudents([$studentId])[$studentId] ?? null;
            $delivery = null;
            $guardianId = null;
            if ($byApp) {
                // Every current guardian (owner decision D3); the row names the first, the SMS's pick.
                $guardians = ReminderRecipient::everyone([$studentId])[$studentId] ?? null;
                $guardianId = $guardians === null ? null : $guardians[0]->id;
                $outcome = $guardians === null ? ReminderOutcome::SkippedNoParent : $this->notifyByApp($guardians, $one, $student->first_name, $today);
            } elseif ($guardian === null || $guardian->phone === null) {
                $outcome = ReminderOutcome::SkippedNoPhone;
            } else {
                $guardianId = $guardian->id;
                try {
                    $delivery = $this->notifier->send('fees.overdue_reminder', new Recipient('guardian', $guardian->id, $guardian->phone), $this->text($one, $student->first_name, $today))->id;
                    $outcome = ReminderOutcome::Sent;
                } catch (SmsCapReached $e) {
                    // Inside the transaction, which then commits: the skipped delivery is kept, named by its reminder.
                    $delivery = $e->delivery->id;
                    $outcome = ReminderOutcome::SkippedCap;
                } catch (Throwable $e) {
                    // The Notifier's own transaction (a savepoint) rolled back: nothing was queued or metered.
                    report(ScrubbedFailure::of("Fee reminder SMS for student [{$studentId}]", $e));
                    $outcome = ReminderOutcome::Failed;
                }
            }

            FeeReminder::query()->create([
                'student_id' => $studentId,
                'guardian_id' => $guardianId,
                'reminder_date' => $today->toDateString(),
                'step' => $one->step,
                'overdue_amount' => $one->amount,
                'oldest_due_on' => $one->since->toDateString(),
                'outcome' => $outcome,
                'delivery_id' => $delivery,
            ]);

            return $outcome;
        });
    }

    /**
     * Tells each of $guardians of $one by the app (owner decision D3): `notified` when at least one was told, `failed`
     * when the Notifier raised for every one (its own transaction, a savepoint, rolled back: no inbox row, push or
     * email is left for that guardian), each failure reported by its class and the student only. A guardian whose
     * notice failed is not told again for this step when another was (ruling O3).
     *
     * @param  non-empty-list<Guardian>  $guardians
     */
    private function notifyByApp(array $guardians, ReminderDue $one, string $firstName, CarbonImmutable $today): ReminderOutcome
    {
        $outcome = ReminderOutcome::Failed;
        // The notice is the same for every guardian, so its offer is read once (made inside the try, as before).
        $notice = null;
        foreach ($guardians as $guardian) {
            try {
                $notice ??= $this->notice($one, $firstName, $today);
                $this->notifier->notify(self::APP_TYPE, new Recipient(SubjectKind::Guardian->value, $guardian->id, null, $guardian->email), $notice);
                $outcome = ReminderOutcome::Notified;
            } catch (Throwable $e) {
                report(ScrubbedFailure::of("Fee reminder notice for student [{$one->studentId}]", $e));
            }
        }

        return $outcome;
    }
}
