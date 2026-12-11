<?php

declare(strict_types=1);

use App\Modules\Website\Actions\DeletePhoto;
use App\Modules\Website\Actions\DeletePost;
use App\Modules\Website\Actions\PublishPost;
use App\Modules\Website\Actions\SavePost;
use App\Modules\Website\Actions\UnpublishPost;
use App\Modules\Website\Livewire\Posts\Form as PostForm;
use App\Modules\Website\Livewire\Posts\Index as PostIndex;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\PostKind;
use App\Modules\Website\PublishStatus;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Website;

/**
 * News & Updates on the staff side (website plan W6): posts saved as drafts, published (live at once), unpublished and
 * deleted, each audited; a cover photo has public copies only while its post is published (Review Focus 5).
 */
afterEach(function (): void {
    ActsInSchool::none();
});

/** A school with the website on, and a principal of it (website.manage) signed in. */
function postEditor(string $domain = 'hillview.test'): School
{
    $school = Website::school($domain);
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));

    return $school;
}

/**
 * SavePost's input: a news post with $overrides.
 *
 * @param  array<string, mixed>  $overrides
 * @return array{kind: string, title: string, shown_on: string, summary: string, body: string, job_type: ?string, apply_by: ?string, cover: ?UploadedFile, cover_alt: ?string, remove_cover: bool}
 */
function postInput(array $overrides = []): array
{
    /** @var array{kind: string, title: string, shown_on: string, summary: string, body: string, job_type: ?string, apply_by: ?string, cover: ?UploadedFile, cover_alt: ?string, remove_cover: bool} */
    return [
        'kind' => 'news',
        'title' => 'STEAM room opens for project season',
        'shown_on' => '2026-11-05',
        'summary' => 'The new room is open to every grade.',
        'body' => 'The room opened on Monday.',
        'job_type' => null,
        'apply_by' => null,
        'cover' => null,
        'cover_alt' => null,
        'remove_cover' => false,
        ...$overrides,
    ];
}

function postRefusal(callable $callback): FieldError
{
    try {
        $callback();
    } catch (FieldError $e) {
        return $e;
    }

    throw new LogicException('Expected a FieldError.');
}

/** @return list<string> the audit actions of $post, oldest first */
function postAudit(WebsitePost $post): array
{
    return array_values(AuditEvent::query()->where('subject_id', $post->id)->orderBy('created_at')->orderBy('id')->get()->map(fn (AuditEvent $event): string => $event->action)->all());
}

it('saves a draft post, publishes it, unpublishes and deletes it, each audited', function (): void {
    postEditor();

    $post = app(SavePost::class)->handle(null, postInput());

    expect($post->status)->toBe(PublishStatus::Draft)
        ->and($post->published_at)->toBeNull()
        ->and($post->kind)->toBe(PostKind::News)
        ->and($post->slug)->toBe('steam-room-opens-for-project-season')
        ->and($post->shown_on->toDateString())->toBe('2026-11-05');

    app(PublishPost::class)->handle($post);
    expect($post->refresh()->status)->toBe(PublishStatus::Published)
        ->and($post->published_at)->not->toBeNull();

    // Saving a published post keeps it published: what staff save is live at once.
    app(SavePost::class)->handle($post, postInput(['summary' => 'Open to every grade from Monday.']));
    expect($post->refresh()->status)->toBe(PublishStatus::Published)
        ->and($post->summary)->toBe('Open to every grade from Monday.');

    app(UnpublishPost::class)->handle($post);
    expect($post->refresh()->status)->toBe(PublishStatus::Draft)
        ->and($post->published_at)->toBeNull();

    app(DeletePost::class)->handle($post);
    expect(WebsitePost::query()->whereKey($post->id)->exists())->toBeFalse()
        ->and(postAudit($post))->toBe(['website.post.created', 'website.post.published', 'website.post.updated', 'website.post.unpublished', 'website.post.deleted']);
});

