<?php

declare(strict_types=1);

use App\Modules\Fees\Models\FeeCharge;
use App\Platform\Authorization\Role;
use App\Platform\Modules\ModuleList;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\SourceLinks;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Fixtures\Modules\Anchor\AnchorServiceProvider;
use Tests\Fixtures\Ui\FixtureSourceLink;
use Tests\Support\ActsInSchool;
use Tests\Support\FeePayments;

/*
 * The journals' links to their source documents (plan M1): Ledger imports no module, so each module answers for its
 * own source types (manifest sourceLinks), asked only while it is on, and a link is given only to someone who may
 * open the page it leads to.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('links a fee document to its page, while fees are on and for someone who may see fee status', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14000]]);
    $charge = FeeCharge::query()->where('student_id', $pema->student_id)->firstOrFail();
    $links = app(SourceLinks::class);

    // A payment opens its receipt; a charge the student's fees.
    expect($links->for('fees.payment', $payment->id))->toBe([
        'url' => route('fees.payments.receipt', ['school' => $school, 'payment' => $payment->id]),
        'label' => __('fees.source_link.payment'),
    ])->and($links->for('fees.charge', $charge->id))->toBe([
        'url' => route('fees.students.show', ['school' => $school, 'student' => $pema->student_id]),
        'label' => __('fees.source_link.student'),
    ]);

    // A type no module answers for, an id that is no document, and one that is not even an id: no link.
    expect($links->for('tests.source', (string) Str::uuid7()))->toBeNull()
        ->and($links->for('fees.payment', (string) Str::uuid7()))->toBeNull()
        ->and($links->for('fees.charge', 'not-an-id'))->toBeNull();

    // The principal and support see fee status, so they get the link; a facilitator does not.
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    expect($links->for('fees.payment', $payment->id))->not->toBeNull();
    ActsInSchool::asSupport($school);
    expect($links->for('fees.payment', $payment->id))->not->toBeNull();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Facilitator));
    expect($links->for('fees.payment', $payment->id))->toBeNull();

    // With fees switched off, Fees is not asked.
    ActsInSchool::signedIn($school, ActsInSchool::setupAdmin($school));
    app(SwitchModule::class)->handle('fees', false);
    expect($links->for('fees.payment', $payment->id))->toBeNull();
});

/**
 * A core probe module (always on) whose source links are FixtureSourceLink's, asked first, with its two routes: one
 * guarded by ledger.report.view, one with no `can:` at all.
 */
function sourceLinkProbe(): void
{
    $probe = ModuleManifest::fromArray(['key' => 'probe', 'tier' => ModuleManifest::TIER_CORE, 'provider' => AnchorServiceProvider::class, 'sourceLinks' => [FixtureSourceLink::class]], base_path('tests/Fixtures/Ui'));
    app()->instance(ModuleList::class, new ModuleList([$probe, ...ModuleRegistry::all()]));
    app()->forgetInstance(SchoolModules::class);
    Route::middleware(['web'])->prefix('s/{school:slug}/probe')->group(function (): void {
        Route::get('guarded/{thing}', fn (): string => 'guarded')->middleware('can:ledger.report.view')->name('probe.guarded');
        Route::get('unguarded', fn (): string => 'unguarded')->name('probe.unguarded');
    });
    Route::getRoutes()->refreshNameLookups();
}

it('gives no link to a route that carries no permission (phase L review I6)', function (): void {
    $school = School::factory()->create();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Accountant));
    sourceLinkProbe();

    expect(app(SourceLinks::class)->for('probe.unguarded', (string) Str::uuid7()))->toBeNull()
        ->and(app(SourceLinks::class)->for('probe.own', 'x1'))->toBe(['url' => route('probe.guarded', ['school' => $school, 'thing' => 'x1']), 'label' => 'Guarded']);
});

it('always links into the current school, whatever school the target names (phase L review I6)', function (): void {
    $school = School::factory()->create();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Accountant));
    sourceLinkProbe();

    expect(app(SourceLinks::class)->for('probe.school', 'x1'))->toBe(['url' => route('probe.guarded', ['school' => $school, 'thing' => 'x1']), 'label' => 'Guarded']);
});

it('gives no link to a route of another module than the one that answered (phase L review I6)', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14000]]);
    sourceLinkProbe();

    // The accountant may open the receipt, but the probe module may not link to Fees' page.
    expect(app(SourceLinks::class)->for('probe.foreign', $payment->id))->toBeNull()
        ->and(app(SourceLinks::class)->for('fees.payment', $payment->id))->not->toBeNull();
});

it('links many documents at once, with the same reads for three as for one (wave C item 2)', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    $payments = [
        FeePayments::record([[$pema->student_id, 1000]], ref: 'MB-1'),
        FeePayments::record([[$pema->student_id, 1000]], ref: 'MB-2'),
        FeePayments::record([[$pema->student_id, 1000]], ref: 'MB-3'),
    ];
    $charge = FeeCharge::query()->where('student_id', $pema->student_id)->firstOrFail();
    $missing = (string) Str::uuid7();
    $links = app(SourceLinks::class);

    $many = $links->forMany([['fees.payment', $payments[0]->id], ['fees.payment', $payments[1]->id], ['fees.charge', $charge->id], ['fees.payment', $missing], ['tests.source', $missing]]);
    expect($many)->toBe([
        'fees.payment '.$payments[0]->id => $links->for('fees.payment', $payments[0]->id),
        'fees.payment '.$payments[1]->id => $links->for('fees.payment', $payments[1]->id),
        'fees.charge '.$charge->id => $links->for('fees.charge', $charge->id),
    ]);

    expect(sourceLinkReads($links, array_map(fn ($payment): array => ['fees.payment', $payment->id], $payments)))
        ->toBe(sourceLinkReads($links, [['fees.payment', $payments[0]->id]]));
});

/**
 * How many queries SourceLinks::forMany() makes for $sources.
 *
 * @param  list<array{string, string}>  $sources
 */
function sourceLinkReads(SourceLinks $links, array $sources): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $links->forMany($sources);
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}
