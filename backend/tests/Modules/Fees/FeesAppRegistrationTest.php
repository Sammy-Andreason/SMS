<?php

declare(strict_types=1);

use App\Modules\Fees\FeesPermission;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\RoleRules;
use App\Platform\Http\ProblemCodes;
use App\Platform\Modules\ModuleList;
use App\Platform\Notifications\Channel;
use App\Platform\Notifications\NotificationType;
use App\Platform\Settings\SettingDefinitions;
use App\Platform\Settings\Settings;
use App\Platform\Settings\SettingType;
use App\Platform\Tenancy\Models\School;

/** Stage 2 part 3's permissions with the roles each is granted to by default (plan task F1, P5). */
const PART_3_GRANTS = [
    'fees.child.view' => ['parent'],
    'fees.claim.create' => ['parent'],
    'fees.claim.verify' => ['accountant'],
    'overview.today.view' => ['principal'],
    'overview.roll_call.remind' => ['principal'],
];

/** @return array<array-key, mixed> lang/en.json */
function partThreeStrings(): array
{
    $json = json_decode((string) file_get_contents(lang_path('en.json')), true);

    return is_array($json) ? $json : [];
}

it('declares part 3\'s permissions with their default grants', function (): void {
    expect([FeesPermission::CHILD_VIEW, FeesPermission::CLAIM_CREATE, FeesPermission::CLAIM_VERIFY])
        ->toBe(['fees.child.view', 'fees.claim.create', 'fees.claim.verify']);

    $registry = app(PermissionRegistry::class);
    foreach (PART_3_GRANTS as $permission => $roles) {
        expect($registry->permissions())->toHaveKey($permission);
        foreach (Role::cases() as $role) {
            expect($registry->allows($role, $permission))
                ->toBe(in_array($role->value, $roles, true), "{$permission} for {$role->value}");
        }
    }

    // No new money control pair (P19, P39): the parent is no staff maker. Six: the pilot plan's deposit pair (B2.4b) is
    // the sixth, none of part 3's.
    $pairs = app(ModuleList::class)->manifest('fees')->roleRules['moneyControls'] ?? [];
    expect($pairs)->toHaveCount(6)
        ->and(array_filter($pairs, fn (array $pair): bool => array_intersect($pair, [FeesPermission::CHILD_VIEW, FeesPermission::CLAIM_CREATE, FeesPermission::CLAIM_VERIFY]) !== []))->toBe([]);
});

it('registers the four new notification types with their channels and keeps fees.overdue_reminder on sms', function (): void {
    $expected = [
        'fees.claim_confirmed' => [Channel::Inbox, Channel::Push, Channel::Email],
        'fees.claim_rejected' => [Channel::Inbox, Channel::Push, Channel::Email],
        'fees.overdue_reminder_app' => [Channel::Inbox, Channel::Push, Channel::Email],
        'overview.roll_call_reminder' => [Channel::Inbox, Channel::Push],
        'fees.overdue_reminder' => [Channel::Sms],
    ];

    foreach ($expected as $type => $channels) {
        expect(NotificationType::named($type)->channels)->toBe($channels, $type);
    }
});

it('declares the claim account settings and the reminder channel with app as the default', function (): void {
    $definitions = app(SettingDefinitions::class);
    $uuid = '0193a6f0-7c2e-7a51-9d0e-3f4b5c6d7e8f';

    foreach (['fees.claims.mbob_account', 'fees.claims.mpay_account'] as $key) {
        $account = $definitions->get($key);
        expect($account->type)->toBe(SettingType::String)
            ->and($account->nullable)->toBeTrue()
            ->and($account->permissions)->toBe([FeesPermission::SETUP])
            ->and($account->accepts(null))->toBeTrue()
            ->and($account->accepts($uuid))->toBeTrue()
            ->and($account->accepts('not-an-account'))->toBeFalse();
    }

    $channel = $definitions->get('fees.reminders.channel');
    expect($channel->type)->toBe(SettingType::String)
        ->and($channel->nullable)->toBeFalse()
        ->and($channel->permissions)->toBe([FeesPermission::REMINDER_MANAGE, PermissionRegistry::SETTINGS_MONEY])
        ->and($channel->accepts('app'))->toBeTrue()
        ->and($channel->accepts('sms'))->toBeTrue()
        ->and($channel->accepts('email'))->toBeFalse();

    inSchool(School::factory()->create(), function (): void {
        expect(app(Settings::class)->get('fees.claims.mbob_account'))->toBeNull()
            ->and(app(Settings::class)->get('fees.claims.mpay_account'))->toBeNull()
            ->and(app(Settings::class)->string('fees.reminders.channel'))->toBe('app');
    });
});

