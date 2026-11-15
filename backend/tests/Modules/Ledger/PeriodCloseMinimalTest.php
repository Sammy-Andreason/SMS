<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\Ledger\Actions\ReopenPeriod;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\LedgerPeriodEvent;
use App\Modules\Ledger\PeriodAction;
use App\Modules\Ledger\PeriodStatus;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Tests\Support\ActsInSchool;

/**
 * A school with its 2027 books, an accountant and a principal; returns them with January 2027.
 *
 * @return array{School, User, User, FiscalPeriod}
 */
function schoolWithAYear(): array
{
    $school = School::factory()->create();
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    $january = inSchool($school, function (): FiscalPeriod {
        app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2027-01-01'));

        return FiscalPeriod::query()->where('starts_on', '2027-01-01')->firstOrFail();
    });

    return [$school, $accountant, $principal, $january];
}

it('closes and reopens a period with an event row and an audit event each', function (): void {
    [$school, $accountant, $principal, $january] = schoolWithAYear();

    ActsInSchool::signedIn($school, $accountant);
    $january = app(ClosePeriod::class)->handle($january);

    // The period comes back as closed and stored.
    expect($january->status)->toBe(PeriodStatus::Closed)
        ->and($january->fresh()?->status)->toBe(PeriodStatus::Closed)
        ->and($january->closed_by_user_id)->toBe($accountant->id)
        ->and($january->closed_at)->not->toBeNull();

    $closed = LedgerPeriodEvent::query()->sole();
    expect([$closed->fiscal_period_id, $closed->action, $closed->reason, $closed->by_user_id])->toBe([$january->id, PeriodAction::Closed, null, $accountant->id])
        ->and($closed->at->toIso8601String())->toBe($january->closed_at?->toIso8601String());

    $audit = AuditEvent::query()->where('action', 'ledger.period.closed')->sole();
    expect([$audit->subject_id, $audit->actor_user_id, $audit->before])->toBe([$january->id, $accountant->id, ['status' => 'open', 'closed_at' => null, 'closed_by_user_id' => null]])
        ->and($audit->after)->toMatchArray(['status' => 'closed', 'closed_by_user_id' => $accountant->id]);

    // Closing it again is refused, and writes nothing more.
    expect(refusedWith(fn () => app(ClosePeriod::class)->handle($january)))->toBe('period|ledger.period.already_closed')
        ->and(LedgerPeriodEvent::query()->count())->toBe(1);

    ActsInSchool::signedIn($school, $principal);
    $january = app(ReopenPeriod::class)->handle($january, '  A receipt was missed  ');

    expect([$january->status, $january->closed_at, $january->closed_by_user_id])->toBe([PeriodStatus::Open, null, null])
        ->and($january->fresh()?->status)->toBe(PeriodStatus::Open);

    $reopened = LedgerPeriodEvent::query()->where('action', PeriodAction::Reopened)->sole();
    expect([$reopened->reason, $reopened->by_user_id])->toBe(['A receipt was missed', $principal->id]);

    $audit = AuditEvent::query()->where('action', 'ledger.period.reopened')->sole();
    expect([$audit->subject_id, $audit->actor_user_id, $audit->reason])->toBe([$january->id, $principal->id, 'A receipt was missed'])
        // No other event for the period's changes: each change is named for what it was.
        ->and(AuditEvent::query()->where('action', 'ledger.period.updated')->count())->toBe(0);

    // Reopening an open period is refused.
    expect(refusedWith(fn () => app(ReopenPeriod::class)->handle($january, 'Again')))->toBe('period|ledger.period.not_closed')
        ->and(LedgerPeriodEvent::query()->count())->toBe(2);

    ActsInSchool::none();
});

it('reopen needs a reason and the principal\'s permission', function (): void {
    [$school, $accountant, $principal, $january] = schoolWithAYear();

    ActsInSchool::signedIn($school, $accountant);
    app(ClosePeriod::class)->handle($january);

    // The accountant closes but may not reopen; the principal reopens but may not close (D33).
    expect(fn () => app(ReopenPeriod::class)->handle($january, 'Missed a receipt'))->toThrow(AuthorizationException::class);

    ActsInSchool::signedIn($school, $principal);
    foreach (['', '   '] as $blank) {
        expect(refusedWith(fn () => app(ReopenPeriod::class)->handle($january, $blank)))->toBe('reason|ledger.period.reason_required');
    }
    $february = FiscalPeriod::query()->where('starts_on', '2027-02-01')->firstOrFail();
    expect(fn () => app(ClosePeriod::class)->handle($february))->toThrow(AuthorizationException::class);

    // With no one signed in (a job, the console) neither runs.
    ActsInSchool::none();
    inSchool($school, function () use ($january, $february): void {
        app()->forgetInstance(AccessContext::class);
        expect(fn () => app(ReopenPeriod::class)->handle($january, 'Missed a receipt'))->toThrow(AuthorizationException::class)
            ->and(fn () => app(ClosePeriod::class)->handle($february))->toThrow(AuthorizationException::class);
    });

    ActsInSchool::signedIn($school, $principal);
    app(ReopenPeriod::class)->handle($january, 'Missed a receipt');

    expect($january->fresh()?->status)->toBe(PeriodStatus::Open)
        ->and(LedgerPeriodEvent::query()->pluck('action')->all())->toEqualCanonicalizing([PeriodAction::Closed, PeriodAction::Reopened]);

    ActsInSchool::none();
});
