<?php

declare(strict_types=1);

namespace App\Platform\Identity\Models;

use App\Platform\Identity\IdentifierType;
use Database\Factories\UserIdentifierFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An email or phone a user has (or is about to) prove by code. Global: unique per (type, value).
 *
 * @property string $id
 * @property string $user_id
 * @property IdentifierType $type
 * @property string $value
 * @property Carbon|null $verified_at
 */
#[Fillable(['user_id', 'type', 'value', 'verified_at'])]
#[UseFactory(UserIdentifierFactory::class)]
class UserIdentifier extends Model
{
    /** @use HasFactory<UserIdentifierFactory> */
    use HasFactory, HasUuids;

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => IdentifierType::class,
            'verified_at' => 'datetime',
        ];
    }
}
