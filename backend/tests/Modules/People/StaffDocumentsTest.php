<?php

declare(strict_types=1);

use App\Modules\People\Actions\AddStaffDocument;
use App\Modules\People\Actions\DownloadStaffDocument;
use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\Actions\VoidStaffDocument;
use App\Modules\People\Livewire\Staff\DocumentForm;
use App\Modules\People\Livewire\Staff\Show;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffDocument;
use App\Modules\People\StaffDocumentKind;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Files\FileStore;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\MissingSchoolContext;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Pdf;

/**
 * A staff member's documents (P4, T12): a CID copy, an appointment letter, a contract, a certificate or another, each a
 * stored file (FileStore: the type sniffed from the bytes, an image re-encoded) with a title and an optional expiry.
 * people.staff.private only. Voided with a reason, never deleted: a voided document leaves the list and keeps its row
 * and its file. A download link is minted only when it is asked for, after the permission check.
 */
afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

function docStaff(School $school, string $name = 'Karma Wangchuk'): Staff
{
    return inSchool($school, fn (): Staff => app(SaveStaff::class)->handle(['name' => $name, 'email' => Str::lower((string) Str::ulid()).'@example.com', 'roles' => ['facilitator']]));
}

/** A real JPEG made by GD, with a comment segment carrying $marker spliced in after its start marker. */
function docJpeg(string $marker): string
{
    $image = imagecreatetruecolor(40, 30);
    imagefilledrectangle($image, 0, 0, 39, 29, (int) imagecolorallocate($image, 0, 196, 248));
    ob_start();
    imagejpeg($image);
    $jpeg = (string) ob_get_clean();

    return substr($jpeg, 0, 2)."\xFF\xFE".pack('n', strlen($marker) + 2).$marker.substr($jpeg, 2);
}

/**
 * Adds a document as whoever is signed in.
 *
 * @param  array<string, mixed>  $input
 */
function addDoc(School $school, Staff $staff, UploadedFile $file, array $input): StaffDocument
{
    return inSchool($school, fn (): StaffDocument => app(AddStaffDocument::class)->handle($staff, $file, $input));
}

/**
 * The refusal of adding a document, or null.
 *
 * @param  array<string, mixed>  $input
 */
function docError(School $school, Staff $staff, UploadedFile $file, array $input): ?FieldError
{
    try {
        addDoc($school, $staff, $file, $input);
    } catch (FieldError $e) {
        return $e;
    }

    return null;
}

function docPdf(string $name = 'Contract.pdf', string $body = 'contract'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, Pdf::bytes($body));
}

