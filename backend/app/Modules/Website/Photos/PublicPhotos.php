<?php

declare(strict_types=1);

namespace App\Modules\Website\Photos;

use App\Modules\Website\Jobs\WritePhotoRenditions;
use App\Modules\Website\Models\WebsitePhoto;
use App\Platform\Files\PublicImages;
use Illuminate\Support\Facades\DB;

/**
 * When a website photo has copies in the public area (ARCHITECTURE 8.1, website photos): only while the item showing
 * it is published. The Actions that publish or withdraw an item call these inside their own transaction; the copies
 * are written or deleted only once it commits, so a rolled-back publish writes nothing and a rolled-back withdraw
 * deletes nothing.
 */
final readonly class PublicPhotos
{
    public function __construct(private PublicImages $images) {}

    /**
     * Marks $photo as shown publicly and queues WritePhotoRenditions (after commit) to write its copies; the job
     * writes only while the photo is still public. Nothing changes for a photo whose copies are already written.
     */
    public function publish(WebsitePhoto $photo): void
    {
        if ($photo->public && $photo->public_at !== null) {
            return;
        }

        $photo->public = true;
        $photo->save();

        WritePhotoRenditions::dispatch($photo->id);
    }

    /** Marks $photo as not shown publicly and deletes its copies, every width, once the caller's transaction commits. */
    public function withdraw(WebsitePhoto $photo): void
    {
        $photo->public = false;
        $photo->public_at = null;
        $photo->save();

        $schoolId = $photo->school_id;
        $photoId = $photo->id;
        DB::afterCommit(fn () => $this->images->delete($schoolId, $photoId));
    }
}
