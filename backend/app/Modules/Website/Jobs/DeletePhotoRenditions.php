<?php

declare(strict_types=1);

namespace App\Modules\Website\Jobs;

use App\Modules\Website\Models\WebsitePhoto;
use App\Platform\Database\Transactions;
use App\Platform\Files\PublicImages;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Jobs\SchoolJob;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deletes a website photo's public copies after it is withdrawn or deleted (PublicPhotos::withdraw), in its school
 * (SchoolJob), queued after the change commits: a rolled-back withdraw or delete queues nothing. It carries the
 * copies' exact paths, so it needs no row: a deleted photo's row is gone. Retried with a backoff when the storage
 * refuses (TRIES times); a copy already gone counts as deleted, so running it again is harmless. Its last failure is
 * logged and reported (failed()), naming the paths left public, so none is left there unseen.
 *
 * When the photo still exists, its row is held FOR UPDATE while deleting: if it was published again and its copies
 * written since (public_at set), the copies are the new ones and are kept; if a write is still pending, that write
 * guards itself (WritePhotoRenditions writes only while public, after this lock).
 */
final class DeletePhotoRenditions extends SchoolJob
{
    public const int TRIES = 5;

    public int $tries = self::TRIES;

    /**
     * @param  list<string>  $paths  the copies, as PublicImages::paths() gives them
     */
    public function __construct(public readonly string $photoId, public readonly array $paths)
    {
        parent::__construct();
        $this->onQueue(Queues::DEFAULT);
    }

    /** @return list<int> seconds before each retry */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(PublicImages $images): void
    {
        Transactions::run(function () use ($images): void {
            $photo = WebsitePhoto::query()->lockForUpdate()->find($this->photoId);
            if ($photo !== null && $photo->public && $photo->public_at !== null) {
                return;
            }

            $images->deletePaths($this->schoolId, $this->paths);
        });
    }

    /** The last try failed: the copies may still be public. Logged and reported, for someone to delete them. */
    public function failed(?Throwable $e): void
    {
        Log::error('Website photo public copies could not be deleted; they may still be public.', [
            'school_id' => $this->schoolId,
            'photo_id' => $this->photoId,
            'paths' => $this->paths,
            'error' => $e?->getMessage(),
        ]);

        if ($e !== null) {
            report($e);
        }
    }
}