it('uploads a PDF and an image as staff documents, the image re-encoded', function (): void {
    [$a] = twoSchools();
    // 1 March in Thimphu (UTC+6) is still 28 February in UTC until 18:00: the school's date decides "past".
    Carbon::setTestNow('2027-02-28 20:00:00');
    $staff = docStaff($a);
    $admin = ActsInSchool::setupAdmin($a);
    $pdfBytes = Pdf::bytes('appointment');

    $letter = addDoc($a, $staff, UploadedFile::fake()->createWithContent('Letter.pdf', $pdfBytes), [
        'kind' => 'appointment_letter', 'title' => '  Appointment letter 2027  ', 'expires_on' => '',
    ]);
    Carbon::setTestNow('2027-02-28 20:05:00');
    $cid = addDoc($a, $staff, UploadedFile::fake()->createWithContent('cid.jpg', docJpeg('SECRET-EXIF-MARKER')), [
        'kind' => 'cid_copy', 'title' => 'CID card', 'expires_on' => '2027-02-28',
    ]);

    [$letterFile, $cidFile] = inSchool($a, fn (): array => [StoredFile::query()->findOrFail($letter->file_id), StoredFile::query()->findOrFail($cid->file_id)]);
    $store = app(FileStore::class);
    expect([$letter->kind, $letter->title, $letter->expires_on, $letter->uploaded_by_user_id])
        ->toBe([StaffDocumentKind::AppointmentLetter, 'Appointment letter 2027', null, $admin->id])
        ->and([$cid->kind, $cid->expires_on?->toDateString()])->toBe([StaffDocumentKind::CidCopy, '2027-02-28'])
        // The PDF byte for byte; the picture re-encoded, its comment gone.
        ->and($letterFile->mime)->toBe('application/pdf')
        ->and($letterFile->path)->toStartWith("schools/{$a->id}/people/")
        ->and(inSchool($a, fn (): string => $store->contents($letterFile)))->toBe($pdfBytes)
        ->and($cidFile->mime)->toBe('image/jpeg')
        ->and(inSchool($a, fn (): string => $store->contents($cidFile)))->not->toContain('SECRET-EXIF-MARKER')
        ->and($cidFile->sha256)->not->toBe(hash('sha256', docJpeg('SECRET-EXIF-MARKER')));

    // Each addition is audited.
    expect(inSchool($a, fn (): array => array_column(dbRows('select action from audit_events where subject_type = ? order by created_at, id', ['people.staff_document']), 'action')))
        ->toBe([AddStaffDocument::AUDIT, AddStaffDocument::AUDIT]);

    // The page lists them, newest first: kind, title, expiry (red once past, by the school's date), uploaded on.
    $page = Livewire::test(Show::class, ['staff' => $staff]);
    $page->assertSee(__('people.staff.document.title'))
        ->assertSeeInOrder(['CID card', __('people.staff.document.kind.cid_copy'), 'Appointment letter 2027', __('people.staff.document.kind.appointment_letter')])
        ->assertSee('1 Mar 2027')
        ->assertSee('href="'.route('people.staff.document', ['school' => $a, 'staff' => $staff]).'"', false);
    expect($page->html())->toMatch('/class="[^"]*text-bad[^"]*"[^>]*>\s*28 Feb 2027/');

    // An expiry on the school's today is not yet past.
    Carbon::setTestNow('2027-02-27 20:00:00');
    expect(Livewire::test(Show::class, ['staff' => $staff])->html())->not->toMatch('/text-bad/');

    // Through the form: kind, title, no expiry and a picture, then back to the staff page. On the real clock: Livewire's
    // test uploads come out empty under a clock set ahead of the file's own time.
    Carbon::setTestNow();
    // Then through the form: kind, title, no expiry and a picture, then back to the staff page.
    $form = Livewire::test(DocumentForm::class, ['staff' => $staff])
        ->set('kind', 'certificate')
        ->set('title', 'B.Ed. certificate')
        ->set('expiresOn', '')
        ->set('file', UploadedFile::fake()->createWithContent('cert.jpg', docJpeg('certificate')))
        ->call('save');
    $form->assertHasNoErrors();
    $form->assertRedirect(route('people.staff.show', ['school' => $a, 'staff' => $staff]));
    expect(inSchool($a, fn (): array => StaffDocument::query()->where('staff_id', $staff->id)->orderBy('title')->pluck('title')->all()))
        ->toBe(['Appointment letter 2027', 'B.Ed. certificate', 'CID card']);

    // The kinds, by their words, as the form's select offers them.
    expect(StaffDocumentKind::options())->toBe([
        'cid_copy' => 'CID copy',
        'appointment_letter' => 'Appointment letter',
        'contract' => 'Contract',
        'certificate' => 'Certificate',
        'other' => 'Other',
    ]);

    // Refused: no or a bad kind, no title or one over 100 characters, an expiry that is not a date; 100 is kept.
    $refusals = [];
    foreach ([
        ['kind' => '', 'title' => 'x'],
        ['kind' => 'passport', 'title' => 'x'],
        ['kind' => 'other', 'title' => '   '],
        ['kind' => 'other', 'title' => str_repeat('a', 101)],
        ['kind' => 'other', 'title' => 'x', 'expires_on' => '2027-02-30'],
    ] as $input) {
        $refused = docError($a, $staff, docPdf(), $input);
        $refusals[] = $refused === null ? null : $refused->field.'|'.$refused->messageKey;
    }
    expect($refusals)->toBe([
        'kind|people.staff.document.kind_invalid',
        'kind|people.staff.document.kind_invalid',
        'title|people.staff.document.title_required',
        'title|people.staff.document.title_required',
        'expires_on|people.staff.document.expires_on_invalid',
    ])->and(addDoc($a, $staff, docPdf(), ['kind' => 'other', 'title' => str_repeat('a', 100)])->title)->toBe(str_repeat('a', 100));

    // The form says a missing file under the file field, and its other refusals under theirs.
    $form = Livewire::test(DocumentForm::class, ['staff' => $staff])->set('kind', 'contract')->set('title', 'Contract')->call('save');
    $form->assertHasErrors(['file']);
    $form->assertSee(__('people.staff.document.file_required'))
        ->set('file', docPdf())->set('title', '')
        ->call('save');
    $form->assertHasErrors(['title']);
});

