<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Tests\Fixtures\Factories\FixtureAuditedFactory;

/**
 * Test-only master model that uses Auditable; its status 'closed' means archived, and 'held' and
 * 'released' name their own events. Its morph alias is
 * registered by the tests that use it (fixture.audited).
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property string $status
 * @property string|null $cid
 * @property string|null $cid_encrypted
 * @property string|null $cid_hash
 * @property string|null $archived_at
 */
#[Fillable(['name', 'status', 'cid', 'cid_encrypted', 'cid_hash', 'archived_at'])]
#[Classified(DataClass::Master)]
#[UseFactory(FixtureAuditedFactory::class)]
class FixtureAudited extends Model
{
    /** @use HasFactory<FixtureAuditedFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    public const string ALIAS = 'fixture.audited';

    protected $table = 'fixture_audited';

    /**
     * @return list<string>
     */
    protected function auditArchivedStatuses(): array
    {
        return ['closed'];
    }

    /**
     * @return array<string, string>
     */
    protected function auditStatusVerbs(): array
    {
        return ['held' => 'held', 'released' => 'released'];
    }
}
