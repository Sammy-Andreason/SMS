<?php

declare(strict_types=1);

namespace App\Platform\Support\Models;

use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Database\Factories\SupportGrantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A school admin's time-limited permission for the platform owner to work in this school with the support role
 * (ARCHITECTURE 2.4, 11). Written only by GrantSupport and RevokeSupport; audited.
 *
 * @property string $id
 * @property string $school_id
 * @property string $granted_by_user_id
 * @property Carbon $expires_at
 * @property Carbon|null $revoked_at
 * @property Carbon $created_at
 */
#[Fillable(['granted_by_user_id', 'expires_at', 'revoked_at'])]
#[Classified(DataClass::Config)]
#[UseFactory(SupportGrantFactory::class)]
class SupportGrant extends Model
{
    /** @use HasFactory<SupportGrantFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    /** The hours a school admin may grant support for. */
    public const array DURATIONS = [1, 4, 24];

    protected $table = 'support_grants';

    /**
     * Not revoked and not yet expired, by the application's clock (so SchoolAccess and the screens agree, and a test
     * can travel). support_grants_active, for the owner list, uses the database's: they agree to within a request,
     * and only SchoolAccess lets anyone in.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null && $this->expires_at->isFuture();
    }

    /** Revoked before it ran out (a later grant stamping an expired one does not count). */
    public function endedEarly(): bool
    {
        return $this->revoked_at !== null && $this->revoked_at->lessThan($this->expires_at);
    }

    /** When it stopped (or will stop) counting: its revocation, or its expiry. */
    public function endsAt(): Carbon
    {
        return $this->endedEarly() && $this->revoked_at !== null ? $this->revoked_at : $this->expires_at;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'revoked_at' => 'datetime'];
    }
}