it('keeps the job type and apply-by date to vacancies', function (): void {
    postEditor();

    $vacancy = app(SavePost::class)->handle(null, postInput(['kind' => 'vacancy', 'title' => 'Hiring: Mathematics facilitator', 'job_type' => ' Full-time ', 'apply_by' => '2026-11-30']));
    expect([$vacancy->job_type, $vacancy->apply_by?->toDateString()])->toBe(['Full-time', '2026-11-30']);

    // Typed on another kind, they are not kept; a vacancy turned into news loses them.
    $notice = app(SavePost::class)->handle(null, postInput(['kind' => 'notice', 'title' => 'Exam timetable', 'job_type' => 'Full-time', 'apply_by' => '2026-11-30']));
    expect([$notice->job_type, $notice->apply_by])->toBe([null, null]);

    app(SavePost::class)->handle($vacancy, postInput(['kind' => 'news', 'title' => 'Hiring: Mathematics facilitator', 'job_type' => 'Full-time', 'apply_by' => '2026-11-30']));
    expect([$vacancy->refresh()->kind, $vacancy->job_type, $vacancy->apply_by])->toBe([PostKind::News, null, null]);

    // A vacancy's apply-by must be a date; the kind must be one of the four; title and date are required.
    foreach ([
        [['kind' => 'vacancy', 'apply_by' => '30/11/2026'], 'apply_by', 'website.posts.apply_by_invalid'],
        [['kind' => 'event'], 'kind', 'website.posts.kind_invalid'],
        [['title' => '  '], 'title', 'website.posts.title_required'],
        [['title' => str_repeat('a', 151)], 'title', 'website.posts.title_required'],
        [['summary' => str_repeat('a', 301)], 'summary', 'website.posts.summary_too_long'],
        [['shown_on' => ''], 'shown_on', 'website.posts.shown_on_invalid'],
        [['job_type' => str_repeat('a', 101), 'kind' => 'vacancy'], 'job_type', 'website.posts.job_type_invalid'],
    ] as [$overrides, $field, $key]) {
        $refused = postRefusal(fn () => app(SavePost::class)->handle(null, postInput($overrides)));
        expect([$refused->field, $refused->messageKey])->toBe([$field, $key])
            ->and($refused->message())->not->toBe($key);
    }
    expect(app(SavePost::class)->handle(null, postInput(['title' => str_repeat('a', 150)]))->title)->toHaveLength(150);
});

it('gives two posts with the same title different slugs, and keeps a published slug when the title changes', function (): void {
    postEditor();

    $first = app(SavePost::class)->handle(null, postInput(['title' => 'Sports Day']));
    $second = app(SavePost::class)->handle(null, postInput(['title' => 'Sports Day']));
    $third = app(SavePost::class)->handle(null, postInput(['title' => 'Sports  day!']));
    expect([$first->slug, $second->slug, $third->slug])->toBe(['sports-day', 'sports-day-2', 'sports-day-3']);

    // Saved again unchanged, a draft keeps its own slug; retitled, a draft takes the new title's.
    app(SavePost::class)->handle($first, postInput(['title' => 'Sports Day']));
    expect($first->refresh()->slug)->toBe('sports-day');
    app(SavePost::class)->handle($second, postInput(['title' => 'Sports Day 2027']));
    expect($second->refresh()->slug)->toBe('sports-day-2027');

    // Published, the slug stays when the title changes (its address is out in the world).
    app(PublishPost::class)->handle($first);
    app(SavePost::class)->handle($first, postInput(['title' => 'Sports Day results']));
    expect([$first->refresh()->title, $first->slug])->toBe(['Sports Day results', 'sports-day']);

    // Another school's slug is no clash: slugs are unique within a school.
    ActsInSchool::none();
    postEditor('riverside.test');
    expect(app(SavePost::class)->handle(null, postInput(['title' => 'Sports Day']))->slug)->toBe('sports-day');
});

it('makes a slug from the id when the title gives none', function (): void {
    postEditor();

    $post = app(SavePost::class)->handle(null, postInput(['title' => 'རྒྱལ་ཡོངས་ཉིན་མོ།']));
    $next = app(SavePost::class)->handle(null, postInput(['title' => 'ལོ་གསར།']));

    expect($post->slug)->toBe('post-'.substr($post->id, 0, 8))
        ->and($next->slug)->toStartWith('post-'.substr($next->id, 0, 8))
        ->and($next->slug)->not->toBe($post->slug);
});

