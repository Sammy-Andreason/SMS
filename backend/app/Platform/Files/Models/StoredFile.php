<?php

declare(strict_types=1);

namespace App\Platform\Files\Models;

use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Files\FileRetention;
use App\Platform\Tenancy\BelongsToSchool;
use Database\Factories\StoredFileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One stored file of the school (table `files`): where its bytes are and what they are. Insert-only, written by
 * FileStore only; the bytes are read back through FileStore and downloaded only through a link it signs.
 *
 * @property string $id
 * @property string $school_id
 * @property string $disk
 * @property string $path schools/{school_id}/{module}/{yyyy}/{id}.{ext}
 * @property string $mime as sniffed from the stored bytes
 * @property int $size_bytes of the stored bytes
 * @property string $sha256 of the stored bytes, hex
 * @property string $original_name
 * @property string|null $uploaded_by_user_id null for a document the system made
 * @property FileRetention $retention
 * @property Carbon|null $scanned_at
 */
#[Fillable(['id', 'disk', 'path', 'mime', 'size_bytes', 'sha256', 'original_name', 'uploaded_by_user_id', 'retention'])]
#[Classified(DataClass::Fact)]
#[UseFactory(StoredFileFactory::class)]
class StoredFile extends Model
{
    /** @use HasFactory<StoredFileFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'files';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'retention' => FileRetention::class,
            'scanned_at' => 'datetime',
        ];
    }
}
