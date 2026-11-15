<?php

declare(strict_types=1);

use App\Platform\Authorization\Role;
use App\Platform\Reporting\PdfRenderer;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportOutput;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolLogo;
use Illuminate\Support\Carbon;
use Smalot\PdfParser\Parser;
use Tests\Fixtures\Reports\FixtureReport;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;

beforeEach(function (): void {
    Fixtures::enable();
});

afterEach(function (): void {
    ActsInSchool::none();
    Carbon::setTestNow();
});

/**
 * Each page's text.
 *
 * @return list<string>
 */
function pdfPages(string $bytes): array
{
    return array_values(array_map(fn ($page): string => $page->getText(), (new Parser)->parseContent($bytes)->getPages()));
}

/**
 * The first page's size in whole points, [width, height].
 *
 * @return array{int, int}
 */
function pdfMediaBox(string $bytes): array
{
    preg_match('/\/MediaBox\s*\[\s*([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)\s*\]/', $bytes, $box);

    return [(int) round((float) ($box[3] ?? 0)), (int) round((float) ($box[4] ?? 0))];
}

it('renders a PDF with a repeated table header', function (): void {
    ActsInSchool::as(School::factory()->create());
    $report = app(ReportRegistry::class)->get(FixtureReport::KEY);

    $bytes = app(ReportOutput::class)->bytes($report, ['count' => 150], ReportFormat::Pdf, 'Pema Wangmo');

    expect($bytes)->toStartWith('%PDF-');
    $pages = pdfPages($bytes);
    expect(count($pages))->toBeGreaterThanOrEqual(3);
    foreach ($pages as $text) {
        // The column headers on every page, not only the first.
        expect($text)->toContain('fixture.report.name')->toContain('fixture.report.amount');
    }
    // Every row once, the last on the last page, amounts as the kit shows them.
    $all = implode("\n", $pages);
    expect(substr_count($all, 'Student 150'))->toBe(1)
        ->and(end($pages))->toContain('Student 150')
        ->and($all)->toContain('Nu. 14,000.50')->toContain('Nu. 2,100,075.00');
});

it('prints the school name, the period and who printed it', function (): void {
    $school = ActsInSchool::as(School::factory()->create(['name' => 'Yangchen Lower Secondary School', 'timezone' => 'Asia/Thimphu']));
    $user = ActsInSchool::userWithRole($school, Role::Accountant);
    $user->forceFill(['display_name' => 'Karma Choden'])->save();
    ActsInSchool::signedIn($school, $user);
    // 08:30 UTC is 14:30 in Thimphu.
    Carbon::setTestNow(Carbon::parse('2026-03-10 08:30:00', 'UTC'));
    $report = app(ReportRegistry::class)->get(FixtureReport::KEY);

    $pages = pdfPages(app(ReportOutput::class)->bytes($report, ['count' => 2], ReportFormat::Pdf));

    expect($pages[0])->toContain('Yangchen Lower Secondary School')
        ->toContain('fixture.report.title')
        ->toContain('March 2026')
        ->toContain('10 Mar 2026, 14:30')
        ->toContain('Karma Choden');

    // A job has nobody signed in: the caller names who printed it.
    $direct = pdfPages(app(PdfRenderer::class)->render('reporting::pdf.table', [
        'title' => 'A title',
        'period' => 'Term 1',
        'printedBy' => 'Dorji Wangdi',
        'headers' => [],
        'rows' => [],
    ]));
    expect($direct[0])->toContain('A title')->toContain('Term 1')->toContain('Dorji Wangdi')->toContain('Yangchen Lower Secondary School');
});

it('refuses a PDF without a title, and a report without a period', function (): void {
    ActsInSchool::as(School::factory()->create());

    expect(fn () => app(PdfRenderer::class)->render('reporting::pdf.table', ['period' => 'Term 1', 'headers' => [], 'rows' => []]))
        ->toThrow(InvalidArgumentException::class, 'A PDF needs its title.')
        // A period, when given, is text.
        ->and(fn () => app(PdfRenderer::class)->render('reporting::pdf.table', ['title' => 'x', 'period' => '', 'headers' => [], 'rows' => []]))
        ->toThrow(InvalidArgumentException::class, 'A PDF\'s period, when given, is text.')
        ->and(fn () => app(PdfRenderer::class)->render('reporting::pdf.table', ['title' => 'x', 'paper' => 'letter', 'headers' => [], 'rows' => []]))
        ->toThrow(InvalidArgumentException::class, 'A PDF is printed on a4 or a5, not [letter].');

    // A report always prints its period.
    $report = new class extends FixtureReport
    {
        public function period(array $params): string
        {
            return '';
        }
    };
    expect(fn () => app(ReportOutput::class)->bytes($report, [], ReportFormat::Pdf))->toThrow(InvalidArgumentException::class, 'A report needs its period.');
});

it('prints a document with no period on the paper it asks for, by the person it names', function (): void {
    $school = ActsInSchool::as(School::factory()->create(['name' => 'Yangchen Lower Secondary School']));
    // Someone is signed in (a request), yet the stored copy names the person given (the recorder), so a copy a
    // retry job renders reads the same.
    $user = ActsInSchool::userWithRole($school, Role::Accountant);
    $user->forceFill(['display_name' => 'Karma Choden'])->save();
    ActsInSchool::signedIn($school, $user);

    $bytes = app(PdfRenderer::class)->render('reporting::pdf.table', [
        'title' => 'Receipt', 'paper' => 'a5', 'printedBy' => 'Dorji Wangdi', 'headers' => [], 'rows' => [],
    ]);
    $document = (new Parser)->parseContent($bytes);
    $text = $document->getPages()[0]->getText();

    expect($text)->toContain('Receipt')->toContain('Dorji Wangdi');
    expect($text)->not->toContain('Karma Choden');
    expect($text)->not->toContain(__('reports.pdf.period', ['period' => '']));
    // A5 portrait: 148 x 210 mm, in points.
    expect(pdfMediaBox($bytes))->toBe([420, 595]);

    expect(pdfMediaBox(app(PdfRenderer::class)->render('reporting::pdf.table', ['title' => 'Report', 'period' => 'Term 1', 'headers' => [], 'rows' => []])))->toBe([595, 842]);
});

it('embeds the school logo from the public directory and never fetches a remote one', function (): void {
    $dir = public_path('images');
    $logo = 'images/test-logo-'.bin2hex(random_bytes(4)).'.png';
    $image = imagecreatetruecolor(20, 20);
    imagepng($image, public_path($logo));

    try {
        expect(SchoolLogo::dataUri(School::factory()->make(['logo_path' => $logo])))->toStartWith('data:image/png;base64,')
            ->and(SchoolLogo::url(School::factory()->make(['logo_path' => $logo])))->toBe(asset($logo))
            ->and(SchoolLogo::dataUri(School::factory()->make(['logo_path' => '../.env'])))->toBeNull()
            ->and(SchoolLogo::url(School::factory()->make(['logo_path' => '../.env'])))->toBeNull()
            ->and(SchoolLogo::dataUri(School::factory()->make(['logo_path' => 'https://example.com/logo.png'])))->toBeNull()
            ->and(SchoolLogo::url(School::factory()->make(['logo_path' => 'images/missing.png'])))->toBeNull();
    } finally {
        @unlink(public_path($logo));
    }
    expect(is_dir($dir))->toBeTrue();
});
