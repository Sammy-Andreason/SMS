<?php

declare(strict_types=1);

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Payables\BillApprovalTier;
use App\Modules\Payables\Models\Bill;
use App\Platform\Approvals\Approvable;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\RoleRules;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\SettingDefinitions;
use App\Platform\Settings\Settings;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;
use Tests\Support\ModelWalker;
use Tests\Support\SourceFile;

/*
 * The money controls (plan P7, ruling of Task 4): a pair of permissions one person should not hold together, a maker
 * and the approver who checks them. The Roles screen warns when a role holds both. These rails derive the approver
 * side from the code, so a new approval or a new same-day void cannot ship without its declared pair.
 */

/** @return list<array{0: string, 1: string}> every declared pair, [maker, approver] */
function mcPairs(): array
{
    return array_map(fn (array $pair): array => [$pair['maker'], $pair['approver']], app(RoleRules::class)->moneyPairs());
}

it('declares a money control pair for every approval rule in the app', function (): void {
    // Discovered in the test, not as a dataset: reading app/ loads route files, which need the booted app.
    $approvers = [];
    foreach (ModelWalker::tenantModels(ModelWalker::APP) as $class) {
        if (! is_subclass_of($class, Approvable::class)) {
            continue;
        }
        if ($class === FeeAdjustmentRequest::class) {
            // Its rule is its kind's: each kind a request may ask for.
            foreach (AdjustmentKind::requestable() as $kind) {
                $approvers[$class.':'.$kind->value] = (new FeeAdjustmentRequest(['kind' => $kind]))->approvalRule()->permission;
            }

            continue;
        }
        if ($class === Bill::class) {
            // Its rule is its tier's (pilot plan B1.1): each tier a bill may wait in.
            foreach (BillApprovalTier::cases() as $tier) {
                $approvers[$class.':'.$tier->value] = (new Bill)->forceFill(['approval_tier' => $tier])->approvalRule()->permission;
            }

            continue;
        }
        if ($class === LeaveRequest::class) {
            // Leave days are not money (plan N9): no money pair. Its maker is every staff member (leave.request.create
            // is held by every staff role, T37), so a pair with it would warn on every role that decides leave.
            $leave = (new LeaveRequest)->approvalRule();
            expect([$leave->permission, (new LeaveRequest)->approvalAmount()])->toBe(['leave.request.decide', null]);

            continue;
        }
        $approvers[$class] = (new $class)->approvalRule()->permission;
    }

    // Exact on purpose: a new approval rule must bump this count and add its pair below.
    expect($approvers)->toHaveCount(9)
        ->and(array_values(array_unique($approvers)))->toEqualCanonicalizing([
            'ledger.control.override', 'ledger.budget.approve', 'fees.concession.approve', 'fees.cancellation.approve',
            'fees.writeoff.approve', 'fees.refund.approve', 'fees.deposit.approve', 'payables.bill.approve', 'payables.bill.approve_high',
        ]);

    $declared = array_column(mcPairs(), 1);
    foreach ($approvers as $document => $approver) {
        expect(in_array($approver, $declared, true))->toBeTrue("{$document} is approved by {$approver}, which no money control pair names");
    }

    // The makers, from the Action that submits, proposes, requests or cancels each.
    expect(mcPairs())->toContain(
        ['ledger.journal.post', 'ledger.control.override'],
        ['ledger.budget.manage', 'ledger.budget.approve'],
        ['fees.concession.manage', 'fees.concession.approve'],
        ['fees.charge.adjust', 'fees.cancellation.approve'],
        ['fees.writeoff.request', 'fees.writeoff.approve'],
        ['fees.refund.request', 'fees.refund.approve'],
        // A security deposit's release, asked by the accountant and approved by the principal (pilot plan B2.4b).
        ['fees.deposit.record', 'fees.deposit.approve'],
        ['payables.bill.manage', 'payables.bill.approve'],
        ['payables.bill.manage', 'payables.bill.approve_high'],
        // The principal's tier against the only one who may lift the limit above it (pilot plan B1.2, R49).
        ['payables.bill.approve', 'payables.bill.approve_high'],
    );
});

it('declares the five same-day void pairs and the three money settings pairs', function (): void {
    expect(mcPairs())->toContain(
        ['fees.payment.record', 'fees.payment.void'],
        // Pilot plan B2.2b: a security deposit, voided by the accountant on its day, the principal after.
        ['fees.deposit.record', 'fees.deposit.approve'],
        ['banking.transfer.create', 'banking.transfer.void'],
        ['payables.bill.pay', 'payables.bill.approve'],
        ['payables.pettycash.spend', 'payables.bill.approve'],
        ['ledger.journal.post', 'settings.money.manage'],
        ['payables.bill.manage', 'settings.money.manage'],
        // The petty cash voucher limit is a money setting, and a voucher has no approval: whoever moves the limit
        // must not also spend from the box (review I1).
        ['payables.pettycash.spend', 'settings.money.manage'],
        // Exact on purpose: a new pair in any manifest must bump this count and be named above.
    )->and(mcPairs())->toHaveCount(17);
});

