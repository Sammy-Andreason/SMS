<?php

declare(strict_types=1);

namespace App\Modules\Website\Livewire\Posts;

use App\Modules\Website\Actions\SavePost;
use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\PostKind;
use App\Modules\Website\Site\SiteContext;
use App\Modules\Website\Site\SiteUrls;
use App\Modules\Website\WebsitePermission;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * `/website/posts/new` and `/website/posts/{post}/edit`: a News & Updates post (website plan W6): kind, title, the date
 * shown, summary, the article in the safe text format (a textarea with a hint of its marks), a vacancy's job type and
 * apply-by date, and the cover photo (a new one replaces it; a tick removes it). Saved through SavePost; a published
 * post stays published, so the change is live at once, and the form links to it on the site. website.manage,
 * re-checked on save. Publish, Unpublish and Delete are on the list.
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission, WithFileUploads;

    #[Locked]
    public ?string $recordId = null;

    public string $kind = 'news';

    public string $title = '';

    public string $shownOn = '';

    public string $summary = '';

    public string $body = '';

    public string $jobType = '';

    public string $applyBy = '';

    /** A new cover while it is being chosen; null keeps the one the post has. */
    public ?TemporaryUploadedFile $cover = null;

    public string $coverAlt = '';

    /** Ticked: the cover the post has is taken off. */
    public bool $removeCover = false;

    public function mount(?WebsitePost $post = null): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $this->shownOn = app(SchoolClock::class)->today()->toDateString();

        if ($post?->exists) {
            $this->recordId = $post->id;
            $this->kind = $post->kind->value;
            $this->title = $post->title;
            $this->shownOn = $post->shown_on->toDateString();
            $this->summary = $post->summary;
            $this->body = $post->body_source;
            $this->jobType = $post->job_type ?? '';
            $this->applyBy = $post->apply_by?->toDateString() ?? '';
            $this->coverAlt = $post->cover->alt ?? '';
        }
    }

    public function save(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $post = $this->current();

        $saved = $this->handleFieldErrors(fn (): WebsitePost => app(SavePost::class)->handle($post, [
            'kind' => $this->kind,
            'title' => $this->title,
            'shown_on' => $this->shownOn,
            'summary' => $this->summary,
            'body' => $this->body,
            'job_type' => $this->jobType,
            'apply_by' => $this->applyBy,
            'cover' => $this->cover,
            'cover_alt' => $this->coverAlt,
            'remove_cover' => $this->removeCover,
        ]));

        if ($saved !== null) {
            $this->cover = null;
            $this->finishSave(__('website.posts.saved', ['title' => $saved->title]), 'website.posts');
        }
    }

    private function current(): ?WebsitePost
    {
        return $this->recordId === null ? null : WebsitePost::query()->whereKey($this->recordId)->firstOrFail();
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $post = $this->current();
        $title = $post === null ? __('website.posts.add') : __('website.posts.edit', ['title' => $post->title]);

        return view('website::livewire.posts.form', [
            // Not `title`: the public $title (the item's title field) would shadow it in the view.
            'heading' => $title,
            'kinds' => array_combine(array_column(PostKind::cases(), 'value'), array_map(fn (PostKind $kind): string => $kind->label(), PostKind::cases())),
            'hasCover' => $post?->cover_photo_id !== null,
            // The post on the site (its public address), once published; its preview, once saved.
            'siteUrl' => $post !== null && $post->isPublished() ? (new SiteUrls(SiteContext::forPreview(app(CurrentSchool::class))))->to('news.show', ['slug' => $post->slug]) : null,
            'previewUrl' => $post === null ? null : route('website.preview.post', ['school' => $school, 'post' => $post]),
            'backUrl' => route('website.posts', ['school' => $school]),
        ])->title($title);
    }
}