it('refuses a file type off the allow-list in words on the file field', function (): void {
    [$a] = twoSchools();
    $staff = docStaff($a);
    ActsInSchool::setupAdmin($a);
    $files = fn (): int => inSchool($a, fn (): int => StoredFile::query()->count());
    $before = $files();

    // A web page named as a PDF: the bytes decide.
    $page = UploadedFile::fake()->createWithContent('contract.pdf', '<html><body>not a pdf</body></html>');
    $refused = docError($a, $staff, $page, ['kind' => 'contract', 'title' => 'Contract']);
    expect($refused?->field)->toBe('file')
        ->and($refused?->messageKey)->toBe('files.type_not_allowed');

    // A refused kind or title stores nothing either: the fields are checked before the file is.
    expect(docError($a, $staff, docPdf(), ['kind' => 'passport', 'title' => 'x'])?->field)->toBe('kind');

    // On the form, in words, under the file.
    $form = Livewire::test(DocumentForm::class, ['staff' => $staff])
        ->set('kind', 'contract')->set('title', 'Contract')
        ->set('file', UploadedFile::fake()->createWithContent('notes.txt', 'plain words'))
        ->call('save');
    $form->assertHasErrors(['file']);
    $form->assertSee(__('files.type_not_allowed'))->assertNoRedirect();

    expect(inSchool($a, fn (): int => StaffDocument::query()->count()))->toBe(0)
        ->and($files())->toBe($before);
});

it('voids a document with a reason, hides it and keeps the row and the file', function (): void {
    [$a] = twoSchools();
    $staff = docStaff($a);
    $admin = ActsInSchool::setupAdmin($a);
    $kept = addDoc($a, $staff, docPdf('Kept.pdf', 'kept'), ['kind' => 'contract', 'title' => 'Contract 2027']);
    $wrong = addDoc($a, $staff, docPdf('Wrong.pdf', 'wrong'), ['kind' => 'other', 'title' => 'Uploaded by mistake']);
    $void = fn (StaffDocument $doc, string $reason): ?string => inSchool($a, function () use ($doc, $reason): ?string {
        try {
            app(VoidStaffDocument::class)->handle($doc, $reason);
        } catch (FieldError $e) {
            return $e->field.'|'.$e->messageKey;
        }

        return null;
    });

    // A reason is required, at most 200 characters.
    expect($void($wrong, '  '))->toBe('reason|people.staff.document.reason_required')
        ->and($void($wrong, str_repeat('r', 201)))->toBe('reason|people.staff.document.reason_required');

    // From the page: Void asks the reason, then voids.
    $page = Livewire::test(Show::class, ['staff' => $staff])->assertSee('Uploaded by mistake');
    $page->call('askVoidOf', $wrong->id)
        ->assertSet('asking', 'void')
        ->call('void');
    $page->assertHasErrors(['reason']);
    $page->set('reason', 'Not this staff member\'s')->call('void');
    $page->assertHasNoErrors();
    $page->assertSet('asking', '')
        ->assertSee(__('people.staff.document.voided', ['title' => 'Uploaded by mistake']))
        ->assertDontSeeHtml('document-'.$wrong->id)
        ->assertSeeHtml('document-'.$kept->id);
    Livewire::test(Show::class, ['staff' => $staff])->assertDontSee('Uploaded by mistake')->assertSee('Contract 2027');

    // The row is kept with who, when and why; the file and its row too.
    $row = inSchool($a, fn (): StaffDocument => StaffDocument::query()->findOrFail($wrong->id));
    expect([$row->voided_by_user_id, $row->void_reason, $row->voided_at !== null])->toBe([$admin->id, 'Not this staff member\'s', true]);
    $file = inSchool($a, fn (): StoredFile => StoredFile::query()->findOrFail($wrong->file_id));
    Storage::disk($file->disk)->assertExists($file->path);
    expect(inSchool($a, fn (): array => array_column(dbRows('select action, reason from audit_events where subject_id = ? order by created_at, id', [$wrong->id]), 'reason', 'action')))
        ->toBe([AddStaffDocument::AUDIT => null, VoidStaffDocument::AUDIT => 'Not this staff member\'s']);

    // Voided once; then not offered, not voidable again, and nothing else of it may change.
    expect($void($row, 'Again'))->toBe('document|people.staff.document.already_voided');
    // A page drawn before the void still offers it: the Action answers in words (M3), and nothing changes.
    $stale = Livewire::test(Show::class, ['staff' => $staff])->call('askVoidOf', $wrong->id)->assertSet('asking', 'void')
        ->set('reason', 'Again')->call('void');
    $stale->assertSet('asking', '')->assertHasErrors(['formError']);
    $stale->assertSee(__('people.staff.document.already_voided'));
    expect(inSchool($a, fn (): string => (string) StaffDocument::query()->findOrFail($wrong->id)->void_reason))->toBe('Not this staff member\'s');
    inSchool($a, fn () => expectViolation(fn () => StaffDocument::query()->whereKey($kept->id)->update(['title' => 'Changed']), 'staff_documents_freeze'));
    expect(fn () => inSchool($a, fn () => DB::transaction(fn () => StaffDocument::query()->whereKey($kept->id)->delete())))->toThrow(QueryException::class, 'permission denied');

    // A void needs the dialog open: a bare confirm does nothing.
    Livewire::test(Show::class, ['staff' => $staff])->set('reason', 'Sneaky')->call('void');
    expect(inSchool($a, fn (): ?string => StaffDocument::query()->findOrFail($kept->id)->void_reason))->toBeNull();
});

