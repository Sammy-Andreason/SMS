<?php

declare(strict_types=1);

namespace App\Platform\Settings\Models;

use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\BelongsToSchool;
use Database\Factories\SchoolModuleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A switchable module the school has switched on at least once: on while enabled_at is set, switched off when it
 * is null. Never deleted (no row means never switched on, which ruling R2 relies on). Written only by
 * SwitchModule; audited.
 *
 * @property string $id
 * @property string $school_id
 * @property string $module_key
 * @property Carbon|null $enabled_at
 */
#[Fillable(['module_key', 'enabled_at'])]
#[Classified(DataClass::Config)]
#[UseFactory(SchoolModuleFactory::class)]
class SchoolModule extends Model
{
    /** @use HasFactory<SchoolModuleFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'school_modules';

    protected static function booted(): void
    {
        // Every write, a factory's too, drops what this request remembered.
        static::saved(function (): void {
            app(SchoolModules::class)->forget();
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['enabled_at' => 'datetime'];
    }
}
