<?php

declare(strict_types=1);

use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\Livewire\Requests\Index;
use App\Modules\Leave\Livewire\Requests\Show;
use App\Modules\Leave\Models\LeaveLedgerLine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LeaveAsks;

/*
 * The leave requests screens (plan L5): `/leave/requests` (Waiting and Decided) and one request with Approve and
 * Reject, for leave.request.decide holders. The clock is Wednesday 10 March 2027, 10:00 in Thimphu.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-03-10 04:00:00');
    Mail::fake();
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('shows the waiting queue, the detail with balance and who else is away, and decides from the page', function (): void {
    $f = LeaveAsks::school();
    $wedding = $f->ask($f->karma);
    $exams = $f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22', 'reason' => 'My own exams']);
    $deki = $f->ask($f->admin, ['from_date' => '2027-03-17', 'to_date' => '2027-03-17', 'reason' => 'Dentist']);
    $pemas = $f->ask($f->principal, ['from_date' => '2027-03-24', 'to_date' => '2027-03-24', 'reason' => 'Puja at home']);
    $slug = $f->school->slug;

    // The list: what waits for Pema, oldest first day first, never her own.
    ActsInSchool::signedIn($f->school, $f->principal);
    $list = Livewire::test(Index::class);
    $list->assertSeeInOrder(['Karma Dorji', 'Mon 15 Mar to Wed 17 Mar', 'Deki Wangmo', 'Wed 17 Mar', 'Karma Dorji', 'Mon 22 Mar']);
    $list->assertDontSee('Pema Choden')
        ->assertSee(route('leave.requests.show', ['school' => $f->school, 'request' => $wedding]), escape: false)
        ->set('tab', 'decided')->assertDontSee('Karma Dorji')->assertSee(__('leave.requests.nothing_decided'));
    ActsInSchool::none();
    http()->actingAs($f->principal)->get("/s/{$slug}/leave/requests")->assertOk()->assertSee('Leave requests');
    http()->actingAs($f->karma)->get("/s/{$slug}/leave/requests")->assertForbidden();
    http()->actingAs($f->karma)->get("/s/{$slug}/leave/requests/{$wedding->id}")->assertForbidden();
    http()->actingAs($f->principal)->get("/s/{$slug}/leave/requests/{$wedding->id}")->assertOk()->assertSee('A family wedding');

    // The detail: who, what, the balance with this one waiting, and who else is away over any of its days.
    ActsInSchool::signedIn($f->school, $f->principal);
    $page = Livewire::test(Show::class, ['request' => $wedding]);
    $page->assertSee('Karma Dorji')->assertSee('Casual leave')->assertSee('Mon 15 Mar 2027 to Wed 17 Mar 2027')->assertSee('3 days')->assertSee('A family wedding');
    $page->assertSeeInOrder(['Entitled', '10', 'Used', '0', 'Waiting, with this one', '4', 'Left if approved', '7']);
    $page->assertSeeInOrder([__('leave.requests.others_away'), 'Deki Wangmo', 'Wed 17 Mar', 'Waiting']);
    // Approve, with a note, after confirming (a confirm with no dialog open does nothing).
    $page->call('confirmApprove')->assertSet('asking', '')
        ->call('askApprove')->assertSee('Approve 3 days of casual leave for Karma Dorji?')
        ->set('reason', 'Enjoy the wedding')->call('confirmApprove');
    $page->assertHasNoErrors();
    $page->assertSee('The leave of Karma Dorji is approved.')->assertSee(__('leave.requests.status.approved'))->assertSee('Enjoy the wedding');
    expect($wedding->refresh()->status)->toBe(LeaveRequestStatus::Approved)
        ->and($wedding->decision_reason)->toBe('Enjoy the wedding')
        ->and(LeaveLedgerLine::query()->where('leave_request_id', $wedding->id)->count())->toBe(1);

    // Reject needs a reason.
    $reject = Livewire::test(Show::class, ['request' => $exams])
        ->call('askReject')->assertSee('Turn down the leave of Karma Dorji?')
        ->call('confirmReject');
    $reject->assertHasErrors('reason');
    $reject->assertSee('Please give a short reason.')->assertSet('asking', 'reject')
        ->set('reason', 'Exam week')->call('confirmReject');
    $reject->assertHasNoErrors();
    $reject->assertSee('The leave of Karma Dorji is not approved.');
    expect($exams->refresh()->status)->toBe(LeaveRequestStatus::Rejected);

    // Decided meanwhile in another tab: the page says so.
    $stale = Livewire::test(Show::class, ['request' => $deki])->call('askApprove');
    $f->reject($f->principal, $deki, 'Busy week');
    $stale->call('confirmApprove')->assertSee('This leave was already decided or cancelled.');
    expect($deki->refresh()->status)->toBe(LeaveRequestStatus::Rejected);

    // Her own: shown, but not hers to decide.
    ActsInSchool::signedIn($f->school, $f->principal);
    Livewire::test(Show::class, ['request' => $pemas])->assertOk()->assertSee('Puja at home')
        ->assertSee(__('leave.requests.own'))->assertDontSee(__('leave.requests.approve'))
        ->call('askApprove')->call('confirmApprove')->assertSee('You cannot decide this leave. Your own leave is decided by someone else.');
    expect($pemas->refresh()->status)->toBe(LeaveRequestStatus::Waiting);

    // Decided: newest first, with how and by whom.
    $decided = Livewire::test(Index::class)->set('tab', 'decided');
    $decided->assertSeeInOrder(['Deki Wangmo', __('leave.requests.status.rejected'), 'Karma Dorji', __('leave.requests.status.rejected'), 'Karma Dorji', __('leave.requests.status.approved')]);
    $decided->assertSee($f->principal->display_name);
    Livewire::test(Index::class)->assertSee(__('ui.table.nothing_waiting'));
});