it('refuses documents to the principal, who lacks people.staff.private', function (): void {
    [$a] = twoSchools();
    $staff = docStaff($a);
    ActsInSchool::setupAdmin($a);
    $doc = addDoc($a, $staff, docPdf(), ['kind' => 'contract', 'title' => 'Contract 2027']);
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    $access = ActsInSchool::signedIn($a, $principal);
    expect($access->can('people.staff.view'))->toBeTrue()
        ->and($access->can('people.staff.private'))->toBeFalse();

    // The Actions.
    expect(fn () => addDoc($a, $staff, docPdf(), ['kind' => 'contract', 'title' => 'Mine']))->toThrow(AuthorizationException::class)
        ->and(fn () => inSchool($a, fn () => app(VoidStaffDocument::class)->handle($doc, 'Mine')))->toThrow(AuthorizationException::class);
    // With no signed-in request at all, too.
    app()->forgetInstance(AccessContext::class);
    expect(AccessContext::current())->toBeNull()
        ->and(fn () => addDoc($a, $staff, docPdf(), ['kind' => 'contract', 'title' => 'Mine']))->toThrow(AuthorizationException::class);

    // The form: route, mount, and a save after an admin's mount.
    http()->actingAs($principal, 'web')->get("/s/{$a->slug}/staff/{$staff->id}/documents/new")->assertForbidden();
    ActsInSchool::signedIn($a, $principal);
    Livewire::test(DocumentForm::class, ['staff' => $staff])->assertForbidden();
    ActsInSchool::setupAdmin($a);
    $form = Livewire::test(DocumentForm::class, ['staff' => $staff])->set('kind', 'contract')->set('title', 'Mine')->set('file', docPdf());
    ActsInSchool::signedIn($a, $principal);
    $form->call('save')->assertForbidden();

    // The page: no Documents section, nothing of the document, no Add.
    http()->actingAs($principal, 'web')->get("/s/{$a->slug}/staff/{$staff->id}")->assertOk()
        ->assertDontSee(__('people.staff.document.title'))
        ->assertDontSee('Contract 2027')
        ->assertDontSee(route('people.staff.document', ['school' => $a, 'staff' => $staff]));

    // Nor its actions, on a page an admin opened.
    foreach ([['askVoidOf', $doc->id], ['download', $doc->id]] as [$method, $argument]) {
        ActsInSchool::setupAdmin($a);
        $page = Livewire::test(Show::class, ['staff' => $staff]);
        ActsInSchool::signedIn($a, $principal);
        $page->call($method, $argument)->assertForbidden();
    }
    ActsInSchool::setupAdmin($a);
    $page = Livewire::test(Show::class, ['staff' => $staff])->call('askVoidOf', $doc->id)->set('reason', 'Mine');
    ActsInSchool::signedIn($a, $principal);
    $page->call('void')->assertForbidden();

    expect(inSchool($a, fn (): array => [StaffDocument::query()->count(), StaffDocument::query()->findOrFail($doc->id)->voided_at]))->toBe([1, null]);
});