it('copies the cover to the public disk on publish and removes every width on unpublish, on delete and when the cover is replaced', function (): void {
    postEditor();
    $disk = Website::publicDisk();

    // A draft's cover is stored privately, with no public copies.
    $post = app(SavePost::class)->handle(null, postInput(['cover' => Website::jpeg('cover.jpg'), 'cover_alt' => '']));
    $cover = WebsitePhoto::query()->findOrFail($post->cover_photo_id);
    expect($cover->alt)->toBe($post->title)
        ->and($cover->public)->toBeFalse()
        ->and($disk->allFiles())->toBe([]);

    app(PublishPost::class)->handle($post);
    $disk->assertExists(Website::copies($cover));

    app(UnpublishPost::class)->handle($post);
    $disk->assertMissing(Website::copies($cover));
    expect($cover->refresh()->public)->toBeFalse();

    // Replaced on a published post: the new cover is public at once, the old one loses its copies and its row.
    app(PublishPost::class)->handle($post);
    app(SavePost::class)->handle($post, postInput(['cover' => Website::jpeg('new.jpg'), 'cover_alt' => 'The new room']));
    $newCover = WebsitePhoto::query()->findOrFail($post->refresh()->cover_photo_id);
    expect($newCover->id)->not->toBe($cover->id)
        ->and($newCover->alt)->toBe('The new room')
        ->and(WebsitePhoto::query()->whereKey($cover->id)->exists())->toBeFalse();
    $disk->assertMissing(Website::copies($cover));
    $disk->assertExists(Website::copies($newCover));

    // Removed: the same.
    app(SavePost::class)->handle($post, postInput(['remove_cover' => true]));
    expect($post->refresh()->cover_photo_id)->toBeNull()
        ->and(WebsitePhoto::query()->whereKey($newCover->id)->exists())->toBeFalse();
    $disk->assertMissing(Website::copies($newCover));

    // Deleted: the post's cover goes with it.
    app(SavePost::class)->handle($post, postInput(['cover' => Website::jpeg('third.jpg')]));
    $third = WebsitePhoto::query()->findOrFail($post->refresh()->cover_photo_id);
    $disk->assertExists(Website::copies($third));
    app(DeletePost::class)->handle($post);
    expect(WebsitePhoto::query()->whereKey($third->id)->exists())->toBeFalse()
        ->and($disk->allFiles())->toBe([]);
});

it('refuses to delete a photo a post shows as its cover (W4 carry)', function (): void {
    postEditor();
    $post = app(SavePost::class)->handle(null, postInput(['cover' => Website::jpeg()]));
    app(PublishPost::class)->handle($post);
    $cover = WebsitePhoto::query()->findOrFail($post->cover_photo_id);

    $refused = postRefusal(fn () => app(DeletePhoto::class)->handle($cover));

    expect([$refused->field, $refused->messageKey])->toBe(['photo', 'website.photos.in_use'])
        ->and(WebsitePhoto::query()->whereKey($cover->id)->exists())->toBeTrue()
        ->and($cover->refresh()->public_at)->not->toBeNull();
    Website::publicDisk()->assertExists(Website::copies($cover));
});

it('stores the article through the safe text format', function (): void {
    postEditor();

    $post = app(SavePost::class)->handle(null, postInput(['body' => "Our **team** won.\n\n- Track\n- Field\n\n<script>alert(1)</script> [bad](javascript:alert(1))"]));

    expect($post->body_source)->toBe("Our **team** won.\n\n- Track\n- Field\n\n<script>alert(1)</script> [bad](javascript:alert(1))")
        ->and($post->body_html)->toContain('<strong>team</strong>', '<ul>', '<li>Track</li>', '&lt;script&gt;')
        ->and($post->body_html)->not->toContain('<script>', 'javascript:');

    $tooLong = postRefusal(fn () => app(SavePost::class)->handle(null, postInput(['body' => str_repeat('a', 20001)])));
    expect([$tooLong->field, $tooLong->messageKey])->toBe(['body', 'website.posts.body_invalid']);
});

