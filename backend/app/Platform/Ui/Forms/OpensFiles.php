<?php

declare(strict_types=1);

namespace App\Platform\Ui\Forms;

use App\Platform\Files\FileStore;
use App\Platform\Files\Models\StoredFile;

/**
 * Opens a stored file from a page (a bill's photo, a voucher's receipt, a stored voucher): the browser is sent to a
 * link signed now for a few minutes (FileStore::temporaryUrl(), which refuses another school's file). Who may open it
 * is the page's to ask first.
 */
trait OpensFiles
{
    protected function openFile(StoredFile $file): void
    {
        $this->redirect(app(FileStore::class)->temporaryUrl($file));
    }

    /**
     * Opens a PDF or a picture in a new browser tab, shown rather than saved (live test M6): the school layout opens
     * the link `ui-open-tab` carries, or goes to it in this tab when the browser blocks a new one.
     */
    protected function openFileInTab(StoredFile $file): void
    {
        $this->dispatch('ui-open-tab', url: app(FileStore::class)->temporaryUrl($file, inline: true));
    }
}
