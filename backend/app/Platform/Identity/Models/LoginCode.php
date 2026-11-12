<?php

declare(strict_types=1);

namespace App\Platform\Identity\Models;

use App\Platform\Identity\IdentifierType;
use Database\Factories\LoginCodeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A one-time code, keyed by the identifier it was sent to (the user may not exist yet).
 *
 * @property string $id
 * @property IdentifierType $identifier_type
 * @property string $identifier_value
 * @property string $code_hash
 * @property int $attempts
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 */
#[Fillable(['identifier_type', 'identifier_value', 'code_hash', 'attempts', 'expires_at', 'used_at'])]
#[Hidden(['code_hash'])]
#[UseFactory(LoginCodeFactory::class)]
class LoginCode extends Model
{
    /** @use HasFactory<LoginCodeFactory> */
    use HasFactory, HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'identifier_type' => IdentifierType::class,
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }
}