it('refuses every Action and screen to a role without website.manage', function (): void {
    $school = postEditor();
    $post = app(SavePost::class)->handle(null, postInput());
    ActsInSchool::none();
    $facilitator = ActsInSchool::userWithRole($school, Role::Facilitator);
    ActsInSchool::signedIn($school, $facilitator);

    foreach ([
        fn () => app(SavePost::class)->handle(null, postInput()),
        fn () => app(SavePost::class)->handle($post, postInput()),
        fn () => app(PublishPost::class)->handle($post),
        fn () => app(UnpublishPost::class)->handle($post),
        fn () => app(DeletePost::class)->handle($post),
    ] as $action) {
        expect($action)->toThrow(AuthorizationException::class);
    }

    foreach (['publish', 'unpublish', 'delete'] as $action) {
        Livewire::test(PostIndex::class)->call('runRowAction', $action, $post->id)->assertForbidden();
    }
    Livewire::test(PostForm::class)->assertForbidden();
    Livewire::test(PostForm::class, ['post' => $post])->assertForbidden();
    foreach (["/s/{$school->slug}/website/posts", "/s/{$school->slug}/website/posts/new", "/s/{$school->slug}/website/posts/{$post->id}/edit", "/s/{$school->slug}/website/preview/posts/{$post->id}"] as $path) {
        http()->actingAs($facilitator)->get('http://localhost'.$path)->assertForbidden();
    }
    expect(app(CurrentSchool::class)->run($school, fn () => WebsitePost::query()->whereKey($post->id)->value('status')))->toBe(PublishStatus::Draft);
});

it('writes a post through the screens: the form saves, the list publishes, unpublishes and deletes', function (): void {
    $school = postEditor();

    $form = Livewire::test(PostForm::class)
        ->set('kind', 'vacancy')
        ->set('title', 'Hiring: Mathematics facilitator')
        ->set('shownOn', '2026-11-10')
        ->set('summary', 'We are hiring.')
        ->set('body', 'Apply by email.')
        ->set('jobType', 'Full-time')
        ->set('applyBy', '2026-11-30')
        ->call('save');
    $form->assertHasNoErrors();
    $form->assertRedirect(route('website.posts', ['school' => $school]));
    $post = WebsitePost::query()->sole();
    expect([$post->kind, $post->job_type, $post->status])->toBe([PostKind::Vacancy, 'Full-time', PublishStatus::Draft]);

    // A refused field is shown on its input.
    Livewire::test(PostForm::class)->set('title', '')->call('save')->assertHasErrors(['title']);

    // The list: Publish, then the form offers View on site; Unpublish; Delete.
    Livewire::test(PostIndex::class)->assertSee('Hiring: Mathematics facilitator')->call('runRowAction', 'publish', $post->id)->assertHasNoErrors();
    expect($post->refresh()->status)->toBe(PublishStatus::Published);
    Livewire::test(PostForm::class, ['post' => $post])->assertSee(__('website.posts.view_on_site'))->assertSee('http://hillview.test/news/'.$post->slug, false);
    Livewire::test(PostIndex::class)->call('runRowAction', 'unpublish', $post->id);
    expect($post->refresh()->status)->toBe(PublishStatus::Draft);
    Livewire::test(PostForm::class, ['post' => $post])->assertDontSee(__('website.posts.view_on_site'));
    Livewire::test(PostIndex::class)->call('runRowAction', 'delete', $post->id);
    expect(WebsitePost::query()->count())->toBe(0);
});

