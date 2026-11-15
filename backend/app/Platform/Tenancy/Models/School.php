<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Models;

use Database\Factories\SchoolFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A tenant. Global table: no school_id, no row-level security.
 *
 * @property string $id
 * @property string $name
 * @property string $slug
 * @property string $timezone
 * @property string $currency
 * @property string|null $logo_path
 * @property bool $is_active
 * @property int|null $sms_monthly_cap the owner's monthly SMS cap; null is the default rate (SmsUsage::cap)
 */
#[Fillable(['name', 'slug', 'timezone', 'currency', 'logo_path', 'is_active'])]
#[UseFactory(SchoolFactory::class)]
class School extends Model
{
    /** @use HasFactory<SchoolFactory> */
    use HasFactory, HasUuids;

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sms_monthly_cap' => 'integer',
        ];
    }
}
