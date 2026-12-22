<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ApproveDepositRelease;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Actions\RecordOpeningCredit;
use App\Modules\Fees\Actions\RenderReceipt;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Queries\ChildFees;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Authorization\Role;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ActsInSchool;
use Tests\Support\DepositReleases;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;

/*
 * The parent app's fees (F3; P7 to P9): a child's figures and dues, their payments, and a receipt by a short-lived
 * signed link. A child who is not the caller's current child is a 404; a receipt naming another family's child, or
 * of a voided payment, is refused.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * School A (FeePayments::school) with Pema and her brother Karma in V-A, charged March to November, and Dawa in V-A of
 * another family. Deki is the parent of both Pema and Karma; Sonam of Pema only; Kinley of Dawa; Tandin of Dawa, and
 * once of Pema (the link ended). School B has a child of its own, Yeshi, whose parent is Ugyen; its fees are off.
 *
 * @return array{a: School, b: School, accountant: User, pema: Student, karma: Student, dawa: Student, yeshi: Student}
 */
function cfaSchool(): array
{
    ['school' => $a, 'accountant' => $accountant, 'section' => $section, 'pema' => $pemaEnrolment] = FeePayments::school();
    FeeDues::generate($pemaEnrolment, '2026-11-01');
    $karmaEnrolment = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karmaEnrolment, '2026-11-01');
    $dawaEnrolment = FeeEnrolments::enrol($section, 'Dawa');

    $pema = Student::query()->findOrFail($pemaEnrolment->student_id);
    $karma = Student::query()->findOrFail($karmaEnrolment->student_id);
    $dawa = Student::query()->findOrFail($dawaEnrolment->student_id);
    cfaParent('deki@example.com', [$pema, $karma]);
    cfaParent('sonam@example.com', [$pema]);
    cfaParent('kinley@example.com', [$dawa]);
    $tandin = cfaParent('tandin@example.com', [$dawa, $pema]);
    GuardianStudent::query()->where('guardian_id', $tandin->id)->where('student_id', $pema->id)
        ->update(['ended_at' => now(), 'ended_by_user_id' => $accountant->id, 'end_reason' => 'Moved away']);

    $b = School::query()->whereKeyNot($a->id)->firstOrFail();
    $yeshi = app(CurrentSchool::class)->run($b, function (): Student {
        $yeshi = Student::factory()->create(['first_name' => 'Yeshi', 'last_name' => 'Wangmo']);
        cfaParent('ugyen@example.com', [$yeshi]);

        return $yeshi;
    });
    ActsInSchool::signedIn($a, $accountant);

    return ['a' => $a, 'b' => $b, 'accountant' => $accountant, 'pema' => $pema, 'karma' => $karma, 'dawa' => $dawa, 'yeshi' => $yeshi];
}

/**
 * A guardian with $email, linked now to each of $children, in the current school.
 *
 * @param  list<Student>  $children
 */
function cfaParent(string $email, array $children): Guardian
{
    $guardian = Guardian::factory()->create(['name' => ucfirst(strstr($email, '@', true) ?: $email).' Dorji', 'email' => $email]);
    foreach ($children as $child) {
        $primary = ! GuardianStudent::query()->where('student_id', $child->id)->where('is_primary', true)->exists();
        GuardianStudent::factory()->create(['guardian_id' => $guardian->id, 'student_id' => $child->id, 'is_primary' => $primary]);
    }

    return $guardian;
}

/**
 * A GET as the person with $email (signed in to the app), outside any school, as the app calls it.
 *
 * @return TestResponse<Response>
 */
function cfaGet(string $email, string $path): TestResponse
{
    ActsInSchool::none();
    Auth::forgetGuards();
    $user = app(IdentityBinder::class)->onVerified(Identifier::parse($email) ?? throw new LogicException("Not an email: {$email}"));
    Sanctum::actingAs($user);

    return http()->getJson($path);
}

