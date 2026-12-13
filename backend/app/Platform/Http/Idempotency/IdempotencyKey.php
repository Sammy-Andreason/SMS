<?php

declare(strict_types=1);

namespace App\Platform\Http\Idempotency;

use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Database\Factories\IdempotencyKeyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One Idempotency-Key a user sent with a state-changing POST in a school, and the answer it got (table
 * `idempotency_keys`, written only by the Idempotent middleware). Draft: kept a day, then pruned by
 * PruneIdempotencyKeys.
 *
 * @property string $id
 * @property string $school_id
 * @property string $user_id
 * @property string $key
 * @property string $request_hash
 * @property int|null $response_status
 * @property string|null $response_body
 * @property string|null $response_content_type
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['user_id', 'key', 'request_hash', 'response_status', 'response_body', 'response_content_type', 'expires_at'])]
#[Classified(DataClass::Draft)]
#[UseFactory(IdempotencyKeyFactory::class)]
class IdempotencyKey extends Model
{
    /** @use HasFactory<IdempotencyKeyFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'idempotency_keys';

    /** @return array<string, string> response_status needs no cast: pdo_pgsql reads an integer column as an int. */
    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }
}
