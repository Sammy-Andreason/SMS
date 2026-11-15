<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\Database\Factories\FeeConcessionTypeFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A kind of concession the school gives (design 3.2, D11: Scholarship, Staff child, Sibling, Hardship), named on each
 * concession (C6). Archived, never deleted. Written by SaveConcessionType, ArchiveConcessionType and
 * RestoreConcessionType.
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property string|null $system_key
 * @property Carbon|null $archived_at
 */
#[Fillable(['name', 'system_key', 'archived_at'])]
#[Classified(DataClass::Master)]
#[UseFactory(FeeConcessionTypeFactory::class)]
class FeeConcessionType extends Model
{
    /** @use HasFactory<FeeConcessionTypeFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'fee_concession_types';

    /**
     * Types not archived: those offered.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function live(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['archived_at' => 'datetime'];
    }
}
