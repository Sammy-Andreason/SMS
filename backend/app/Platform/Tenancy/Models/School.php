<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Models;

use Database\Factories\SchoolFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A tenant. Global table: no school_id, no row-level security.
 *
 * `timezone` must be a valid IANA zone (CreateSchool checks it): SchoolClock, and owner_usage_counts' local month
 * for sms_sent (`now() at time zone schools.timezone`), fail on any other. No CHECK enforces it, because Postgres
 * cannot test a zone name in an immutable expression.
 *
 * @property string $id
 * @property string $name
 * @property string $slug
 * @property string $timezone
 * @property string $currency
 * @property string|null $logo_path
 * @property bool $is_active
 * @property int|null $sms_monthly_cap the owner's monthly SMS cap; null is the default rate (SmsUsage::cap)
 * @property string|null $website_domain the school's own domain, serving its public website (PublicHosts); written
 *                                       only by SetWebsiteDomain, so it is not fillable
 */
#[Fillable(['name', 'slug', 'timezone', 'currency', 'logo_path', 'is_active'])]
#[UseFactory(SchoolFactory::class)]
class School extends Model
{
    /** @use HasFactory<SchoolFactory> */
    use HasFactory, HasUuids;

    /**
     * The schools that are open: an inactive one opens to nobody and gets no scheduled work.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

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