it('mints a download link only after the permission check', function (): void {
    [$a, $b] = twoSchools();
    $staff = docStaff($a);
    $other = docStaff($a, 'Pema Lhamo');
    $admin = ActsInSchool::setupAdmin($a);
    $bytes = Pdf::bytes('signed contract');
    $doc = addDoc($a, $staff, UploadedFile::fake()->createWithContent('Contract.pdf', $bytes), ['kind' => 'contract', 'title' => 'Contract 2027']);
    $elsewhere = addDoc($a, $other, docPdf('Theirs.pdf', 'theirs'), ['kind' => 'contract', 'title' => 'Their contract']);
    $voided = addDoc($a, $staff, docPdf('Old.pdf', 'old'), ['kind' => 'other', 'title' => 'Old']);
    inSchool($a, fn () => app(VoidStaffDocument::class)->handle($voided, 'Old'));
    $otherSchool = docStaff($b, 'Sonam Dorji');
    ActsInSchool::setupAdmin($b);
    $foreign = addDoc($b, $otherSchool, docPdf('Foreign.pdf', 'foreign'), ['kind' => 'contract', 'title' => 'Foreign']);

    // Nothing is minted as the page is drawn: no signed link in it.
    ActsInSchool::setupAdmin($a);
    $page = Livewire::test(Show::class, ['staff' => $staff]);
    expect($page->html())->not->toContain('signature=')
        ->and($page->html())->not->toContain('/files/');

    // Download mints one for this document, and it downloads the file.
    $page->call('download', $doc->id)->assertRedirectContains('/files/'.$doc->file_id);
    $link = inSchool($a, fn (): string => app(FileStore::class)->temporaryUrl(StoredFile::query()->findOrFail($doc->file_id)));
    ActsInSchool::none();
    $response = http()->actingAs($admin, 'web')->get($link);
    $response->assertOk();
    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment')
        ->and($response->streamedContent())->toBe($bytes);

    // Not another staff member's, another school's, or an id that is not one.
    foreach ([$elsewhere->id, $foreign->id, 'not-an-id'] as $id) {
        ActsInSchool::setupAdmin($a);
        Livewire::test(Show::class, ['staff' => $staff])->call('download', $id)->assertNotFound();
    }

    // A voided one, from a page drawn before the void, is refused in words (M3): no link.
    ActsInSchool::setupAdmin($a);
    $refused = Livewire::test(Show::class, ['staff' => $staff])->call('download', $voided->id);
    $refused->assertHasErrors(['formError']);
    $refused->assertSee(__('people.staff.document.already_voided'))->assertNoRedirect();
});

