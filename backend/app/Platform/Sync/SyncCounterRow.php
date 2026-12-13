<?php

declare(strict_types=1);

namespace App\Platform\Sync;

use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Database\Factories\SyncCounterRowFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One school's change counter of one sync stream (table `sync_counters`): value is the last change number handed
 * out. Written only by SyncCounter's own SQL; this model is for reading it (and the guard rails). Draft.
 *
 * @property string $id
 * @property string $school_id
 * @property string $stream
 * @property int $value
 */
#[Fillable(['stream', 'value'])]
#[Classified(DataClass::Draft)]
#[UseFactory(SyncCounterRowFactory::class)]
class SyncCounterRow extends Model
{
    /** @use HasFactory<SyncCounterRowFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'sync_counters';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['value' => 'integer'];
    }
}
