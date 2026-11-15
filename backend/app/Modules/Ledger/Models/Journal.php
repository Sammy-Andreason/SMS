<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Database\Factories\JournalFactory;
use App\Modules\Ledger\JournalKind;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A posted journal (ARCHITECTURE 4.1): final, insert-only, with no status. Only Modules\Ledger references it
 * (architecture test); other modules post through Ledger\Contracts\Poster and hold a JournalRef.
 *
 * @property string $id
 * @property string $school_id
 * @property string $journal_no
 * @property CarbonImmutable $entry_date
 * @property string $fiscal_year_id
 * @property string $fiscal_period_id
 * @property JournalKind $kind
 * @property string $description
 * @property string $source_type
 * @property string $source_id
 * @property string $source_event
 * @property string|null $reverses_journal_id
 * @property Money $total_amount
 * @property Carbon $posted_at
 * @property string|null $posted_by_user_id
 * @property string $payload_hash
 */
#[Fillable(['journal_no', 'entry_date', 'fiscal_year_id', 'fiscal_period_id', 'kind', 'description', 'source_type', 'source_id', 'source_event', 'reverses_journal_id', 'total_amount', 'posted_at', 'posted_by_user_id', 'payload_hash'])]
#[Classified(DataClass::Fact)]
#[UseFactory(JournalFactory::class)]
class Journal extends Model
{
    /** @use HasFactory<JournalFactory> */
    use BelongsToSchool, HasFactory;

    /**
     * @return HasMany<JournalLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class)->orderBy('line_no');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'entry_date' => 'immutable_date',
            'kind' => JournalKind::class,
            'total_amount' => MoneyCast::class,
            'posted_at' => 'datetime',
        ];
    }
}