it('labels every new permission, problem code, setting and notice in lang/en.json, and the overview Roles-screen group', function (): void {
    $strings = partThreeStrings();
    $labelled = fn (string $key): bool => is_string($strings[$key] ?? null) && $strings[$key] !== '' && $strings[$key] !== $key;

    foreach (array_keys(PART_3_GRANTS) as $permission) {
        expect($labelled(app(PermissionRegistry::class)->permissions()[$permission]))->toBeTrue("no label for {$permission}");
    }

    $codes = [
        ProblemCodes::FEES_DUPLICATE_JOURNAL_NUMBER => 'fees.duplicate_journal_number',
        ProblemCodes::FEES_RECEIPT_SHARED => 'fees.receipt_shared',
        ProblemCodes::FEES_RECEIPT_VOIDED => 'fees.receipt_voided',
        ProblemCodes::FEES_RECEIPT_NOT_READY => 'fees.receipt_not_ready',
        ProblemCodes::OVERVIEW_NOT_A_SCHOOL_DAY => 'overview.not_a_school_day',
        ProblemCodes::OVERVIEW_NOTHING_TO_REMIND => 'overview.nothing_to_remind',
    ];
    foreach ($codes as $constant => $code) {
        expect($constant)->toBe($code)
            ->and(ProblemCodes::ALL)->toContain($code)
            ->and($labelled($code))->toBeTrue("no detail for {$code}");
    }

    foreach (['fees.claims.mbob_account', 'fees.claims.mpay_account', 'fees.reminders.channel'] as $setting) {
        expect($labelled("settings.fees.label.{$setting}"))->toBeTrue("no label for {$setting}");
    }

    // The notices' text (the prototype's core/store.dart), with Laravel's :placeholders (P45).
    expect($strings['settings.roles.group.overview'] ?? null)->toBe("Principal's overview")
        ->and($strings['fees.notice.claim_confirmed.title'] ?? null)->toBe('Payment confirmed')
        ->and($strings['fees.notice.claim_confirmed.body'] ?? null)->toBe(':amount for :name is confirmed. Receipt :receipt.')
        ->and($strings['fees.notice.claim_confirmed.subject'] ?? null)->toBe('Payment confirmed')
        ->and($strings['fees.notice.claim_rejected.title'] ?? null)->toBe('Payment proof not matched')
        ->and($strings['fees.notice.claim_rejected.body'] ?? null)->toBe('Accounts could not match :amount (journal :journal) for :name: :reason Check the journal number and send it again, or call accounts.')
        ->and($strings['fees.notice.claim_rejected.subject'] ?? null)->toBe('Payment proof not matched')
        ->and($strings['fees.notice.overdue.title'] ?? null)->toBe('Fees overdue for :first_name')
        ->and($strings['fees.notice.overdue.body'] ?? null)->toBe('Fees of :amount for :first_name are overdue since :date. Pay in mBoB or MPay, then send the proof in the app.')
        ->and($strings['fees.notice.overdue.subject'] ?? null)->toBe('Fees overdue')
        ->and($strings['overview.notice.roll_call.title'] ?? null)->toBe('Roll call not taken yet')
        ->and($strings['overview.notice.roll_call.body'] ?? null)->toBe(':sections has no roll call for :date. Please take it now. Reminder from :name.')
        ->and($strings)->not->toHaveKey('overview.notice.roll_call.subject');

    // The placeholders are filled by __(), as every other notice is.
    expect(__('fees.notice.claim_confirmed.body', ['amount' => 'Nu. 14,000.00', 'name' => 'Karma', 'receipt' => 'RCT-2026-000001']))
        ->toBe('Nu. 14,000.00 for Karma is confirmed. Receipt RCT-2026-000001.')
        ->and(__('fees.notice.overdue.title', ['first_name' => 'Karma']))->toBe('Fees overdue for Karma');

    // Email subjects name no child and no amount (S14).
    foreach (['claim_confirmed', 'claim_rejected', 'overdue'] as $notice) {
        expect($strings["fees.notice.{$notice}.subject"])->not->toContain(':');
    }
});

it('never offers fees.child.view or fees.claim.create on a staff role', function (): void {
    $parentOnly = [FeesPermission::CHILD_VIEW, FeesPermission::CLAIM_CREATE];

    expect(PermissionRegistry::NOT_OFFERED)->toContain(...$parentOnly);

    $roles = [SchoolRole::factory()->make(['name' => 'Office clerk']), ...array_map(fn (Role $role): SchoolRole => SchoolRole::factory()->builtIn($role)->make(), Role::staff())];
    foreach ($roles as $role) {
        $offered = app(RoleRules::class)->offeredKeys($role);
        expect(array_intersect($parentOnly, $offered))->toBe([])
            ->and(app(RoleRules::class)->normalise($role, $parentOnly))->not->toContain(...$parentOnly);
    }

    // The accountant's queue permission is an ordinary tick.
    $clerk = SchoolRole::factory()->make(['name' => 'Office clerk']);
    expect(app(RoleRules::class)->offeredKeys($clerk))->toContain(FeesPermission::CLAIM_VERIFY);
});
