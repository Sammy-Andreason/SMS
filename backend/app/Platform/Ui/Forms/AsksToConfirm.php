<?php

declare(strict_types=1);

namespace App\Platform\Ui\Forms;

use Livewire\Attributes\Locked;

/**
 * A screen's confirm dialog (the kit's `ui::confirm-dialog`), for a screen that is not a kit table (whose row actions
 * have their own): which question is open, about what (a row's id, or nothing), and the reason typed. The screen's
 * own ask methods open it (ask(), after their permission check), the dialog's Cancel and Escape close it
 * (stopAsking(), its `cancel`), and its confirm method reads what it was opened about (asked()), so a confirm sent
 * without the dialog open does nothing. The question and its subject are `#[Locked]`: the browser cannot point an
 * open dialog at another row.
 */
trait AsksToConfirm
{
    /** The question the dialog is open for, '' while it is closed. */
    #[Locked]
    public string $asking = '';

    /** What the open question is about: a row's id, or ''. */
    #[Locked]
    public string $askingAbout = '';

    /** The reason typed in the dialog (the kit's confirm dialog binds `reason`). */
    public string $reason = '';

    /** Closes the dialog, its reason and its errors cleared (the dialog's Cancel). */
    public function stopAsking(): void
    {
        $this->asking = '';
        $this->askingAbout = '';
        $this->reason = '';
        $this->resetErrorBag();
    }

    /**
     * Closes the dialog as stopAsking() does but keeps the errors: a refusal that is not the dialog's to show (it
     * shows above the page) stays after the dialog closes.
     */
    public function closeKeepingErrors(): void
    {
        $errors = $this->getErrorBag();
        $this->stopAsking();
        $this->setErrorBag($errors);
    }

    /** Opens the dialog for $question about $about, with an empty reason, its own fields seeded (seedAsking()). */
    protected function ask(string $question, string $about = ''): void
    {
        $this->stopAsking();
        $this->asking = $question;
        $this->askingAbout = $about;
        $this->seedAsking($question);
    }

    /** A screen's own fields of $question's dialog, set as it opens (a form id, a default amount); none by default. */
    protected function seedAsking(string $question): void {}

    /** What the dialog is open about when it is open for $question; null when it is not. */
    protected function asked(string $question): ?string
    {
        return $this->asking === $question ? $this->askingAbout : null;
    }
}