function cfaPath(School $school, Student $student, string $rest = ''): string
{
    return "/api/v1/schools/{$school->id}/children/{$student->id}/fees{$rest}";
}

/** Signs the accountant in again in $school, for the Actions. */
function cfaBack(School $school, User $accountant): void
{
    Auth::forgetGuards();
    ActsInSchool::signedIn($school, $accountant);
}

it('answers the figures and dues for a parent\'s own child', function (): void {
    ['a' => $a, 'pema' => $pema] = cfaSchool();
    FeePayments::record([[$pema->id, 20_000]], on: '2026-11-12', ref: 'MB-4001');
    $tuition = FeeDues::head('TUI')->name;

    $response = cfaGet('sonam@example.com', cfaPath($a, $pema))->assertOk();

    expect($response->json('summary'))->toBe(['owed' => '106000.00', 'overdue' => '106000.00', 'paid' => '20000.00', 'advance' => '0.00'])
        ->and($response->json('dues'))->toHaveCount(9)
        ->and($response->json('dues.0'))->toMatchArray(['amount' => '14000.00', 'paid' => '14000.00', 'owed' => '0.00', 'due_on' => '2026-03-10', 'status' => 'paid', 'head' => $tuition])
        ->and($response->json('dues.1'))->toMatchArray(['paid' => '6000.00', 'owed' => '8000.00', 'status' => 'overdue'])
        ->and(array_keys((array) $response->json('dues.0')))->toBe(['charge_id', 'description', 'head', 'amount', 'paid', 'owed', 'due_on', 'status', 'discount'])
        ->and($response->json('dues.0.discount'))->toBeNull();
});

it('answers 404 for a child of another family, a child whose link ended, and another school\'s child', function (): void {
    ['a' => $a, 'pema' => $pema, 'yeshi' => $yeshi] = cfaSchool();
    $payment = FeePayments::record([[$pema->id, 14_000]], on: '2026-11-12', ref: 'MB-4002');

    foreach (['', '/payments', "/payments/{$payment->id}/receipt"] as $rest) {
        cfaGet('kinley@example.com', cfaPath($a, $pema, $rest))->assertNotFound()->assertJsonPath('code', 'resource.not_found');
        cfaGet('tandin@example.com', cfaPath($a, $pema, $rest))->assertNotFound()->assertJsonPath('code', 'resource.not_found');
        cfaGet('sonam@example.com', cfaPath($a, $yeshi, $rest))->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    }
    // The same parent reaches their own child, so the 404s are the child's, not the route's.
    cfaGet('sonam@example.com', cfaPath($a, $pema))->assertOk();
    cfaGet('kinley@example.com', cfaPath($a, $pema, '/payments/'.$payment->id.'/receipt'))->assertNotFound();
});