it('audits each download of a document, by whom, and not a refused one', function (): void {
    [$a] = twoSchools();
    $staff = docStaff($a);
    $admin = ActsInSchool::setupAdmin($a);
    $doc = addDoc($a, $staff, docPdf(), ['kind' => 'cid_copy', 'title' => 'CID card']);
    $voided = addDoc($a, $staff, docPdf('Old.pdf', 'old'), ['kind' => 'other', 'title' => 'Old']);
    $page = Livewire::test(Show::class, ['staff' => $staff]);
    inSchool($a, fn () => app(VoidStaffDocument::class)->handle($voided, 'Old'));
    $downloads = fn (): array => inSchool($a, fn (): array => dbRows(
        'select subject_type, subject_id, actor_user_id, before, after from audit_events where action = ? order by created_at, id',
        [DownloadStaffDocument::AUDIT],
    ));

    expect(DownloadStaffDocument::AUDIT)->toBe('people.staff_document.downloaded');
    $page->call('download', $doc->id)->assertRedirectContains('/files/'.$doc->file_id);
    $page->call('download', $doc->id);
    $page->call('download', $voided->id);

    // Twice for the one downloaded, as the document, by the admin; nothing of its content.
    expect($downloads())->toBe(array_fill(0, 2, [
        'subject_type' => 'people.staff_document', 'subject_id' => $doc->id, 'actor_user_id' => $admin->id, 'before' => null, 'after' => null,
    ]));

    // The Action alone: people.staff.private from a signed-in request only, in a school.
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    ActsInSchool::signedIn($a, $principal);
    expect(fn () => inSchool($a, fn () => app(DownloadStaffDocument::class)->handle($doc)))->toThrow(AuthorizationException::class);
    app()->forgetInstance(AccessContext::class);
    expect(fn () => inSchool($a, fn () => app(DownloadStaffDocument::class)->handle($doc)))->toThrow(AuthorizationException::class);
    // With no school it refuses for that first, even a voided document (refused only after).
    ActsInSchool::setupAdmin($a);
    $voidedNow = inSchool($a, fn (): StaffDocument => StaffDocument::query()->findOrFail($voided->id));
    app(CurrentSchool::class)->clear();
    expect(fn () => app(DownloadStaffDocument::class)->handle($voidedNow))->toThrow(MissingSchoolContext::class)
        ->and(fn () => app(DownloadStaffDocument::class)->handle($doc))->toThrow(MissingSchoolContext::class)
        ->and($downloads())->toHaveCount(2);

    // And it hands back the document's own file.
    expect(inSchool($a, fn (): string => app(DownloadStaffDocument::class)->handle($doc)->id))->toBe($doc->file_id)
        ->and($downloads())->toHaveCount(3);
});

it('refuses the add-document form to a role with private details but not the staff list (ruling T94)', function (): void {
    [$a] = twoSchools();
    $staff = docStaff($a);
    // An accountant's role given private details, not people.staff.view.
    $clerk = ActsInSchool::userWithRole($a, Role::Accountant);
    inSchool($a, function (): void {
        SchoolRolePermission::factory()->create(['role_id' => app(SchoolRoles::class)->builtIn(Role::Accountant)->id, 'permission' => 'people.staff.private']);
    });
    $access = ActsInSchool::signedIn($a, $clerk);
    expect([$access->can('people.staff.private'), $access->can('people.staff.view')])->toBe([true, false]);

    // The route, the mount, and a save after an admin's mount.
    http()->actingAs($clerk, 'web')->get("/s/{$a->slug}/staff/{$staff->id}/documents/new")->assertForbidden();
    ActsInSchool::signedIn($a, $clerk);
    Livewire::test(DocumentForm::class, ['staff' => $staff])->assertForbidden();
    ActsInSchool::setupAdmin($a);
    $form = Livewire::test(DocumentForm::class, ['staff' => $staff])->set('kind', 'contract')->set('title', 'Mine')->set('file', docPdf());
    ActsInSchool::signedIn($a, $clerk);
    $form->call('save')->assertForbidden();

    expect(inSchool($a, fn (): int => StaffDocument::query()->count()))->toBe(0);
});

it('keeps private staff details from a support grant (ruling T91)', function (): void {
    [$a] = twoSchools();
    $staff = docStaff($a);
    ActsInSchool::setupAdmin($a);
    $doc = addDoc($a, $staff, docPdf(), ['kind' => 'cid_copy', 'title' => 'CID card']);

    // An existing school: support's permissions come from the registry at each request, not from stored rows.
    $support = ActsInSchool::asSupport($a);
    expect(AccessContext::current()?->can('people.staff.private'))->toBeFalse()
        ->and(AccessContext::current()?->can('people.staff.view'))->toBeTrue();
    Livewire::test(Show::class, ['staff' => $staff])->assertOk()->assertDontSee('CID card')->call('download', $doc->id)->assertForbidden();
    Livewire::test(DocumentForm::class, ['staff' => $staff])->assertForbidden();
    http()->actingAs($support, 'web')->get("/s/{$a->slug}/staff/{$staff->id}/documents/new")->assertForbidden();
});
