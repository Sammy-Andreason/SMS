<?php

declare(strict_types=1);

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Platform\Approvals\Approvable;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\RoleRules;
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
        $approvers[$class] = (new $class)->approvalRule()->permission;
    }

    expect($approvers)->toHaveCount(7)
        ->and(array_values(array_unique($approvers)))->toEqualCanonicalizing([
            'ledger.control.override', 'ledger.budget.approve', 'fees.concession.approve', 'fees.cancellation.approve',
            'fees.writeoff.approve', 'fees.refund.approve', 'payables.bill.approve',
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
        ['payables.bill.manage', 'payables.bill.approve'],
    );
});

it('declares the four same-day void pairs and the three money settings pairs', function (): void {
    expect(mcPairs())->toContain(
        ['fees.payment.record', 'fees.payment.void'],
        ['banking.transfer.create', 'banking.transfer.void'],
        ['payables.bill.pay', 'payables.bill.approve'],
        ['payables.pettycash.spend', 'payables.bill.approve'],
        ['ledger.journal.post', 'settings.money.manage'],
        ['payables.bill.manage', 'settings.money.manage'],
        // The petty cash voucher limit is a money setting, and a voucher has no approval: whoever moves the limit
        // must not also spend from the box (review I1).
        ['payables.pettycash.spend', 'settings.money.manage'],
    )->and(mcPairs())->toHaveCount(14);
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

    // Today: VoidPayment, VoidTransfer, VoidBankAdjustment, VoidBillPayment and VoidPettyCashVoucher.
    expect($pairs)->toHaveCount(5)
        ->and(array_values(array_unique(array_map(fn (array $pair): string => implode('|', $pair), $pairs))))->toHaveCount(4);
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
