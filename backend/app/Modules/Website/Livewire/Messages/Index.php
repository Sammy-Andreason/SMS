<?php

declare(strict_types=1);

namespace App\Modules\Website\Livewire\Messages;

use App\Modules\Website\Actions\MarkMessageHandled;
use App\Modules\Website\Models\WebsiteMessage;
use App\Modules\Website\WebsitePermission;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\SelectFilter;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/website/messages`: the admission enquiries and contact messages from the public forms (website plan W11), newest
 * first: when, the kind, who, how to reach them, the child and grade, the message, and whether it was handled, with the
 * note. Mark handled asks for a note of what was done (the kit's confirm with a reason, in this screen's words) and calls MarkMessageHandled (website.manage, the
 * screen's own permission: only the website's editors open it, N22). Possible spam is hidden unless its filter is
 * chosen. Above the table, how many messages not yet handled were not emailed (spam not counted). Its only write is
 * the row action, which the row-action walk covers, so it has no SUBMITS.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    /** @return Builder<WebsiteMessage> */
    protected function query(): Builder
    {
        return WebsiteMessage::query();
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $clock = app(SchoolClock::class);

        return [
            Column::make('created_at', 'website.messages.received')
                ->format(fn (WebsiteMessage $row): string => $row->created_at === null ? '' : $clock->local($row->created_at)->format('j M Y, H:i')),
            Column::make('kind', 'website.messages.kind')->format(fn (WebsiteMessage $row): string => $row->kind->label()),
            Column::make('name', 'website.messages.name')->searchable('child_name', 'email', 'phone'),
            Column::make('email', 'website.messages.reach')->format(fn (WebsiteMessage $row): string => $row->reach()),
            Column::make('child_name', 'website.messages.child')
                ->format(fn (WebsiteMessage $row): string => $row->child_name === null ? '' : $row->child_name.', '.$row->grade),
            Column::make('message', 'website.messages.message')->keepLines(),
            Column::make('handled_at', 'website.messages.status')
                ->format(fn (WebsiteMessage $row): string => (string) __($row->isHandled() ? 'website.messages.handled' : 'website.messages.waiting'))
                ->badge(fn (WebsiteMessage $row): string => $row->isHandled() ? 'good' : 'warn'),
            Column::make('handled_note', 'website.messages.note'),
        ];
    }

    /**
     * Newest first: ids are UUIDv7, so in the order the messages came (created_at is nullable, and KitTablesTest sorts
     * only on NOT NULL columns).
     *
     * @return array{string, 'asc'|'desc'}
     */
    protected function defaultSort(): array
    {
        return ['id', 'desc'];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        return [
            SelectFilter::make(
                'show',
                'website.messages.show',
                fn (): array => ['messages' => 'website.messages.show_messages', 'spam' => 'website.messages.show_spam'],
                fn (Builder $query, string $value) => $query->where('suspected_spam', $value === 'spam'),
            )->default('messages'),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('mark_handled', 'website.messages.mark_handled')->permission(WebsitePermission::MANAGE)
                ->confirm('website.messages.mark_handled_confirm', reason: true)->reasonWords('website.messages.handled_note')
                ->visible(fn (WebsiteMessage $row): bool => ! $row->isHandled())
                ->handle(fn (WebsiteMessage $row, ?string $note) => app(MarkMessageHandled::class)->handle($row, (string) $note))
                ->done('website.messages.marked_handled'),
        ];
    }

    public function render(): View
    {
        return view('website::livewire.messages.index', [
            'table' => $this->table(),
            'notEmailed' => WebsiteMessage::query()->where('noticed', false)->where('suspected_spam', false)->whereNull('handled_at')->count(),
        ])->title(__('website.messages.title_list'));
    }
}