it('declares a pair between each money limit setting and the maker it limits, for every permission that moves it', function (): void {
    // Named by hand: the settings that decide whether a maker's work is checked at all. A new one must be listed here,
    // and its pair declared, or a person could move the limit and then act under it unchecked.
    $limits = [
        'payables.bill.approval_limit' => 'payables.bill.manage',
        'payables.bill.principal_limit' => 'payables.bill.manage',
        'payables.petty_cash.voucher_limit' => 'payables.pettycash.spend',
        'payables.petty_cash.float' => 'payables.pettycash.spend',
        'ledger.manual_journal.needs_approval' => 'ledger.journal.post',
    ];

    foreach ($limits as $setting => $maker) {
        $movers = app(SettingDefinitions::class)->get($setting)->permissions;
        expect($movers)->not->toBe([], "{$setting} can be moved without a permission");
        foreach ($movers as $mover) {
            expect(in_array([$maker, $mover], mcPairs(), true))->toBeTrue("{$setting} is moved by {$mover}, but [{$maker}, {$mover}] is no money control pair");
        }
    }
});

it('lets only the second permission of its pair lift a limit that limits an approver, never the approver it limits', function (): void {
    // Named by hand: the limits above which an approver of one tier stops deciding (pilot plan B1.2, R49). Each is
    // [the approver it limits, the only permission that may raise or clear it]. A new one must be listed here.
    $lifted = ['payables.bill.principal_limit' => ['payables.bill.approve', 'payables.bill.approve_high']];

    foreach ($lifted as $setting => [$limited, $lifter]) {
        expect(in_array([$limited, $lifter], mcPairs(), true))->toBeTrue("[{$limited}, {$lifter}] is no money control pair");

        // The built-in principal holds the approver it limits and may save money settings, but not the lifter: a
        // raise and a clear by him are refused, with a live holder of the lifter in the school.
        [$school] = Bills::books();
        ActsInSchool::none();
        ActsInSchool::userWithCustomRole($school, [$lifter, 'payables.report.view']);
        inSchool($school, fn () => SchoolSetting::query()->updateOrCreate(['key' => $setting], ['value' => 50_000_00]));
        $principal = ActsInSchool::userWithRole($school, Role::Principal);
        $access = ActsInSchool::signedIn($school, $principal);
        expect($access->can($limited))->toBeTrue()
            ->and($access->can($lifter))->toBeFalse()
            ->and(app(SettingDefinitions::class)->get($setting)->permits($access->can(...)))->toBeTrue();

        foreach ([1_00_000_00, null] as $raised) {
            expect(fn () => app(SaveSetting::class)->handle($setting, $raised))
                ->toThrow(fn (FieldError $e) => expect($e->field)->toBe($setting));
        }
        expect(app(Settings::class)->fresh($setting)->get($setting))->toBe(50_000_00);
        ActsInSchool::none();
    }
});

it('declares a pair for the two permissions of every same-day void in the app', function (): void {
    // The canary: the scan reads the constants of a call, and only of $this->sameDay->permission(...).
    $canary = SourceFile::snippet('app/Modules/Fees/Actions/X.php', 'namespace App\Modules\Fees\Actions; use App\Modules\Fees\FeesPermission as P; class X { function f($d) { $this->sameDay->permission($d, P::PAYMENT_RECORD, "x"); $this->other->permission($d, P::A, P::B); } }');
    expect($canary->propertyCallConstants('sameDay', 'permission'))
        ->toBe([['line' => 1, 'constants' => [null, 'App\Modules\Fees\FeesPermission::PAYMENT_RECORD', null]]]);

    $pairs = [];
    foreach (SourceFile::in(['app/Modules']) as $file) {
        foreach ($file->propertyCallConstants('sameDay', 'permission') as $call) {
            $where = "{$file->path}:{$call['line']}";
            [, $record, $other] = $call['constants'] + [null, null, null];
            expect($record)->not->toBeNull("{$where}: the record permission is not a class constant")
                ->and($other)->not->toBeNull("{$where}: the other permission is not a class constant");
            assert(is_string($record) && is_string($other));
            $value = fn (string $constant): string => is_string($resolved = constant($constant)) ? $resolved : throw new LogicException("{$where}: {$constant} is no string");
            $pair = [$value($record), $value($other)];
            expect(in_array($pair, mcPairs(), true))->toBeTrue("{$where}: [{$pair[0]}, {$pair[1]}] is no declared money control pair");
            $pairs[] = $pair;
        }
    }

    // Today: VoidPayment, VoidDeposit, VoidDepositRelease (a paid one; VoidDeposit's pair), VoidTransfer,
    // VoidBankAdjustment, VoidBillPayment and VoidPettyCashVoucher. Exact on purpose: a new same-day void must bump
    // these counts.
    expect($pairs)->toHaveCount(7)
        ->and(array_values(array_unique(array_map(fn (array $pair): string => implode('|', $pair), $pairs))))->toHaveCount(5);
});

it('declares only pairs whose two permissions are registered and different', function (): void {
    $registered = app(PermissionRegistry::class)->permissions();
    $seen = [];

    foreach (mcPairs() as [$maker, $approver]) {
        expect($registered)->toHaveKey($maker)->toHaveKey($approver)
            ->and($maker)->not->toBe($approver);
        $seen[] = $maker.'|'.$approver;
    }

    expect($seen)->not->toBe([])
        ->and(array_unique($seen))->toHaveCount(count($seen));
});
