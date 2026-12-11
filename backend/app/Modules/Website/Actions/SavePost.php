<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\Photos\PublicPhotos;
use App\Modules\Website\PostKind;
use App\Modules\Website\PublishStatus;
use App\Modules\Website\Text\SafeText;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Writes a News & Updates post (website plan W6): a new one as a draft, or $post as it is now. Title 1 to MAX_TITLE
 * characters, summary up to MAX_SUMMARY (blank: none), the date shown, the article through the safe text format
 * (SafeText::fromSource; refused in words on `body`). A vacancy keeps its job type and apply-by date; every other
 * kind has none (what was typed is dropped). Saving a published post keeps it published: the change is live at once.
 *
 * The slug comes from the title (Str::slug; for a title that gives none, as one in Dzongkha, `post-` and the first 8
 * characters of the id), with `-2`, `-3` added while the school has it taken. A draft takes a new one when its title
 * changes; a published post keeps its own (its address is out in the world). Another post saved with the same slug in
 * the same instant makes the unique index refuse this save, in words (`title|website.posts.slug_taken`): saved again,
 * it takes the next free one.
 *
 * The cover: a new file replaces it (stored by UploadPhoto, alt the typed one or else the title; published at once on
 * a published post); `remove_cover` takes it off; either way the old photo is withdrawn and its row deleted
 * (DeletePhoto) once the post no longer points at it. A typed alt with no new file changes the cover's alt. Needs
 * website.manage.
 */
final readonly class SavePost
{
    public const int MAX_TITLE = 150;

    public const int MAX_SUMMARY = 300;

    public const int MAX_JOB_TYPE = 100;

    /** The unique index on the school and the slug. */
    private const string SLUG_INDEX = 'website_posts_school_id_slug_unique';

    public function __construct(
        private CurrentSchool $current,
        private UploadPhoto $uploadPhoto,
        private UpdatePhoto $updatePhoto,
        private DeletePhoto $deletePhoto,
        private PublicPhotos $publicPhotos,
    ) {}

    /**
     * @param  array{kind: string, title: string, shown_on: string, summary: string, body: string, job_type: ?string, apply_by: ?string, cover: ?UploadedFile, cover_alt: ?string, remove_cover: bool}  $input
     */
    public function handle(?WebsitePost $post, array $input): WebsitePost
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        $kind = FieldInput::enum($input['kind'], PostKind::class, new FieldError('kind', 'website.posts.kind_invalid'));
        $title = FieldInput::requiredText($input['title'], new FieldError('title', 'website.posts.title_required'), self::MAX_TITLE);
        $shownOn = FieldInput::requiredDate($input['shown_on'], new FieldError('shown_on', 'website.posts.shown_on_invalid'));
        $summary = FieldInput::text($input['summary'], new FieldError('summary', 'website.posts.summary_too_long'), self::MAX_SUMMARY) ?? '';
        try {
            $body = SafeText::fromSource($input['body']);
        } catch (InvalidArgumentException) {
            throw new FieldError('body', 'website.posts.body_invalid');
        }
        $vacancy = $kind === PostKind::Vacancy;
        $jobType = $vacancy ? FieldInput::text($input['job_type'], new FieldError('job_type', 'website.posts.job_type_invalid'), self::MAX_JOB_TYPE) : null;
        $applyBy = $vacancy ? FieldInput::date($input['apply_by'], new FieldError('apply_by', 'website.posts.apply_by_invalid')) : null;
        $coverAlt = FieldInput::text($input['cover_alt'], new FieldError('cover_alt', 'website.posts.cover_alt_invalid'));

        try {
            return Transactions::run(function () use ($post, $input, $kind, $title, $shownOn, $summary, $body, $jobType, $applyBy, $coverAlt): WebsitePost {
                $post ??= new WebsitePost;
                if (! $post->exists) {
                    $post->id = $post->newUniqueId();
                    $post->status = PublishStatus::Draft;
                }
                if (! $post->exists || (! $post->isPublished() && $post->title !== $title)) {
                    $post->slug = $this->slugFor($title, $post->id);
                }

                $post->fill([
                    'kind' => $kind,
                    'title' => $title,
                    'shown_on' => $shownOn,
                    'summary' => $summary,
                    'body_source' => $body->source,
                    'body_html' => $body->html,
                    'job_type' => $jobType,
                    'apply_by' => $applyBy,
                ]);

                $old = $post->cover_photo_id === null ? null : WebsitePhoto::query()->findOrFail($post->cover_photo_id);
                $new = $input['cover'] === null ? null : $this->upload($input['cover'], $coverAlt ?? $title);
                if ($new !== null) {
                    $post->cover_photo_id = $new->id;
                } elseif ($input['remove_cover']) {
                    $post->cover_photo_id = null;
                } elseif ($old !== null && $coverAlt !== null && $coverAlt !== $old->alt) {
                    $this->updatePhoto->handle($old, $coverAlt, $old->caption);
                }
                $post->save();

                if ($new !== null && $post->isPublished()) {
                    $this->publicPhotos->publish($new);
                }
                // Only once the post no longer points at it (its foreign key would refuse the delete).
                if ($old !== null && $post->cover_photo_id !== $old->id) {
                    $this->deletePhoto->handle($old);
                }

                return $post;
            });
        } catch (QueryException $e) {
            // Another one took the same address between the check and the save: save again for the next free one.
            throw Violation::is($e, self::SLUG_INDEX) ? new FieldError('title', 'website.posts.slug_taken') : $e;
        }
    }

    /** The cover's photo, the store's refusals shown on the cover's fields. */
    private function upload(UploadedFile $file, string $alt): WebsitePhoto
    {
        try {
            return $this->uploadPhoto->handle($file, $alt);
        } catch (FieldError $e) {
            throw match ($e->messageKey) {
                'website.photos.alt_required' => new FieldError('cover_alt', 'website.photos.alt_required'),
                'files.not_an_image' => new FieldError('cover', 'files.not_an_image'),
                'files.too_large' => new FieldError('cover', 'files.too_large'),
                'files.image_too_large' => new FieldError('cover', 'files.image_too_large'),
                'files.unreadable' => new FieldError('cover', 'files.unreadable'),
                default => $e,
            };
        }
    }

    /** The title's slug, or `post-` and the id's first 8 characters, with `-2`, `-3` while another post has it. */
    private function slugFor(string $title, string $id): string
    {
        $base = Str::slug($title);
        if ($base === '') {
            $base = 'post-'.substr($id, 0, 8);
        }

        $slug = $base;
        for ($n = 2; WebsitePost::query()->where('slug', $slug)->whereKeyNot($id)->exists(); $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }
}
