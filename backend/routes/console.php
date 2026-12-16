<?php

use App\Modules\Banking\Jobs\MatchBankLinesJob;
use App\Modules\Fees\Jobs\ExpireOpeningImports;
use App\Modules\Fees\Jobs\GenerateDuesJob;
use App\Modules\Fees\Jobs\SendFeeRemindersJob;
use App\Modules\Leave\Jobs\OpenLeaveYears;
use App\Modules\Ledger\Jobs\EnsureNextFiscalYear;
use App\Modules\Ledger\Jobs\VerifyLedgerJob;
use App\Modules\People\Console\ExpireStudentImportsCommand;
use App\Modules\People\Jobs\RemindStaffEndDates;
use App\Platform\Http\Idempotency\PruneIdempotencyKeys;
use App\Platform\Identity\Jobs\PruneLoginCodes;
use App\Platform\Notifications\Console\RebuildSmsUsageCommand;
use App\Platform\Notifications\Jobs\PruneInbox;
use App\Platform\Tenancy\ForEachSchool;
use Illuminate\Support\Facades\Schedule;

// The schedule. No entry does work inline: each is a job (PlatformJob or SchoolJob), a SchoolCommand that only
// dispatches one SchoolJob per active school (a SchoolJob carries one school), or a ForEachSchool fan-out that only
// queues one SchoolJob per active school (with its module on), so the work runs on a worker with the right school
// context or none.
Schedule::job(new PruneLoginCodes)->daily();
// One PruneIdempotencyKeys per active school: the API's idempotency keys past their day are deleted.
Schedule::call(fn (): int => ForEachSchool::dispatch(PruneIdempotencyKeys::class))->daily()->name(PruneIdempotencyKeys::SCHEDULE);
// One PruneInbox per active school: the app inbox's rows older than 90 days are deleted.
Schedule::call(fn (): int => ForEachSchool::dispatch(PruneInbox::class))->daily()->name(PruneInbox::SCHEDULE);
// people:expire-imports: one ExpireStudentImports job per active school.
Schedule::command(ExpireStudentImportsCommand::class, ['--all-schools'])->daily();
// One RemindStaffEndDates per active school (People is core, always on): the principals reminded of each contract and
// probation end within 30 days, once per staff member, kind and date (P5). Every hour, queued where it is 07:00 or later
// in the school's own time zone (rulings T86, T93), so the principals read it in their morning and a missed hour, or an
// end date set to today after the morning's run, is caught later the same day. Unlike the fee jobs it keeps no "run
// today" mark: each later run finds its reminders already written and tells nobody.
Schedule::call(fn (): int => ForEachSchool::dispatch(RemindStaffEndDates::class, when: RemindStaffEndDates::isDue(...)))->hourly()->name(RemindStaffEndDates::SCHEDULE);
// One OpenLeaveYears per active school (Leave is always on): at 00:30 UTC (06:30 in Bhutan, so the school's own date has
// already turned), the current leave year opened for joiners, types added since and each new year, in schools that
// have pressed Grant now once (plan L2, T21, ruling T121). Each run after the day's first opens nothing.
Schedule::call(fn (): int => ForEachSchool::dispatch(OpenLeaveYears::class))->dailyAt('00:30')->name(OpenLeaveYears::SCHEDULE);
// One ExpireOpeningImports per active school (fees on or not: an import may wait while fees are off): opening balances
// imports not committed within 7 days, their rows and upload purged (C15 review I2).
Schedule::call(fn (): int => ForEachSchool::dispatch(ExpireOpeningImports::class))->daily()->name(ExpireOpeningImports::SCHEDULE);
// sms:rebuild-usage: one RebuildSmsUsageJob per active school, checking the SMS meter against the deliveries.
Schedule::command(RebuildSmsUsageCommand::class, ['--all-schools'])->dailyAt('01:00');
// One EnsureNextFiscalYear per active school with the ledger on: the next financial year sixty days ahead.
Schedule::call(fn (): int => ForEachSchool::dispatch(EnsureNextFiscalYear::class, 'ledger'))->daily()->name(EnsureNextFiscalYear::SCHEDULE);
// One VerifyLedgerJob per active school with the ledger on: ledger:verify nightly (20:00 UTC is 02:00 in Bhutan), its
// failure written to the school's audit log.
Schedule::call(fn (): int => ForEachSchool::dispatch(VerifyLedgerJob::class, 'ledger'))->dailyAt('20:00')->name(VerifyLedgerJob::SCHEDULE);
// Every hour, one GenerateDuesJob per active school with fees on where it is due: from 02:00 in the school's own time
// zone, until a run has succeeded for its today (fees design 9.1), so a school in any zone is generated in its own
// night, and a run an error ended is run again the next hour.
Schedule::call(fn (): int => ForEachSchool::dispatch(GenerateDuesJob::class, 'fees', when: GenerateDuesJob::isDue(...)))->hourly()->name(GenerateDuesJob::SCHEDULE);
// Every hour, one SendFeeRemindersJob per active school with fees on where it is due: reminders on, from the school's
// own `fees.reminders.send_at` (10:00 by default) in its time zone, until the day's run is done (fees design 9.2).
Schedule::call(fn (): int => ForEachSchool::dispatch(SendFeeRemindersJob::class, 'fees', when: SendFeeRemindersJob::isDue(...)))->hourly()->name(SendFeeRemindersJob::SCHEDULE);
// One MatchBankLinesJob per active school with Banking on: the matcher over every bank nightly (21:00 UTC is 03:00 in
// Bhutan, after ledger:verify), for lines whose document was recorded after their statement was imported (D45).
Schedule::call(fn (): int => ForEachSchool::dispatch(MatchBankLinesJob::class, 'banking'))->dailyAt('21:00')->name(MatchBankLinesJob::SCHEDULE);
