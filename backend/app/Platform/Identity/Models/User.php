<?php

declare(strict_types=1);

namespace App\Platform\Identity\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;

/**
 * A person who can sign in. There are no passwords: identity is proven out of band.
 *
 * @property string $id
 * @property string $display_name
 * @property bool $is_platform_owner
 * @property Carbon|null $last_login_at
 * @property string|null $merged_into_user_id
 */
// is_platform_owner (the platform's highest privilege) and merged_into_user_id are never mass-assignable:
// sms:make-owner and the merge code set them with forceFill.
#[Fillable(['display_name', 'last_login_at'])]
#[Hidden(['remember_token'])]
#[UseFactory(UserFactory::class)]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasUuids;

    /**
     * @return HasMany<UserIdentifier, $this>
     */
    public function identifiers(): HasMany
    {
        return $this->hasMany(UserIdentifier::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_platform_owner' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }
}
