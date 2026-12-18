<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\Role;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;

/*
 * The parent app's payment proof (F4): sending a claim for one's own child with the phone's id, and the child's claims
 * with their state. Another family's child is a 404; an id another family's claim holds is a 409 that says nothing
 * of it.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeePayments::school() with Pema and Dawa in V-A: Deki is Pema's parent, Kinley Dawa's.
 *
 * @return array{school: School, accountant: User, pema: Student, dawa: Student}
 */
function pcaSchool(): array
{
    ['school' => $school, 'accountant' => $accountant, 'section' => $section, 'pema' => $pemaEnrolment] = FeePayments::school();
    $pema = Student::query()->findOrFail($pemaEnrolment->student_id);
    $dawa = Student::query()->findOrFail(FeeEnrolments::enrol($section, 'Dawa')->student_id);
    foreach (['deki@example.com' => $pema, 'kinley@example.com' => $dawa] as $email => $child) {
        $guardian = Guardian::factory()->create(['name' => ucfirst(strstr($email, '@', true) ?: $email).' Dorji', 'email' => $email]);
        GuardianStudent::factory()->create(['guardian_id' => $guardian->id, 'student_id' => $child->id, 'is_primary' => true]);
    }
    ActsInSchool::signedIn($school, $accountant);

    return ['school' => $school, 'accountant' => $accountant, 'pema' => $pema, 'dawa' => $dawa];
}

function pcaUser(string $email): User
{
    ActsInSchool::none();
    Auth::forgetGuards();
    $user = app(IdentityBinder::class)->onVerified(Identifier::parse($email) ?? throw new LogicException("Not an email: {$email}"));
    Sanctum::actingAs($user);

    return $user;
}

function pcaPath(School $school, Student $student): string
{
    return "/api/v1/schools/{$school->id}/children/{$student->id}/fees/claims";
}

function pcaShot(): UploadedFile
{
    $image = imagecreatetruecolor(300, 600);
    imagefilledrectangle($image, 0, 0, 299, 599, (int) imagecolorallocate($image, 0, 196, 248));
    ob_start();
    imagejpeg($image);

    return UploadedFile::fake()->createWithContent('screenshot.jpg', (string) ob_get_clean());
}

/**
 * A claim sent from the app as the person with $email (multipart, as the phone sends it).
 *
 * @param  array<string, mixed>  $fields
 * @return TestResponse<Response>
 */
function pcaPost(string $email, string $path, array $fields = []): TestResponse
{
    pcaUser($email);

    return http()->post($path, $fields + [
        'id' => (string) Str::uuid7(), 'amount' => '14000.00', 'method' => 'mbob', 'journal_number' => '77290415',
        'paid_on' => '2026-11-14', 'screenshot' => pcaShot(),
    ], ['Accept' => 'application/json']);
}

/** @return TestResponse<Response> */
function pcaGet(string $email, string $path): TestResponse
{
    pcaUser($email);

    return http()->getJson($path);
}

it('creates a claim for the parent\'s own child and repeats the same id as the same claim', function (): void {
    ['school' => $school, 'pema' => $pema] = pcaSchool();
    $id = (string) Str::uuid7();

    $created = pcaPost('deki@example.com', pcaPath($school, $pema), ['id' => $id, 'note' => 'November tuition', 'journal_number' => '7729-0415'])->assertCreated();

    expect($created->json())->toBe([
        'id' => $id, 'amount' => '14000.00', 'method' => 'mbob', 'journal_number' => '7729-0415', 'paid_on' => '2026-11-14',
        'note' => 'November tuition', 'status' => 'waiting', 'sent_at' => '2026-11-15T10:00:00+00:00', 'receipt_no' => null,
        'payment_voided' => false, 'reject_reason' => null,
    ]);

    // The phone sends again (no answer reached it), in upper case: the same claim, nothing more stored.
    $again = pcaPost('deki@example.com', pcaPath($school, $pema), ['id' => strtoupper($id), 'note' => 'November tuition', 'journal_number' => '7729-0415'])->assertOk();
    expect($again->json())->toBe($created->json());
    inSchool($school, fn () => expect(FeePaymentClaim::query()->count())->toBe(1)->and(StoredFile::query()->count())->toBe(1));

    // Refused fields answer 422 on the field.
    pcaPost('deki@example.com', pcaPath($school, $pema), ['journal_number' => '12'])->assertUnprocessable()
        ->assertJsonPath('code', 'validation.failed')->assertJsonPath('errors.journal_number.0', __('fees.claim.journal_invalid'));
    pcaPost('deki@example.com', pcaPath($school, $pema), ['journal_number' => '55555', 'screenshot' => UploadedFile::fake()->createWithContent('a.jpg', 'not a picture')])->assertUnprocessable()
        ->assertJsonPath('errors.screenshot.0', __('files.not_an_image'));
    // The same number again, another id: the duplicate, with the date only.
    pcaPost('deki@example.com', pcaPath($school, $pema), ['journal_number' => '77290415'])->assertStatus(409)
        ->assertJsonPath('code', 'fees.duplicate_journal_number')->assertJsonPath('first_used_on', '2026-11-15');
});

