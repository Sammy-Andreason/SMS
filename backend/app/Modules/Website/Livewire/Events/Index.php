<?php

declare(strict_types=1);

namespace App\Modules\Website\Livewire\Events;

use App\Modules\Website\Actions\DeleteEvent;
use App\Modules\Website\Actions\PublishEvent;
use App\Modules\Website\Actions\UnpublishEvent;
use App\Modules\Website\EventType;
use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\PublishStatus;
use App\Modules\Website\WebsitePermission;
use App\Platform\Tenancy\CurrentSchool;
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
 * `/website/events`: the website's events (website plan W7), the latest first day first, with their type and whether
 * they are published; Publish, Unpublish and Delete, each confirmed (website.manage, the screen's own permission:
 * only the website's editors open it, plan N22; the route checks it, as for every setup list). Every Action checks it
 * again.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    /** @return Builder<WebsiteEvent> */
    protected function query(): Builder
    {
        return WebsiteEvent::query();
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();

        return [
            Column::date('starts_on', 'website.events.starts_on')->sortable(),
            Column::make('title', 'website.events.title')->sortable()->searchable()
                ->link(fn (WebsiteEvent $row): string => route('website.events.edit', ['school' => $school, 'event' => $row])),
            Column::make('type', 'website.events.type')->format(fn (WebsiteEvent $row): string => $row->type->label()),
            Column::make('status', 'website.events.status')->format(fn (WebsiteEvent $row): string => $row->status->label())
                ->badge(fn (WebsiteEvent $row): string => $row->isPublished() ? 'good' : 'mute'),
        ];
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return ['starts_on', 'desc'];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        return [
            SelectFilter::make(
                'type',
                'website.events.type',
                fn (): array => array_combine(array_column(EventType::cases(), 'value'), array_map(fn (EventType $type): string => 'website.event_type.'.$type->value, EventType::cases())),
                fn (Builder $query, string $value) => $query->where('type', $value),
            ),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('publish', 'website.events.publish')->permission(WebsitePermission::MANAGE)
                ->confirm('website.events.publish_confirm')
                ->visible(fn (WebsiteEvent $row): bool => $row->status === PublishStatus::Draft)
                ->handle(fn (WebsiteEvent $row) => app(PublishEvent::class)->handle($row))
                ->done('website.events.published'),
            RowAction::make('unpublish', 'website.events.unpublish')->permission(WebsitePermission::MANAGE)
                ->confirm('website.events.unpublish_confirm')
                ->visible(fn (WebsiteEvent $row): bool => $row->isPublished())
                ->handle(fn (WebsiteEvent $row) => app(UnpublishEvent::class)->handle($row))
                ->done('website.events.unpublished'),
            RowAction::make('delete', 'website.events.delete')->permission(WebsitePermission::MANAGE)
                ->confirm('website.events.delete_confirm')->tone('danger')
                ->handle(fn (WebsiteEvent $row) => app(DeleteEvent::class)->handle($row))
                ->done('website.events.deleted'),
        ];
    }

    public function render(): View
    {
        return view('website::livewire.events.index', [
            'table' => $this->table(),
            'addUrl' => $this->addUrlFor(WebsitePermission::MANAGE, 'website.events.create'),
        ])->title(__('website.events.title_list'));
    }
}
