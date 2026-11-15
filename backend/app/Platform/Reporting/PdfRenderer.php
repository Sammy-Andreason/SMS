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
 * `reporting::pdf.layout`, rendered by dompdf to A4, returned as the PDF's bytes.
 *
 * Every PDF carries the school's name and logo, the title, the period, the time printed (the school's wall clock)
 * and who printed it: $data must give `title` and `period` (text, already translated); the renderer adds `school`,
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
    /** How the time printed is shown, in the school's time zone: 10 Mar 2026, 14:30. */
    public const string PRINTED_FORMAT = 'j M Y, H:i';

    public function __construct(private CurrentSchool $school, private SchoolClock $clock) {}

    /**
     * @param  view-string  $view
     * @param  array<string, mixed>  $data  the view's data: at least `title` and `period`; optionally `printedBy`
     *                                      and `landscape` (bool)
     *
     * @throws InvalidArgumentException without a title or a period
     */
    public function render(string $view, array $data): string
    {
        foreach (['title', 'period'] as $required) {
            if (! is_string($data[$required] ?? null) || $data[$required] === '') {
                throw new InvalidArgumentException("A PDF needs its {$required}.");
            }
        }

        $printedBy = $data['printedBy'] ?? null;
        if (! is_string($printedBy)) {
            $user = Auth::user();
            $printedBy = $user instanceof User ? $user->display_name : null;
        }

        $school = $this->school->require();
        $at = $this->clock->local($this->clock->now())->format(self::PRINTED_FORMAT);

        $html = view($view, [
            ...$data,
            'school' => $school->name,
            'logo' => SchoolLogo::dataUri($school),
            'printed' => $printedBy === null ? __('reports.pdf.printed', ['at' => $at]) : __('reports.pdf.printed_by', ['at' => $at, 'name' => $printedBy]),
        ])->render();

        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setDefaultPaperSize('a4');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('a4', ($data['landscape'] ?? false) === true ? 'landscape' : 'portrait');
        $dompdf->render();

        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans') ?? throw new RuntimeException('dompdf has no DejaVu Sans.');
        $canvas->page_text($canvas->get_width() - 110, $canvas->get_height() - 28, __('reports.pdf.page'), $font, 7, [0.4, 0.4, 0.4]);

        return (string) $dompdf->output();
    }
}
