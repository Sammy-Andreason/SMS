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
}