it('lists payments newest first, voided ones marked, opening credits left out', function (): void {
    ['a' => $a, 'accountant' => $accountant, 'pema' => $pema] = cfaSchool();
    app(RecordOpeningCredit::class)->handle($pema->id, Money::ngultrum(1_000));
    $first = FeePayments::record([[$pema->id, 14_000]], on: '2026-11-10', ref: 'MB-4003');
    $cash = FeePayments::record([[$pema->id, 2_000]], on: '2026-11-11', method: PaymentMethod::Cash, ref: null);
    $voided = FeePayments::record([[$pema->id, 3_000]], on: '2026-11-12', ref: 'MB-4004');
    $principal = FeeConcessions::userWith($a, Role::Principal);
    ActsInSchool::signedIn($a, $principal);
    app(VoidPayment::class)->handle($voided, 'Entered twice');
    cfaBack($a, $accountant);

    $response = cfaGet('sonam@example.com', cfaPath($a, $pema, '/payments'))->assertOk();

    expect($response->json('data.*.payment_id'))->toBe([$voided->id, $cash->id, $first->id])
        ->and($response->json('meta.next_cursor'))->toBeNull()
        ->and($response->json('data.0'))->toBe([
            'payment_id' => $voided->id, 'receipt_no' => $voided->receipt_no, 'received_on' => '2026-11-12', 'method' => 'mbob',
            'journal_number' => 'MB-4004', 'amount' => '3000.00', 'payment_amount' => '3000.00',
            'covers_other_children' => false, 'voided' => true, 'receipt_available' => false,
        ])
        ->and($response->json('data.1'))->toMatchArray(['method' => 'cash', 'journal_number' => null, 'voided' => false, 'receipt_available' => true])
        ->and($response->json('data.2'))->toMatchArray(['journal_number' => 'MB-4003', 'amount' => '14000.00', 'receipt_available' => true]);

    // A page of one moves to the older ones.
    $page = cfaGet('sonam@example.com', cfaPath($a, $pema, '/payments?limit=2'))->assertOk();
    $next = $page->json('meta.next_cursor');
    expect($page->json('data.*.payment_id'))->toBe([$voided->id, $cash->id])
        ->and(cfaGet('sonam@example.com', cfaPath($a, $pema, '/payments?limit=2&cursor='.(is_string($next) ? $next : '')))->json('data.*.payment_id'))->toBe([$first->id]);
});

it('leaves out a payment made from the security deposit, as an opening credit, and answers its receipt as not found (ruling C-16)', function (): void {
    ['a' => $a, 'accountant' => $accountant, 'pema' => $pema] = cfaSchool();
    $paid = FeePayments::record([[$pema->id, 14_000]], on: '2026-11-10', ref: 'MB-4031');
    app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $pema->id, Money::ngultrum(12_500), CarbonImmutable::parse('2026-03-12'), PaymentMethod::BankTransfer, FeePayments::account(), 'BT-5031'));
    $release = DepositReleases::ask($pema->id, 10_500, 0, 2_000);
    $release = FeeConcessions::decideAs($a, FeeConcessions::userWith($a, Role::Principal), $accountant, fn (): FeeDepositRelease => app(ApproveDepositRelease::class)->handle($release));
    $fromDeposit = FeePayment::query()->findOrFail($release->fee_payment_id);
    expect($fromDeposit->method)->toBe(PaymentMethod::Deposit);

    $response = cfaGet('sonam@example.com', cfaPath($a, $pema, '/payments'))->assertOk();
    expect($response->json('data.*.payment_id'))->toBe([$paid->id]);

    // A standing payment is never answered as voided: it has no receipt, so it is not found under the child.
    cfaGet('sonam@example.com', cfaPath($a, $pema, "/payments/{$fromDeposit->id}/receipt"))
        ->assertNotFound()->assertJsonPath('code', 'resource.not_found');
});

