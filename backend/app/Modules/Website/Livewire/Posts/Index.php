<?php

declare(strict_types=1);

namespace App\Modules\Website\Livewire\Posts;

use App\Modules\Website\Actions\DeletePost;
use App\Modules\Website\Actions\PublishPost;
use App\Modules\Website\Actions\UnpublishPost;
use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\PostKind;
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
 * `/website/posts`: News & Updates (website plan W6), newest first, with their kind and whether they are published;
 * Publish, Unpublish and Delete, each confirmed (website.manage, the screen's own permission: only the website's
 * editors open it, plan N22; the route checks it, as for every setup list). Every Action checks it again.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    /** @return Builder<WebsitePost> */
    protected function query(): Builder
    {
        return WebsitePost::query();
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();

        return [
            Column::date('shown_on', 'website.posts.shown_on')->sortable(),
            Column::make('title', 'website.posts.title')->sortable()->searchable()
                ->link(fn (WebsitePost $row): string => route('website.posts.edit', ['school' => $school, 'post' => $row])),
            Column::make('kind', 'website.posts.kind')->format(fn (WebsitePost $row): string => $row->kind->label()),
            Column::make('status', 'website.posts.status')->format(fn (WebsitePost $row): string => $row->status->label())
                ->badge(fn (WebsitePost $row): string => $row->isPublished() ? 'good' : 'mute'),
        ];
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return ['shown_on', 'desc'];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        return [
            SelectFilter::make(
                'kind',
                'website.posts.kind',
                fn (): array => array_combine(array_column(PostKind::cases(), 'value'), array_map(fn (PostKind $kind): string => 'website.post_kind.'.$kind->value, PostKind::cases())),
                fn (Builder $query, string $value) => $query->where('kind', $value),
            ),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('publish', 'website.posts.publish')->permission(WebsitePermission::MANAGE)
                ->confirm('website.posts.publish_confirm')
                ->visible(fn (WebsitePost $row): bool => $row->status === PublishStatus::Draft)
                ->handle(fn (WebsitePost $row) => app(PublishPost::class)->handle($row))
                ->done('website.posts.published'),
            RowAction::make('unpublish', 'website.posts.unpublish')->permission(WebsitePermission::MANAGE)
                ->confirm('website.posts.unpublish_confirm')
                ->visible(fn (WebsitePost $row): bool => $row->isPublished())
                ->handle(fn (WebsitePost $row) => app(UnpublishPost::class)->handle($row))
                ->done('website.posts.unpublished'),
            RowAction::make('delete', 'website.posts.delete')->permission(WebsitePermission::MANAGE)
                ->confirm('website.posts.delete_confirm')->tone('danger')
                ->handle(fn (WebsitePost $row) => app(DeletePost::class)->handle($row))
                ->done('website.posts.deleted'),
        ];
    }

    public function render(): View
    {
        return view('website::livewire.posts.index', [
            'table' => $this->table(),
            'addUrl' => $this->addUrlFor(WebsitePermission::MANAGE, 'website.posts.create'),
        ])->title(__('website.posts.title_list'));
    }
}
