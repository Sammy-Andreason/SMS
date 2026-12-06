<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Concerns;

use App\Modules\Banking\BankingPermission;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Forms\VoidsFromDialog;
use App\Platform\Ui\Table\WithPages;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * What Banking's two lists (transfers, adjustments) share: read by whoever holds banking.report.view, a page of
 * documents at a time (offset and limit, so the eager loads hold and earlier pages are not built), and Void on a row
 * through the kit's void dialog (VoidsFromDialog::askVoidOf(): the row the dialog is about, `#[Locked]`); the list never
 * voids itself (askVoid() is refused). Each list says how it finds a document, whether the signed-in user may void it
 * now (its void Action's allows()) and how it voids it.
 *
 * Not the kit's data table with a RowAction: a RowAction carries one permission, and ScreenPermissionsTest refuses one
 * whose permission is the screen's own view permission; a void here needs banking.transfer.create on the day it was
 * recorded and banking.transfer.void after (D20, SameDayRule), and neither alone lets both holders through.
 */
trait ListsVoidableDocuments
{
    use HandlesFieldErrors, RequiresPermission, VoidsFromDialog, WithPages;

    /** The document $id of this list, or null when the school has none. */
    abstract protected function document(string $id): ?Model;

    /** Whether the signed-in user may void $document now (its void Action's allows()). */
    abstract protected function mayVoid(Model $document): bool;

    /** Voids $document with $reason (its void Action); the message shown once it went through. */
    abstract protected function voidDocument(Model $document, string $reason): string;

    public function mount(): void
    {
        $this->requirePermission(BankingPermission::REPORT_VIEW);
    }

    protected function requireVoidPage(): void
    {
        $this->requirePermission(BankingPermission::REPORT_VIEW);
    }

    /** The list voids a row, never itself. */
    protected function mayAskVoid(): bool
    {
        return false;
    }

    protected function mayAskVoidOf(string $about): bool
    {
        $document = Str::isUuid($about) ? $this->document($about) : null;

        return $document !== null && $this->mayVoid($document);
    }

    protected function voidWith(string $reason): string
    {
        return $this->voidDocument($this->document((string) $this->asked('void')) ?? abort(404), $reason);
    }

    /**
     * The Action's refusals about the document show above the list.
     *
     * @return array<string, string>
     */
    protected function voidFields(): array
    {
        return ['transfer' => 'formError', 'adjustment' => 'formError'];
    }

    /**
     * The current page of $query (25 rows; the page clamped to 1 at least), and whether more follow.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return array{list<TModel>, bool}
     */
    protected function documentsPage(Builder $query): array
    {
        $perPage = 25;
        $this->page = max(1, $this->page);
        $rows = array_values($query->offset(($this->page - 1) * $perPage)->limit($perPage + 1)->get()->all());

        return [array_slice($rows, 0, $perPage), count($rows) > $perPage];
    }

    /**
     * Only $id when the list is asked for one document (a journal's source link), else every document.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    protected static function onlyOne(Builder $query, string $id): Builder
    {
        return $id === '' ? $query : $query->whereKey(Str::isUuid($id) ? [$id] : []);
    }

    /**
     * The Void button of $document's row, when the signed-in user may void it now; none otherwise.
     *
     * @return list<array{label: string, method: string, argument: string, danger: bool}>
     */
    protected function voidButton(Model $document, string $label): array
    {
        $id = $document->getKey();

        return is_string($id) && $this->mayVoid($document) ? [['label' => $label, 'method' => 'askVoidOf', 'argument' => $id, 'danger' => true]] : [];
    }
}
