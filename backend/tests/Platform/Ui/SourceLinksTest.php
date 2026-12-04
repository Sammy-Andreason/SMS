<?php

declare(strict_types=1);

use App\Modules\Fees\Models\FeeCharge;
use App\Platform\Authorization\Role;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Ui\SourceLinks;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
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
