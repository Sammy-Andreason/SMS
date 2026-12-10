<?php

declare(strict_types=1);

namespace App\Platform\Ui;

/**
 * A document a save made, offered on the page the save goes to next (live re-test N4, N7: a save on a form opened from
 * a bank statement line goes back to the Reconcile screen, and the voucher or receipt is printed from there). The flash
 * shows `label` as a button beside the status message, a link that opens `url` in a new tab when clicked. Nothing opens
 * by itself: a browser blocks a tab opened as a page loads, and lets the person's own click open one.
 */
final class NextPageDocument
{
    public const string KEY = 'ui.next_page_document';

    /**
     * @param  string  $url  what the button opens in a new tab (the PDF itself, or the document's page when there is none yet)
     * @param  string  $label  the button's words
     */
    public static function flash(string $url, string $label): void
    {
        session()->flash(self::KEY, ['url' => $url, 'label' => $label]);
    }

    /** @return array{url: string, label: string}|null the document flashed for this page, if any */
    public static function current(): ?array
    {
        $document = session(self::KEY);
        if (! is_array($document) || ! is_string($document['url'] ?? null) || ! is_string($document['label'] ?? null)) {
            return null;
        }

        return ['url' => $document['url'], 'label' => $document['label']];
    }
}