it('gives a signed receipt link that opens the PDF without a token', function (): void {
    ['a' => $a, 'pema' => $pema] = cfaSchool();
    $payment = FeePayments::record([[$pema->id, 14_000]], on: '2026-11-12', ref: 'MB-4005');
    $file = app(RenderReceipt::class)->store($payment);

    $response = cfaGet('sonam@example.com', cfaPath($a, $pema, "/payments/{$payment->id}/receipt"))->assertOk();
    $url = $response->json('url');

    expect($url)->toBeString()->toContain('/api/v1/files/'.$a->id.'/'.$file?->id)
        ->and($response->json('expires_at'))->toBe(now()->addMinutes(5)->toIso8601String())
        ->and(array_keys((array) $response->json()))->toBe(['url', 'expires_at']);

    // No token, no session: the signature is the authority.
    ActsInSchool::none();
    Auth::forgetGuards();
    $pdf = http()->get(is_string($url) ? $url : '')->assertOk();
    expect($pdf->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($pdf->streamedContent())->toStartWith('%PDF-');

    // Five minutes on, it is spent.
    Carbon::setTestNow('2026-11-15 10:06:00');
    http()->get(is_string($url) ? $url : '')->assertForbidden();
});

it('refuses the receipt of a voided payment with fees.receipt_voided', function (): void {
    ['a' => $a, 'accountant' => $accountant, 'pema' => $pema] = cfaSchool();
    $payment = FeePayments::record([[$pema->id, 14_000]], on: '2026-11-12', ref: 'MB-4006');
    app(RenderReceipt::class)->store($payment);
    ActsInSchool::signedIn($a, FeeConcessions::userWith($a, Role::Principal));
    app(VoidPayment::class)->handle($payment, 'The transfer was for another school');
    cfaBack($a, $accountant);

    cfaGet('sonam@example.com', cfaPath($a, $pema, "/payments/{$payment->id}/receipt"))
        ->assertStatus(409)->assertJsonPath('code', 'fees.receipt_voided');
});

it('refuses a receipt naming a child the parent is not linked to, and gives it to the parent of both', function (): void {
    ['a' => $a, 'accountant' => $accountant, 'pema' => $pema, 'karma' => $karma] = cfaSchool();
    // One transfer for both children.
    $shared = FeePayments::record([[$pema->id, 14_000], [$karma->id, 10_000]], on: '2026-11-12', ref: 'MB-4007');

    // Sonam is not Karma's parent: the whole payment would show Karma's part, so she is given her child's (P107).
    $sonam = cfaGet('sonam@example.com', cfaPath($a, $pema, '/payments'))->assertOk();
    expect($sonam->json('data.0'))->toMatchArray([
        'payment_id' => $shared->id, 'amount' => '14000.00', 'payment_amount' => '14000.00', 'covers_other_children' => true, 'receipt_available' => false,
    ]);
    cfaGet('sonam@example.com', cfaPath($a, $pema, "/payments/{$shared->id}/receipt"))
        ->assertStatus(409)->assertJsonPath('code', 'fees.receipt_shared');

    // Deki is the parent of both: the line still covers another child, and the receipt is hers.
    $deki = cfaGet('deki@example.com', cfaPath($a, $karma, '/payments'))->assertOk();
    expect($deki->json('data.0'))->toMatchArray(['amount' => '10000.00', 'payment_amount' => '24000.00', 'covers_other_children' => true, 'receipt_available' => true]);
    cfaGet('deki@example.com', cfaPath($a, $pema, "/payments/{$shared->id}/receipt"))->assertOk()->assertJsonStructure(['url', 'expires_at']);

    // A payment with no line for the child is not found under that child, even for the parent of both.
    cfaBack($a, $accountant);
    $karmaOnly = FeePayments::record([[$karma->id, 1_000]], on: '2026-11-13', ref: 'MB-4008');
    cfaGet('deki@example.com', cfaPath($a, $pema, "/payments/{$karmaOnly->id}/receipt"))->assertNotFound()->assertJsonPath('code', 'resource.not_found');
});

it('refuses a receipt naming a child whose link to the parent has ended', function (): void {
    // P9's other case (review minor 7): Tandin was Pema's parent too, but that link ended; Dawa's is current.
    ['a' => $a, 'pema' => $pema, 'dawa' => $dawa] = cfaSchool();
    $shared = FeePayments::record([[$dawa->id, 4_000], [$pema->id, 14_000]], on: '2026-11-12', ref: 'MB-4010');

    $tandin = cfaGet('tandin@example.com', cfaPath($a, $dawa, '/payments'))->assertOk();
    expect($tandin->json('data.0'))->toMatchArray([
        'payment_id' => $shared->id, 'amount' => '4000.00', 'payment_amount' => '4000.00', 'covers_other_children' => true, 'receipt_available' => false,
    ]);
    cfaGet('tandin@example.com', cfaPath($a, $dawa, "/payments/{$shared->id}/receipt"))
        ->assertStatus(409)->assertJsonPath('code', 'fees.receipt_shared');
});

it('renders and stores a receipt that was not stored yet, then links it', function (): void {
    ['a' => $a, 'pema' => $pema] = cfaSchool();
    $payment = FeePayments::record([[$pema->id, 14_000]], on: '2026-11-12', ref: 'MB-4009');
    expect($payment->refresh()->receipt_file_id)->toBeNull();

    $url = cfaGet('sonam@example.com', cfaPath($a, $pema, "/payments/{$payment->id}/receipt"))->assertOk()->json('url');

    $stored = app(CurrentSchool::class)->run($a, fn (): ?string => FeePayment::query()->findOrFail($payment->id)->receipt_file_id);
    expect($stored)->toBeString()
        ->and($url)->toContain("/api/v1/files/{$a->id}/{$stored}");

    // Asked again, the same file.
    expect(cfaGet('sonam@example.com', cfaPath($a, $pema, "/payments/{$payment->id}/receipt"))->json('url'))->toContain("/{$stored}?")
        ->and(app(CurrentSchool::class)->run($a, fn (): int => StoredFile::query()->count()))->toBe(1);
});

it('answers 503 fees.receipt_not_ready when the receipt cannot be stored now', function (): void {
    ['a' => $a, 'pema' => $pema] = cfaSchool();
    $payment = FeePayments::record([[$pema->id, 14_000]], on: '2026-11-12', ref: 'MB-4010');
    config(['filesystems.disks.cfa_broken' => ['driver' => 'local', 'root' => '/dev/null/nowhere', 'throw' => false], 'files.disk' => 'cfa_broken']);

    cfaGet('sonam@example.com', cfaPath($a, $pema, "/payments/{$payment->id}/receipt"))
        ->assertStatus(503)->assertJsonPath('code', 'fees.receipt_not_ready');
    expect(inSchool($a, fn (): ?string => FeePayment::query()->findOrFail($payment->id)->receipt_file_id))->toBeNull();
});

it('refuses the routes while fees are switched off and to a facilitator', function (): void {
    ['a' => $a, 'b' => $b, 'pema' => $pema, 'yeshi' => $yeshi] = cfaSchool();
    $payment = FeePayments::record([[$pema->id, 14_000]], on: '2026-11-12', ref: 'MB-4011');
    $facilitator = ActsInSchool::userWithRole($a, Role::Facilitator, 'dawa.facilitator@example.com');
    expect($facilitator)->toBeInstanceOf(User::class);

    foreach (['', '/payments', "/payments/{$payment->id}/receipt"] as $rest) {
        // School B never switched fees on: its parent's own child is not found there.
        cfaGet('ugyen@example.com', cfaPath($b, $yeshi, $rest))->assertNotFound();
        cfaGet('dawa.facilitator@example.com', cfaPath($a, $pema, $rest))->assertForbidden();
    }
});

it('lists every charge still owed, to the last chhetrum, when no academic year is current', function (): void {
    ['pema' => $pema] = cfaSchool();
    // March paid but for one chhetrum; then the year is closed and none is current.
    FeePayments::record([new PaymentLineInput($pema->id, Money::parse('13999.99'))], on: '2026-11-12', ref: 'MB-4011');
    AcademicYear::query()->update(['status' => AcademicYearStatus::Closed->value]);
    $today = CarbonImmutable::parse('2026-11-15');

    $dues = ChildFees::dues($pema, $today);
    expect($dues[0]['due_on']->toDateString())->toBe('2026-03-10')
        ->and($dues[0]['owed']->formatPlain())->toBe('0.01')
        ->and(array_filter($dues, fn (array $due): bool => ! $due['owed']->isPositive()))->toBe([])
        // The dues given are the ones summed: none given, nothing owed.
        ->and(ChildFees::summary($pema, $today, [])['owed']->formatPlain())->toBe('0.00')
        ->and(ChildFees::summary($pema, $today)['owed']->formatPlain())->not->toBe('0.00');
});