it('refuses in words, never with a 500, a post that loses a race for its slug', function (): void {
    postEditor();
    $draft = app(SavePost::class)->handle(null, postInput(['title' => 'Old title']));
    // Another editor saves a post with the same slug after this save chose it: the unique index refuses the save.
    $raced = false;
    WebsitePost::saving(function (WebsitePost $post) use (&$raced): void {
        if ($raced || $post->title !== 'Sports Day') {
            return;
        }
        $raced = true;
        WebsitePost::factory()->create(['title' => 'Rival', 'slug' => $post->slug]);
    });

    foreach ([null, $draft] as $saving) {
        $raced = false;
        $refused = postRefusal(fn () => app(SavePost::class)->handle($saving, postInput(['title' => 'Sports Day'])));
        expect([$refused->field, $refused->messageKey])->toBe(['title', 'website.posts.slug_taken']);
    }
    expect(__('website.posts.slug_taken'))->not->toBe('website.posts.slug_taken')
        ->and(WebsitePost::query()->where('slug', 'sports-day')->exists())->toBeFalse()
        ->and($draft->refresh()->title)->toBe('Old title');

    // Saved again, it takes its slug.
    $raced = true;
    expect(app(SavePost::class)->handle($draft->refresh(), postInput(['title' => 'Sports Day']))->slug)->toBe('sports-day');
});

/*
 * Phase W1 review M1: two editors on one post. Each Action decides from the post's row as stored, under its lock,
 * never from the caller's copy, which another editor may have changed since it was read.
 */

it('publishes a new cover only when the post is published as stored, whatever the caller\'s copy says', function (): void {
    postEditor();
    $disk = Website::publicDisk();
    $post = app(SavePost::class)->handle(null, postInput());

    // (a) Read while published; another editor unpublishes; a save with a new cover keeps it private.
    app(PublishPost::class)->handle($post);
    $stalePublished = WebsitePost::query()->findOrFail($post->id);
    app(UnpublishPost::class)->handle(WebsitePost::query()->findOrFail($post->id));
    $saved = app(SavePost::class)->handle($stalePublished, postInput(['cover' => Website::jpeg('a.jpg')]));
    $privateCover = WebsitePhoto::query()->findOrFail($saved->cover_photo_id);
    expect($saved->status)->toBe(PublishStatus::Draft)
        ->and($privateCover->public)->toBeFalse()
        ->and($disk->allFiles())->toBe([]);

    // (b) Read as a draft; another editor publishes; a save with a new cover and a new title publishes the cover and
    // keeps the published address.
    $staleDraft = WebsitePost::query()->findOrFail($post->id);
    app(PublishPost::class)->handle(WebsitePost::query()->findOrFail($post->id));
    $slug = $post->refresh()->slug;
    $saved = app(SavePost::class)->handle($staleDraft, postInput(['title' => 'A new title', 'cover' => Website::jpeg('b.jpg')]));
    $publicCover = WebsitePhoto::query()->findOrFail($saved->cover_photo_id);
    expect($saved->status)->toBe(PublishStatus::Published)
        ->and($saved->slug)->toBe($slug)
        ->and($publicCover->refresh()->public_at)->not->toBeNull()
        ->and(WebsitePhoto::query()->whereKey($privateCover->id)->exists())->toBeFalse();
    $disk->assertExists(Website::copies($publicCover));
});

it('publishes and unpublishes the cover the post has as stored, after another editor replaced it', function (): void {
    postEditor();
    $disk = Website::publicDisk();
    $post = app(SavePost::class)->handle(null, postInput(['cover' => Website::jpeg('old.jpg')]));

    // (c) Read with the old cover; another editor replaces it (the old photo's row is deleted); publish, then
    // unpublish, from the copy read before.
    $stale = WebsitePost::query()->findOrFail($post->id);
    $current = app(SavePost::class)->handle(WebsitePost::query()->findOrFail($post->id), postInput(['cover' => Website::jpeg('new.jpg')]));
    $cover = WebsitePhoto::query()->findOrFail($current->cover_photo_id);

    app(PublishPost::class)->handle($stale);
    expect($post->refresh()->status)->toBe(PublishStatus::Published);
    $disk->assertExists(Website::copies($cover));

    $staleAgain = WebsitePost::query()->findOrFail($post->id);
    $staleAgain->status = PublishStatus::Draft;
    // A caller's copy that says draft does not stop the unpublish of a post published as stored.
    app(UnpublishPost::class)->handle($staleAgain);
    expect($post->refresh()->status)->toBe(PublishStatus::Draft);
    $disk->assertMissing(Website::copies($cover));
});
