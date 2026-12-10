<?php

declare(strict_types=1);

namespace App\Modules\Website\Jobs;

use App\Modules\Website\Models\WebsitePhoto;
use App\Platform\Database\Transactions;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Files\PublicImages;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Jobs\SchoolJob;
use Throwable;

/**
 * Writes a website photo's public copies (PublicPhotos::publish), in its school. Holds the photo's row FOR UPDATE
 * while it writes, and writes only while the photo is still `public`: a withdraw waits for it, or has already
 * happened and nothing is written. Then sets `public_at`, from which the public address is given. Safe to run twice:
 * a photo whose copies are written, or that is gone, is left as it is. If the copies cannot all be written they are
 * deleted again and the job fails.
 */
final class WritePhotoRenditions extends SchoolJob
{
    public function __construct(public readonly string $photoId)
    {
        parent::__construct();
        $this->onQueue(Queues::DEFAULT);
    }

    public function handle(PublicImages $images): void
    {
        Transactions::run(function () use ($images): void {
            $photo = WebsitePhoto::query()->lockForUpdate()->find($this->photoId);
            if ($photo === null || ! $photo->public || $photo->public_at !== null) {
                return;
            }

            try {
                $images->put(StoredFile::query()->findOrFail($photo->file_id), $photo->id);
                $photo->public_at = now()->toImmutable();
                $photo->save();
            } catch (Throwable $e) {
                $images->delete($photo->school_id, $photo->id);

                throw $e;
            }
        });
    }
}
