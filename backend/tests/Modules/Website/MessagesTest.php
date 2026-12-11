<?php

declare(strict_types=1);

use App\Modules\Website\Actions\MarkMessageHandled;
use App\Modules\Website\Livewire\Messages\Index as MessagesIndex;
use App\Modules\Website\Models\WebsiteMessage;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Website;

/**
 * The Messages list (website plan W11): the website's enquiries and contact messages, newest first, marked handled with
 * a note (audited, then frozen); possible spam behind its filter; how many were not emailed. website.manage only.
 */
afterEach(function (): void {
    ActsInSchool::none();
});

/** A school with the website on, and a principal of it (website.manage) signed in. */
function messagesEditor(): School
{
    $school = Website::school();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));

    return $school;
}

it('lists messages newest first and marks one handled with a note, audited', function (): void {
    $school = messagesEditor();
    $old = WebsiteMessage::factory()->create(['name' => 'First sender']);
    $enquiry = WebsiteMessage::factory()->enquiry('Karma Dema', 'Grade 1')->create(['name' => 'Second sender', 'email' => null, 'phone' => '+442079460958', 'message' => 'Is there a bus?']);
    http()->travelTo(now()->setTimezone('UTC')->setTime(4, 30));
    WebsiteMessage::factory()->create(['name' => 'Third sender']);

    Livewire::test(MessagesIndex::class)->assertOk()
        ->assertSeeInOrder(['Third sender', 'Second sender', 'First sender'])
        ->assertSee(['Admission enquiry', 'Contact message', '+442079460958', 'Karma Dema, Grade 1', 'Is there a bus?', 'pema@example.test', 'Not handled'])
        // The time in the school's zone (Asia/Thimphu, UTC+6): 04:30 UTC is 10:30 there.
        ->assertSee(now()->format('j M Y').', 10:30')
        // A message keeps its line breaks in the list (one cell per row keeps them; the other columns do not).
        ->assertSeeHtml('class="whitespace-pre-line"');

    // Mark handled asks for a note of what was done (the kit's reason box, in this screen's words) and keeps it with
    // who and when.
    $screen = Livewire::test(MessagesIndex::class)->call('askRowAction', 'mark_handled', $enquiry->id)
        ->assertSee(['What was done', 'Kept with the message, for everyone who opens this list.'])
        ->assertDontSee([__('ui.confirm.reason_label'), __('ui.confirm.reason_hint')]);
    $screen->set('reason', 'Rang')->call('confirmRowAction')->assertHasErrors(['reason' => 'Write what was done, in at least 5 characters.']);
    $screen->set('reason', str_repeat('n', 501))->call('confirmRowAction')->assertHasErrors(['reason' => 'Keep the note to 500 characters or fewer.']);
    $screen->set('reason', 'Called back; visit on Monday.')->call('confirmRowAction')->assertHasNoErrors();
    $screen->assertSee('Marked handled.');
    $enquiry->refresh();
    expect([$enquiry->isHandled(), $enquiry->handled_note, $enquiry->handled_by_user_id])->toBe([true, 'Called back; visit on Monday.', auth()->id()]);

    $audit = AuditEvent::query()->where('subject_type', 'website.message')->where('subject_id', $enquiry->id)->where('action', 'website.message.updated')->sole();
    expect(json_encode($audit->after))->toContain('Called back; visit on Monday.')
        ->and($audit->actor_user_id)->toBe(auth()->id());

    // Done once: the row action is gone, a second mark is refused in words, and the row is frozen in the database.
    Livewire::test(MessagesIndex::class)->call('runRowAction', 'mark_handled', $enquiry->id)->assertForbidden();
    $refused = null;
    try {
        app(MarkMessageHandled::class)->handle($enquiry, 'Again.');
    } catch (FieldError $e) {
        $refused = $e->messageKey;
    }
    expect($refused)->toBe('website.messages.already_handled');
    // (Each in a savepoint, so the refused update leaves the test's transaction usable.)
    expect(fn () => DB::transaction(fn () => WebsiteMessage::query()->whereKey($enquiry->id)->update(['handled_note' => 'Changed'])))->toThrow(QueryException::class);
    // What the visitor sent never changes, handled or not.
    expect(fn () => DB::transaction(fn () => WebsiteMessage::query()->whereKey($old->id)->update(['message' => 'Changed'])))->toThrow(QueryException::class);

    // A blank note is refused; the kit asks for at least five characters, the Action for any.
    Livewire::test(MessagesIndex::class)->call('askRowAction', 'mark_handled', $old->id)->set('reason', '  ')->call('confirmRowAction')->assertHasErrors('reason');
    expect(fn () => app(MarkMessageHandled::class)->handle($old, ' '))->toThrow(FieldError::class)
        ->and(fn () => app(MarkMessageHandled::class)->handle($old, str_repeat('n', 501)))->toThrow(FieldError::class)
        ->and($old->refresh()->isHandled())->toBeFalse();
});

it('hides possible spam behind its filter and leaves it out of the not-emailed count', function (): void {
    messagesEditor();
    WebsiteMessage::factory()->create(['name' => 'Real parent']);
    WebsiteMessage::factory()->create(['name' => 'Not emailed one', 'noticed' => false]);
    WebsiteMessage::factory()->create(['name' => 'Not emailed two', 'noticed' => false]);
    WebsiteMessage::factory()->create(['name' => 'Spam robot', 'noticed' => false, 'suspected_spam' => true]);
    // A handled message that was not emailed no longer needs saying.
    WebsiteMessage::factory()->create(['name' => 'Handled', 'noticed' => false])->forceFill(['handled_at' => now(), 'handled_by_user_id' => auth()->id(), 'handled_note' => 'Done.'])->save();

    Livewire::test(MessagesIndex::class)
        ->assertSee(['Real parent', 'Not emailed one', '2 messages not yet handled were not emailed to the school.'])
        ->assertDontSee('Spam robot')
        ->set('filterValues.show', 'spam')
        ->assertSee('Spam robot')->assertDontSee('Real parent')
        ->set('filterValues.show', 'all')
        ->assertSee(['Spam robot', 'Real parent']);

    // One left: said in the singular.
    WebsiteMessage::query()->where('name', 'Not emailed two')->sole()->forceFill(['handled_at' => now(), 'handled_by_user_id' => auth()->id(), 'handled_note' => 'Done.'])->save();
    Livewire::test(MessagesIndex::class)->assertSee('One message not yet handled was not emailed to the school.');
});

it('refuses the Messages list and Mark handled to a role without website.manage', function (): void {
    $school = messagesEditor();
    $message = WebsiteMessage::factory()->create();
    ActsInSchool::none();
    $facilitator = ActsInSchool::userWithRole($school, Role::Facilitator);
    ActsInSchool::signedIn($school, $facilitator);

    expect(fn () => app(MarkMessageHandled::class)->handle($message, 'Called back.'))->toThrow(AuthorizationException::class);
    // The route refuses the screen (a setup list checks no permission of its own on mount, WR21).
    http()->actingAs($facilitator)->get("http://localhost/s/{$school->slug}/website/messages")->assertForbidden();
    expect(inSchool($school, fn (): bool => $message->refresh()->isHandled()))->toBeFalse();

    // Its holder opens it from the Website nav.
    ActsInSchool::none();
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    http()->actingAs($principal)->get("http://localhost/s/{$school->slug}/website/messages")->assertOk()->assertSee(__('website.nav.messages'));
});
