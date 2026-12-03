<?php

declare(strict_types=1);

namespace App\Platform\Reporting;

use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Tenancy\SchoolLogo;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use RuntimeException;

/**
 * The one PDF renderer of the system (ARCHITECTURE 8.5; fees design 8.2): a Blade view that extends
 * `reporting::pdf.layout`, rendered by dompdf to A4 (or the `paper` asked for, PAPERS), returned as the PDF's bytes.
 *
 * Every PDF carries the school's name and logo, the title, the period when it has one (a report always does,
 * ReportOutput; a receipt need not), the time printed (the school's wall clock) and who printed it: $data must give
 * `title` and may give `period` (text, already translated); the renderer adds `school`,
 * `logo` (SchoolLogo::dataUri) and `printed` ("Printed 10 Mar 2026, 14:30 by Karma Choden") for the layout. `printedBy` is the signed-in user's name unless $data names
 * one, as a queued job must (nobody is signed in to a worker). The layout repeats them in a footer on every page,
 * with the page number; a table's header row repeats on every page too.
 *
 * dompdf fetches nothing: remote files, PHP and JavaScript in the HTML are off, and the logo is read from the public
 * directory and embedded. Verified at build (A7): long tables repeat their header row, figures right-align, the logo
 * embeds; Dzongkha does not shape correctly (dompdf has no OpenType shaping for Tibetan stacks), so a Dzongkha
 * school name is not supported yet; see the A7 report.
 */
final readonly class PdfRenderer
{
    /** The paper sizes a PDF may ask for (`paper`); the first is the default. A receipt may be A5. */
    public const array PAPERS = ['a4', 'a5'];

    /** How the time printed is shown, in the school's time zone: 10 Mar 2026, 14:30. */
    public const string PRINTED_FORMAT = 'j M Y, H:i';

    public function __construct(private CurrentSchool $school, private SchoolClock $clock) {}

    /**
     * @param  view-string  $view
     * @param  array<string, mixed>  $data  the view's data: at least `title`; optionally `period`, `printedBy` (who
     *                                      printed it, over the signed-in user: a stored document names its
     *                                      recorder, so a copy a job renders reads the same), `paper` (PAPERS) and
     *                                      `landscape` (bool)
     *
     * @throws InvalidArgumentException without a title, or with a period or paper that is not one
     */
    public function render(string $view, array $data): string
    {
        $html = $this->html($view, $data);
        $paper = self::paper($data);

        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setDefaultPaperSize($paper);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper($paper, ($data['landscape'] ?? false) === true ? 'landscape' : 'portrait');
        $dompdf->render();

        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans') ?? throw new RuntimeException('dompdf has no DejaVu Sans.');
        $canvas->page_text($canvas->get_width() - 110, $canvas->get_height() - 28, __('reports.pdf.page'), $font, 7, [0.4, 0.4, 0.4]);

        return (string) $dompdf->output();
    }

    /**
     * The document as the HTML dompdf is given: its view with the frame's data (school, logo, the time printed and
     * who printed it), checked as render() checks it. A document shown as a web page (a receipt not stored yet) is
     * this, so the page and the PDF never differ in their frame.
     *
     * @param  view-string  $view
     * @param  array<string, mixed>  $data  as render()
     *
     * @throws InvalidArgumentException without a title, or with a period or paper that is not one
     */
    public function html(string $view, array $data): string
    {
        if (! is_string($data['title'] ?? null) || $data['title'] === '') {
            throw new InvalidArgumentException('A PDF needs its title.');
        }

        $period = $data['period'] ?? null;
        if ($period !== null && (! is_string($period) || $period === '')) {
            throw new InvalidArgumentException('A PDF\'s period, when given, is text.');
        }

        self::paper($data);

        $printedBy = $data['printedBy'] ?? null;
        if (! is_string($printedBy)) {
            $user = Auth::user();
            $printedBy = $user instanceof User ? $user->display_name : null;
        }

        $school = $this->school->require();
        $at = $this->clock->local($this->clock->now())->format(self::PRINTED_FORMAT);

        return view($view, [
            ...$data,
            'period' => $period,
            'school' => $school->name,
            'logo' => SchoolLogo::dataUri($school),
            'printed' => $printedBy === null ? __('reports.pdf.printed', ['at' => $at]) : __('reports.pdf.printed_by', ['at' => $at, 'name' => $printedBy]),
        ])->render();
    }

    /**
     * The paper $data asks for (PAPERS; the first by default).
     *
     * @param  array<string, mixed>  $data
     */
    private static function paper(array $data): string
    {
        $paper = $data['paper'] ?? self::PAPERS[0];
        if (! is_string($paper) || ! in_array($paper, self::PAPERS, true)) {
            throw new InvalidArgumentException('A PDF is printed on '.implode(' or ', self::PAPERS).', not ['.(is_string($paper) ? $paper : get_debug_type($paper)).'].');
        }

        return $paper;
    }
}
