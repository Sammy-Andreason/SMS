<?php

declare(strict_types=1);

namespace App\Platform\Ui\Forms;

/**
 * A document page's Void (phase E fix wave, the kit's void dialog): Void opens the kit's confirm dialog with a reason
 * (`ui::void-dialog`), and its confirm runs the page's void Action with the reason typed. The page says who may open it
 * (mayAskVoid(), after its own permission check), runs the Action (voidWith(), returning the message shown once it is
 * through) and names where the Action's refusals go (voidFields()). A refusal of the reason keeps the dialog open
 * under it; any other closes the dialog and shows above the page (closeKeepingErrors()). The Action checks again who
 * may void, so the page's question is only what it offers.
 *
 * A list that voids its rows (Banking's transfers and adjustments) opens the dialog about one row instead
 * (askVoidOf(), asking mayAskVoidOf() for that row; its voidWith() reads the row from asked('void')), and refuses the
 * plain askVoid() by answering mayAskVoid() with false.
 *
 * Needs HandlesFieldErrors on the same component.
 */
trait VoidsFromDialog
{
    use AsksToConfirm;

    /** The page's own permission check, run before either step. */
    abstract protected function requireVoidPage(): void;

    /** Runs the void Action with $reason; the message to show once it went through. */
    abstract protected function voidWith(string $reason): string;

    /** Whether Void may be opened now (the Action's allows(), as the page offers it); every one by default. */
    protected function mayAskVoid(): bool
    {
        return true;
    }

    /** Whether Void may be opened now about the row $about of a list; none by default (a page voids itself). */
    protected function mayAskVoidOf(string $about): bool
    {
        return false;
    }

    /**
     * Where the Action's refusals go: Action field => screen field (`formError` shows above the page).
     *
     * @return array<string, string>
     */
    protected function voidFields(): array
    {
        return [];
    }

    /** Opens the Void dialog, for one who may void the document now. */
    public function askVoid(): void
    {
        $this->requireVoidPage();
        abort_unless($this->mayAskVoid(), 403);
        $this->ask('void');
    }

    /** Opens the Void dialog about the row $about of a list, for one who may void it now. */
    public function askVoidOf(string $about): void
    {
        $this->requireVoidPage();
        abort_unless($about !== '' && $this->mayAskVoidOf($about), 403);
        $this->ask('void', $about);
    }

    /** The dialog's confirm: the void Action with the reason typed, only while the dialog is open. */
    public function void(): void
    {
        $this->requireVoidPage();
        if ($this->asked('void') === null) {
            return;
        }

        $done = $this->handleFieldErrors(fn (): string => $this->voidWith($this->reason), fields: $this->voidFields());
        if ($done !== null) {
            $this->stopAsking();
            session()->flash('status', $done);
        } elseif ($this->refusedField !== 'reason') {
            $this->closeKeepingErrors();
        }
    }
}