it('answers 409 resource.id_conflict, revealing nothing, for an id another family\'s claim holds', function (): void {
    ['school' => $school, 'pema' => $pema, 'dawa' => $dawa] = pcaSchool();
    $id = (string) Str::uuid7();
    pcaPost('kinley@example.com', pcaPath($school, $dawa), ['id' => $id, 'note' => 'Dawa, November'])->assertCreated();

    $conflict = pcaPost('deki@example.com', pcaPath($school, $pema), ['id' => $id, 'journal_number' => '55555'])->assertStatus(409)
        ->assertJsonPath('code', 'resource.id_conflict');
    $body = (string) $conflict->getContent();
    expect(str_contains($body, 'Dawa') || str_contains($body, '77290415'))->toBeFalse()
        ->and(array_keys((array) $conflict->json()))->toBe(['type', 'title', 'status', 'code', 'detail']);

    inSchool($school, fn () => expect(FeePaymentClaim::query()->count())->toBe(1)->and(FeePaymentClaim::query()->sole()->student_id)->toBe($dawa->id));
});

it('answers 404 for another family\'s child', function (): void {
    ['school' => $school, 'dawa' => $dawa] = pcaSchool();
    $b = School::query()->whereKeyNot($school->id)->firstOrFail();

    pcaPost('deki@example.com', pcaPath($school, $dawa))->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    pcaGet('deki@example.com', pcaPath($school, $dawa))->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    // Dawa's own parent under another school's path: no role there, so refused before anything is looked up.
    pcaPost('kinley@example.com', pcaPath($b, $dawa))->assertForbidden();
    inSchool($school, fn () => expect(FeePaymentClaim::query()->count())->toBe(0));
});

it('lists the child\'s claims newest first with their state', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema, 'dawa' => $dawa] = pcaSchool();
    $kinley = inSchool($school, fn (): Guardian => Guardian::query()->where('email', 'kinley@example.com')->sole());
    $deki = inSchool($school, fn (): Guardian => Guardian::query()->where('email', 'deki@example.com')->sole());

    // Older claims, checked by accounts: one confirmed (its payment since voided), one rejected; then a waiting one.
    ActsInSchool::signedIn($school, $accountant);
    $payment = FeePayments::record([[$pema->id, 14_000]], on: '2026-11-10', ref: '11110001');
    $confirmed = FeePaymentClaim::factory()->confirmed($payment)->create(['id' => (string) Str::uuid7(), 'student_id' => $pema->id, 'sent_by_guardian_id' => $deki->id, 'journal_number' => '11110001', 'journal_key' => '11110001']);
    app(VoidPayment::class)->handle($payment, 'The transfer bounced');
    Carbon::setTestNow('2026-11-15 10:00:01');
    $rejected = FeePaymentClaim::factory()->rejected('No such transfer on the statement.')->create(['id' => (string) Str::uuid7(), 'student_id' => $pema->id, 'sent_by_guardian_id' => $deki->id]);
    FeePaymentClaim::factory()->create(['id' => (string) Str::uuid7(), 'student_id' => $dawa->id, 'sent_by_guardian_id' => $kinley->id]);
    Carbon::setTestNow('2026-11-15 10:00:02');
    $waiting = pcaPost('deki@example.com', pcaPath($school, $pema))->assertCreated()->json('id');

    $list = pcaGet('deki@example.com', pcaPath($school, $pema).'?limit=2')->assertOk();
    expect(array_column((array) $list->json('data'), 'id'))->toBe([$waiting, $rejected->id])
        ->and($list->json('data.1'))->toMatchArray(['status' => 'rejected', 'reject_reason' => 'No such transfer on the statement.', 'receipt_no' => null, 'payment_voided' => false])
        ->and(array_keys((array) $list->json('data.0')))->toBe(['id', 'amount', 'method', 'journal_number', 'paid_on', 'note', 'status', 'sent_at', 'receipt_no', 'payment_voided', 'reject_reason']);

    $cursor = $list->json('meta.next_cursor');
    expect($cursor)->toBeString();
    $next = pcaGet('deki@example.com', pcaPath($school, $pema).'?limit=2&cursor='.(is_string($cursor) ? $cursor : ''))->assertOk();
    expect(array_column((array) $next->json('data'), 'id'))->toBe([$confirmed->id])
        ->and($next->json('data.0'))->toMatchArray(['status' => 'confirmed', 'receipt_no' => $payment->receipt_no, 'payment_voided' => true, 'reject_reason' => null])
        ->and($next->json('meta.next_cursor'))->toBeNull();
});

