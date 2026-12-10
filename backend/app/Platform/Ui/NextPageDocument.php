<?php

declare(strict_types=1);

namespace App\Platform\Ui;

/**
 * A document a save made, opened in a new tab on the page the save goes to next (live re-test N4: Save and print on a
 * form opened from a bank statement line goes back to the Reconcile screen, and the voucher or receipt opens from
 * there, as the payment's own page opens it after a plain Save and print). The school layout opens `open` once, and
 * does nothing more when the browser blocks the tab; the flash shows `label`, linked to `link` (a page that stays,
 * where the document can be opened again), either way.
 */
final class NextPageDocument
{
    public const string KEY = 'ui.next_page_document';

    /**
     * @param  string|null  $open  what opens in the new tab (a PDF shown in the browser); null opens none
     * @param  string  $link  the document's own page
     * @param  string  $label  the link's words
     */
    public static function flash(?string $open, string $link, string $label): void
    {
        session()->flash(self::KEY, ['open' => $open, 'link' => $link, 'label' => $label]);
    }

    /** @return array{open: string|null, link: string, label: string}|null the document flashed for this page, if any */
    public static function current(): ?array
    {
        $document = session(self::KEY);
        if (! is_array($document) || ! is_string($document['link'] ?? null) || ! is_string($document['label'] ?? null)) {
            return null;
        }

        return ['open' => is_string($document['open'] ?? null) ? $document['open'] : null, 'link' => $document['link'], 'label' => $document['label']];
    }
}
