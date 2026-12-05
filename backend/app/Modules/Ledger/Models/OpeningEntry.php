<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Database\Factories\OpeningEntryFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One posting of the opening journal (design 3.16, 4.4 P19; plan L4), by whom and when (insert-only): its id is the
 * journal's source id, `('ledger.opening', id, 'posted')`. PostOpeningJournal writes it; the audit of the posting
 * and of its reversal is written about it.
 *
 * @property string $id
 * @property string $school_id
 * @property string $posted_by_user_id
 * @property CarbonImmutable $posted_at
 */
#[Fillable(['posted_by_user_id', 'posted_at'])]
#[Classified(DataClass::Fact)]
#[UseFactory(OpeningEntryFactory::class)]
class OpeningEntry extends Model
{
    /** @use HasFactory<OpeningEntryFactory> */
    use BelongsToSchool, HasFactory;

    /** The source type of the opening journal (P19), and its one event: the journal's key is (SOURCE_TYPE, id, EVENT). */
    public const string SOURCE_TYPE = 'ledger.opening';

    public const string EVENT = 'posted';

    protected $table = 'ledger_opening_entries';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['posted_at' => 'immutable_datetime'];
    }
}
