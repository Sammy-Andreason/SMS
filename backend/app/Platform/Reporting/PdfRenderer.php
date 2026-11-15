<?php

declare(strict_types=1);

namespace App\Platform\Reporting;

use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Dompdf\Dompdf;
use Dompdf\Options;
use finfo;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use RuntimeException;

/**
 * The one PDF renderer of the system (ARCHITECTURE 8.5; fees design 8.2): a Blade view that extends
 * `reporting::pdf.layout`, rendered by dompdf to A4, returned as the PDF's bytes.
 *
 * Every PDF carries the school's name and logo, the title, the period, the time printed (the school's wall clock)
 * and who printed it: $data must give `title` and `period` (text, already translated); the renderer adds `school`,
 * `logo`, `printedAt` and `printedBy` for the layout. `printedBy` is the signed-in user's name unless $data names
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

    /** The logo types embedded. */
    private const array LOGO_TYPES = ['image/png', 'image/jpeg'];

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

        $html = view($view, [
            ...$data,
            'school' => $this->school->require()->name,
            'logo' => $this->logoDataUri(),
            'printedAt' => $this->clock->local($this->clock->now())->format(self::PRINTED_FORMAT),
            'printedBy' => $printedBy,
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

    /**
     * The school's logo (schools.logo_path, under the public directory) as a data URI, or null when it has none,
     * it is not a PNG or JPEG, or the path leads out of the public directory or off the server.
     */
    public function logoDataUri(): ?string
    {
        $path = $this->school->require()->logo_path;
        if ($path === null || $path === '' || str_contains($path, '://')) {
            return null;
        }

        $public = realpath(public_path());
        $file = realpath(public_path($path));
        if ($public === false || $file === false || ! str_starts_with($file, $public.DIRECTORY_SEPARATOR) || ! is_file($file)) {
            return null;
        }

        $bytes = file_get_contents($file);
        $mime = is_string($bytes) && $bytes !== '' ? (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) : false;

        return is_string($bytes) && in_array($mime, self::LOGO_TYPES, true) ? "data:{$mime};base64,".base64_encode($bytes) : null;
    }
}