it('shows a claim rejected as already recorded with its receipt, while that payment stands', function (): void {
    // Phase F re-review m2: the notice said the payment is in; the claim must not read as a bare "rejected, could not
    // match". The receipt is the one the family already sees in the child's payments (a standing payment with a line
    // for the child). Once that payment is voided the claim reads as a plain rejection again, with no receipt (P125).
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema] = pcaSchool();
    $deki = inSchool($school, fn (): Guardian => Guardian::query()->where('email', 'deki@example.com')->sole());
    ActsInSchool::signedIn($school, $accountant);
    $payment = FeePayments::record([[$pema->id, 1_400]], on: '2026-11-10', ref: '11110001');
    $voided = FeePayments::record([[$pema->id, 2_000]], on: '2026-11-10', ref: '11110002');
    app(VoidPayment::class)->handle($voided, 'Entered against the wrong number');
    $claim = FeePaymentClaim::factory()->alreadyRecorded($payment, 'The bank shows Nu. 1,400.')->create(['id' => (string) Str::uuid7(), 'student_id' => $pema->id, 'sent_by_guardian_id' => $deki->id, 'journal_number' => '11110001', 'journal_key' => '11110001']);
    $wasRecorded = FeePaymentClaim::factory()->alreadyRecorded($voided)->create(['id' => (string) Str::uuid7(), 'student_id' => $pema->id, 'sent_by_guardian_id' => $deki->id, 'journal_number' => '11110002', 'journal_key' => '11110002']);
    $plain = FeePaymentClaim::factory()->rejected('No such transfer on the statement.')->create(['id' => (string) Str::uuid7(), 'student_id' => $pema->id, 'sent_by_guardian_id' => $deki->id]);

    $byId = collect((array) pcaGet('deki@example.com', pcaPath($school, $pema))->assertOk()->json('data'))->keyBy('id');
    expect($byId->get($claim->id))->toMatchArray(['status' => 'already_recorded', 'receipt_no' => $payment->receipt_no, 'payment_voided' => false, 'reject_reason' => 'The bank shows Nu. 1,400.'])
        ->and($byId->get($wasRecorded->id))->toMatchArray(['status' => 'rejected', 'receipt_no' => null, 'payment_voided' => false, 'reject_reason' => 'Already recorded'])
        ->and($byId->get($plain->id))->toMatchArray(['status' => 'rejected', 'receipt_no' => null, 'payment_voided' => false, 'reject_reason' => 'No such transfer on the statement.'])
        ->and(array_keys((array) $byId->get($claim->id)))->toBe(['id', 'amount', 'method', 'journal_number', 'paid_on', 'note', 'status', 'sent_at', 'receipt_no', 'payment_voided', 'reject_reason']);
});

it('refuses fees.claim.create to a student and to staff', function (): void {
    ['school' => $school, 'pema' => $pema] = pcaSchool();
    ActsInSchool::none();
    ActsInSchool::userWithRole($school, Role::Student, 'a.student@example.com');
    ActsInSchool::userWithRole($school, Role::Accountant, 'b.accountant@example.com');
    ActsInSchool::userWithRole($school, Role::Facilitator, 'c.facilitator@example.com');

    foreach (['a.student@example.com', 'b.accountant@example.com', 'c.facilitator@example.com'] as $email) {
        pcaPost($email, pcaPath($school, $pema))->assertForbidden();
        pcaGet($email, pcaPath($school, $pema))->assertForbidden();
    }
    inSchool($school, fn () => expect(FeePaymentClaim::query()->count())->toBe(0));
});
