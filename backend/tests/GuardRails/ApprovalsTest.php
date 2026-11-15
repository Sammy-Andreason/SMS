<?php

declare(strict_types=1);

use App\Platform\Approvals\Approvable;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Approvals\ApprovalRegistry;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use App\Platform\Settings\SettingType;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\Models\FixtureVoucher;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;
use Tests\Support\ModelWalker;

/**
 * The approvable models of the app, plus FixtureVoucher until C6 adds the real ones.
 *
 * @return list<class-string<Approvable>>
 */
function approvableDataset(): array
{
    return [...ApprovalRegistry::models(), ...ApprovalRegistry::models(ModelWalker::FIXTURES)];
}

/**
 * Signs $user in with exactly $roles in the current school (the guard reads only the request's access).
 *
 * @param  list<Role>  $roles
 */
function decideAs(User $user, array $roles): void
{
    Auth::guard('web')->setUser($user);
    app()->instance(AccessContext::class, new AccessContext($user->id, $roles, null, [], null, app(PermissionRegistry::class)));
}

/** A $class document made by its factory (not saved), submitted by $maker. */
function submittedBy(string $class, User $maker): Approvable
{
    $factory = (new ReflectionMethod($class, 'factory'))->invoke(null);
    $document = $factory instanceof Factory ? $factory->make() : throw new LogicException("{$class} has no factory");
    if (! $document instanceof Model || ! $document instanceof Approvable) {
        throw new LogicException("{$class}'s factory makes no approvable model");
    }
    $document->forceFill(['submitted_by_user_id' => $maker->id]);
    expect($document->makerUserId())->toBe($maker->id, "{$class}::makerUserId() must read submitted_by_user_id");

    return $document;
}

function guardRefusal(Approvable $document): ?string
{
    try {
        app(ApprovalGuard::class)->assertMayDecide($document);
    } catch (ApprovalRefused $refused) {
        return $refused->messageKey;
    }

    return null;
}

it('discovers FixtureVoucher among the approvable models', function (): void {
    expect(ApprovalRegistry::models(ModelWalker::FIXTURES))->toBe([FixtureVoucher::class]);
    expect(approvableDataset())->toContain(FixtureVoucher::class);
});

it('runs every approvable model through maker, permission and threshold', function (string $class): void {
    Fixtures::enableApprovals();
    ActsInSchool::as(School::factory()->create());
    $permissions = app(PermissionRegistry::class);

    $maker = User::factory()->create();
    $document = submittedBy($class, $maker);
    $rule = $document->approvalRule();
    expect($permissions->permissions())->toHaveKey($rule->permission);

    // The approvable() columns are on its table.
    $table = $document instanceof Model ? $document->getTable() : throw new LogicException("{$class} is no model");
    expect(Schema::hasColumns($table, ['submitted_by_user_id', 'submitted_at', 'decided_by_user_id', 'decided_at', 'decision', 'decision_reason']))
        ->toBeTrue("{$table} lacks the approvable() columns");

    $granting = array_values(array_filter(Role::cases(), fn (Role $role): bool => $permissions->allows($role, $rule->permission)));
    $others = array_values(array_filter(Role::cases(), fn (Role $role): bool => ! in_array($role, $granting, true)));
    $approver = $granting[0] ?? throw new LogicException("nobody holds {$rule->permission}");

    // Threshold: put the limit just below the document's amount, then at it (D-number limits are settings).
    $setLimit = function (Money $limit) use ($rule): void {
        SchoolSetting::query()->updateOrCreate(['key' => $rule->thresholdSetting], ['value' => $limit->chhetrum]);
        app(Settings::class)->forget();
    };
    if ($rule->thresholdSetting !== null) {
        expect(app(Settings::class)->definition($rule->thresholdSetting)->type)->toBe(SettingType::Money);
        $amount = $document->approvalAmount();
        expect($amount?->isPositive())->toBeTrue("{$class}'s factory must give an amount above zero");
        assert($amount instanceof Money);
        $setLimit($amount->minus(Money::chhetrum(1)));
    }

    expect(app(ApprovalGuard::class)->needsApproval($document))->toBeTrue();

    // Maker: refused even holding every role that grants the permission, and every other role.
    decideAs($maker, Role::cases());
    expect(guardRefusal($document))->toBe(ApprovalRefused::MAKER);

    // Permission: someone else holding every role but the granting ones is refused.
    decideAs(User::factory()->create(), $others);
    expect(guardRefusal($document))->toBe(ApprovalRefused::PERMISSION);

    // Someone else with a granting role may decide.
    decideAs(User::factory()->create(), [$approver]);
    expect(guardRefusal($document))->toBeNull();

    if ($rule->thresholdSetting !== null) {
        $amount = $document->approvalAmount();
        assert($amount instanceof Money);
        $setLimit($amount);
        expect(app(ApprovalGuard::class)->needsApproval($document))->toBeFalse()
            ->and(guardRefusal($document))->toBe(ApprovalRefused::NOT_NEEDED);
    }
})->with(fn (): array => approvableDataset());
