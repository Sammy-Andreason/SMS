<?php

declare(strict_types=1);

use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Payables\Models\Bill;
use App\Platform\Approvals\Approvable;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\RoleRules;
use App\Platform\Database\BlueprintMacros;
use App\Platform\Database\SchemaInspector;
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
use Tests\Support\Approvals;
use Tests\Support\Fixtures;
use Tests\Support\ModelWalker;

/**
 * The approvable tenant models under $roots.
 *
 * @param  array<string, string>  $roots
 * @return list<class-string<Model>>
 */
function approvableModels(array $roots = ModelWalker::APP): array
{
    return array_values(array_filter(ModelWalker::tenantModels($roots), fn (string $class): bool => is_subclass_of($class, Approvable::class)));
}

/**
 * The approvable models of the app, plus FixtureVoucher until C6 adds the real ones.
 *
 * @return list<class-string<Model>>
 */
function approvableDataset(): array
{
    return [...approvableModels(), ...approvableModels(ModelWalker::FIXTURES)];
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

/**
 * Signs $user in as a staff member holding exactly $granted (a custom role on the Roles screen): how a permission no
 * built-in role grants is held (N4).
 *
 * @param  list<string>  $granted
 */
function decideWith(User $user, array $granted): void
{
    Auth::guard('web')->setUser($user);
    app()->instance(AccessContext::class, new AccessContext($user->id, [], null, [], null, app(PermissionRegistry::class), granted: $granted, staff: true));
}

/**
 * The factories of $class's documents to run through the rules: its factory's approvalVariants() when it has them (a
 * model whose rule depends on its columns, as a fee adjustment request's on its kind: one of each), else its factory.
 *
 * @return list<Factory<Model>>
 */
function approvalFactories(string $class): array
{
    $factory = (new ReflectionMethod($class, 'factory'))->invoke(null);
    if (! $factory instanceof Factory) {
        throw new LogicException("{$class} has no factory");
    }
    $variants = method_exists($factory, 'approvalVariants') ? $factory->approvalVariants() : [$factory];

    return is_array($variants) && $variants !== [] ? array_values(array_filter($variants, fn (mixed $variant): bool => $variant instanceof Factory)) : throw new LogicException("{$class}'s approvalVariants() gives none");
}

/**
 * A $class document made by $factory (not saved), submitted by $maker.
 *
 * @param  Factory<Model>  $factory
 */
function submittedBy(string $class, User $maker, Factory $factory): Approvable
{
    $document = $factory->make();
    if (! $document instanceof Model || ! $document instanceof Approvable) {
        throw new LogicException("{$class}'s factory makes no approvable model");
    }
    $document->forceFill(['submitted_by_user_id' => $maker->id]);
    expect($document->makerUserId())->toBe($maker->id, "{$class}::makerUserId() must read submitted_by_user_id");

    return $document;
}

it('freezes the money of every approvable document once it is decided', function (): void {
    $problems = [];
    foreach (SchemaInspector::approvableTables() as $table) {
        if (! str_starts_with($table, 'fixture_')) {
            $problems[$table] = SchemaInspector::approvableMoneyProblems($table);
        }
    }
    expect(array_filter($problems))->toBe([]);

    // The canary: decided, yet its amount is not among the columns the decision covers. The fixtures that cover it pass.
    expect(SchemaInspector::approvableTables())->toContain('fixture_vouchers', 'fixture_decided_refunds', 'fixture_loose_decisions')
        ->and(SchemaInspector::approvableMoneyProblems('fixture_loose_decisions'))->toBe(["money column amount is not in fixture_loose_decisions_decided's decides list"])
        ->and(SchemaInspector::approvableMoneyProblems('fixture_vouchers'))->toBe([])
        ->and(SchemaInspector::approvableMoneyProblems('fixture_decided_refunds'))->toBe([])
        ->and(SchemaInspector::approvableMoneyProblems('fixture_insert_only'))->toBe(['fixture_insert_only_decided records no decides list']);
});

it('discovers FixtureVoucher among the approvable models', function (): void {
    expect(approvableModels(ModelWalker::FIXTURES))->toBe([FixtureVoucher::class]);
    expect(approvableDataset())->toContain(FixtureVoucher::class);
});

it('runs every approvable model through maker, permission and threshold', function (): void {
    Fixtures::enableApprovals();
    ActsInSchool::as(School::factory()->create());

    // Discovered in the test, not as a dataset: reading app/ loads route files, which need the booted app.
    $dataset = approvableDataset();
    expect($dataset)->toContain(FixtureVoucher::class);

    $rules = [];
    foreach ($dataset as $class) {
        foreach (approvalFactories($class) as $factory) {
            $rules[$class][] = assertApprovalRules($class, $factory);
        }
    }

    // A fee adjustment request's rule is its kind's: both kinds are run. A bill's is its tier's (pilot plan B1.1).
    expect($rules[FeeAdjustmentRequest::class] ?? [])->toBe(['fees.cancellation.approve', 'fees.writeoff.approve'])
        ->and($rules[Bill::class] ?? [])->toBe(['payables.bill.approve', 'payables.bill.approve_high']);
});

/**
 * Runs $class (made by $factory) through maker, permission and threshold, in the current school; gives the permission
 * its rule named.
 *
 * @param  Factory<Model>  $factory
 */
function assertApprovalRules(string $class, Factory $factory): string
{
    $permissions = app(PermissionRegistry::class);

    $maker = User::factory()->create();
    $document = submittedBy($class, $maker, $factory);
    $rule = $document->approvalRule();
    expect($permissions->permissions())->toHaveKey($rule->permission);

    // The approvable() columns are on its table, and a real model never takes its maker or decider from input
    // (FixtureVoucher, a test fixture, fills its maker directly).
    $table = $document instanceof Model ? $document->getTable() : throw new LogicException("{$class} is no model");
    expect(Schema::hasColumns($table, BlueprintMacros::APPROVAL_COLUMNS))
        ->toBeTrue("{$table} lacks the approvable() columns");

    // A decided row keeps what was decided: the {table}_decided trigger is there, and a decision about an amount
    // names the columns it covers.
    $decides = SchemaInspector::triggerLists($table, $table.BlueprintMacros::DECIDED_SUFFIX)['decides'] ?? null;
    expect($decides)->not->toBeNull("{$table} has no {$table}_decided trigger (approvable(decides: [...]))");
    // plpgsql resolves the trigger's columns only when it runs: a misspelt one would break every update of the table.
    expect(Schema::hasColumns($table, $decides ?? []))->toBeTrue("{$table}_decided names a column {$table} does not have");
    if ($document->approvalAmount() !== null) {
        expect($decides)->not->toBeEmpty("{$class} has an approval amount, so approvable(decides: [...]) must list the columns the decision covers");
    }
    if (! str_starts_with($class, 'Tests\\')) {
        foreach (['submitted_by_user_id', 'decided_by_user_id'] as $column) {
            expect($document->isFillable($column))->toBeFalse("{$class} lets {$column} be mass-assigned");
        }
    }

    $granting = array_values(array_filter(Role::cases(), fn (Role $role): bool => $permissions->allows($role, $rule->permission)));
    $others = array_values(array_filter(Role::cases(), fn (Role $role): bool => ! in_array($role, $granting, true)));
    // A permission no built-in role grants (a bill's high tier, N4) is held only through a role of the school's own: it
    // must then be offered as a tick on the Roles screen, or nobody could ever hold it.
    $customOnly = $granting === [];
    if ($customOnly && ! in_array($rule->permission, app(RoleRules::class)->offeredKeys(SchoolRole::factory()->make()), true)) {
        throw new LogicException("nobody holds {$rule->permission}");
    }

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

    expect(app(ApprovalGuard::class)->needsApproval($document, []))->toBeTrue();

    // Maker: refused even holding every role that grants the permission, and every other role (and, for a permission
    // no built-in role grants, the permission itself too).
    if ($customOnly) {
        decideWith($maker, array_keys($permissions->permissions()));
    } else {
        decideAs($maker, Role::cases());
    }
    expect(Approvals::refusal($document))->toBe(ApprovalRefused::MAKER);

    // Permission: someone else holding every role but the granting ones (every role, when none grants it) is refused.
    decideAs(User::factory()->create(), $others);
    expect(Approvals::refusal($document))->toBe(ApprovalRefused::PERMISSION);

    // Someone else with a granting role (or, when none grants it, a staff role holding exactly the permission) may decide.
    if ($customOnly) {
        decideWith(User::factory()->create(), [$rule->permission]);
    } else {
        decideAs(User::factory()->create(), [$granting[0]]);
    }
    expect(Approvals::refusal($document))->toBeNull();

    if ($rule->thresholdSetting !== null) {
        $amount = $document->approvalAmount();
        assert($amount instanceof Money);
        $setLimit($amount);
        // At the limit it would need no approval when submitted now; one already waiting stays decidable.
        expect(app(ApprovalGuard::class)->needsApproval($document, []))->toBeFalse()
            ->and(Approvals::refusal($document))->toBeNull();
    }

    return $rule->permission;
}
