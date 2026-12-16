<?php

declare(strict_types=1);

use App\Platform\Authorization\Role;
use App\Platform\Files\FileStore;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\Pdf;
use Tests\Support\RouteWalker;

afterEach(function (): void {
    ActsInSchool::none();
});

/** A stored PDF of $school, made in its context. */
function storedPdfIn(School $school, string $body = 'slip'): StoredFile
{
    return app(CurrentSchool::class)->run($school, fn (): StoredFile => app(FileStore::class)
        ->putGenerated(Pdf::bytes($body), 'fees', 'application/pdf', 'Bank slip.pdf'));
}

/** The link FileStore mints for $file, in $school's context. */
function downloadLink(School $school, StoredFile $file, int $minutes = 5): string
{
    return app(CurrentSchool::class)->run($school, fn (): string => app(FileStore::class)->temporaryUrl($file, $minutes));
}

it('serves a file as a download, never inline', function (): void {
    [$a] = twoSchools();
    $file = storedPdfIn($a);
    $url = downloadLink($a, $file);

    expect($url)->toContain("/s/{$a->slug}/files/{$file->id}")->toContain('signature=')->toContain('expires=');

    $response = http()->actingAs(ActsInSchool::userWithRole($a, Role::Accountant))->get($url);

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect((string) $response->headers->get('Content-Disposition'))->toStartWith('attachment;')->toContain('Bank slip.pdf')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->streamedContent())->toBe(Pdf::bytes('slip'));
});

it('opens a PDF or a picture in the browser through a link made to show it, and anything else still as a download (live test M6)', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::Accountant);
    $pdf = storedPdfIn($a);
    $sheet = app(CurrentSchool::class)->run($a, fn (): StoredFile => app(FileStore::class)->putGenerated('PK sheet', 'ledger', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Trial balance.xlsx'));
    $shown = fn (StoredFile $file): string => app(CurrentSchool::class)->run($a, fn (): string => app(FileStore::class)->temporaryUrl($file, inline: true));

    $response = http()->actingAs($user)->get($shown($pdf));
    $response->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect((string) $response->headers->get('Content-Disposition'))->toStartWith('inline;')->toContain('Bank slip.pdf');

    // Any other type is never shown: it still downloads.
    expect((string) http()->actingAs($user)->get($shown($sheet))->headers->get('Content-Disposition'))->toStartWith('attachment;');

    // The choice is part of the signature: a download link altered to show is refused.
    http()->actingAs($user)->get(downloadLink($a, $pdf).'&inline=1')->assertForbidden();
});

it('a file of another school is not found', function (): void {
    [$a, $b] = twoSchools();
    $theirs = storedPdfIn($b);
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);

    // A correctly signed link to B's file under A's prefix: the signature holds, the file is not A's.
    $url = RouteWalker::signedUrlFor('platform.files.download', ['school' => $a->slug, 'file' => $theirs->id]);
    http()->actingAs($user)->get($url)->assertNotFound();

    // The same answer as for a file that does not exist at all.
    $missing = RouteWalker::signedUrlFor('platform.files.download', ['school' => $a->slug, 'file' => '0190a5f0-0000-7000-8000-000000000000']);
    http()->actingAs($user)->get($missing)->assertNotFound();

    // B's own link, used by someone who is not staff of B, opens nothing either.
    http()->actingAs($user)->get(downloadLink($b, $theirs))->assertForbidden();
});

it('a download link expires', function (): void {
    [$a] = twoSchools();
    $file = storedPdfIn($a);
    $url = downloadLink($a, $file);
    $user = ActsInSchool::userWithRole($a, Role::Facilitator);

    http()->actingAs($user)->get($url)->assertOk();

    Carbon::setTestNow(now()->addMinutes(6));
    http()->actingAs($user)->get($url)->assertForbidden();
});

it('refuses an unsigned or altered link, and a parent', function (): void {
    [$a] = twoSchools();
    $file = storedPdfIn($a);
    $staff = ActsInSchool::userWithRole($a, Role::Librarian);
    $url = downloadLink($a, $file);

    http()->actingAs($staff)->get("/s/{$a->slug}/files/{$file->id}")->assertForbidden();
    // The signature is checked before the file is looked up (P50; Phase F review minor 10): an unsigned link to a file
    // id that does not exist is refused, not not found, so a guess learns nothing of which ids exist.
    http()->actingAs($staff)->get("/s/{$a->slug}/files/0190a5f0-0000-7000-8000-000000000000")->assertForbidden();
    http()->actingAs($staff)->get(str_replace('expires=', 'expires=9', $url))->assertForbidden();
    http()->actingAs(ActsInSchool::userWithRole($a, Role::Parent))->get($url)->assertForbidden();
});

it('downloads an upload under its stored type, whatever extension it came with', function (): void {
    [$a] = twoSchools();
    $file = app(CurrentSchool::class)->run($a, fn (): StoredFile => app(FileStore::class)
        ->putUpload(UploadedFile::fake()->createWithContent('x.html', "%PDF-1.4\n<html><script>alert(1)</script></html>\n%%EOF\n"), 'fees'));

    $response = http()->actingAs(ActsInSchool::userWithRole($a, Role::Accountant))->get(downloadLink($a, $file));

    $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $disposition = (string) $response->headers->get('Content-Disposition');
    expect($disposition)->toContain('filename=x.pdf');
    expect($disposition)->not->toContain('html');
});

it('gives a non-ASCII name in filename* with a plain ASCII fallback', function (): void {
    [$a] = twoSchools();
    $file = app(CurrentSchool::class)->run($a, fn (): StoredFile => app(FileStore::class)
        ->putGenerated(Pdf::bytes(), 'fees', 'application/pdf', 'Pemä Dechen — ཀ.pdf'));

    $disposition = (string) http()->actingAs(ActsInSchool::userWithRole($a, Role::Accountant))
        ->get(downloadLink($a, $file))->assertOk()->headers->get('Content-Disposition');

    expect($disposition)->toContain("filename*=utf-8''".rawurlencode('Pemä Dechen — ཀ.pdf'));
    preg_match('/filename="?([^";]+)"?;/', $disposition, $fallback);
    expect($fallback[1] ?? '')->toEndWith('.pdf')->toMatch('/^[\x20-\x7E]+$/');
});
