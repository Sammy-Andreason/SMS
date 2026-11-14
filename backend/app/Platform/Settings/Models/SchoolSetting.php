<?php

declare(strict_types=1);

namespace App\Platform\Settings\Models;

use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\BelongsToSchool;
use Database\Factories\SchoolSettingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One saved value of a registered setting (Settings). Written only by SaveSetting; audited.
 *
 * @property string $id
 * @property string $school_id
 * @property string $key
 * @property mixed $value
 */
#[Fillable(['key', 'value'])]
#[Classified(DataClass::Config)]
#[UseFactory(SchoolSettingFactory::class)]
class SchoolSetting extends Model
{
    /** @use HasFactory<SchoolSettingFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'school_settings';

    protected static function booted(): void
    {
        // Every write, a factory's too, drops what this request remembered.
        static::saved(function (): void {
            app(Settings::class)->forget();
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
