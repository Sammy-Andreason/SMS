<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeConcessionType;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Creates, renames, archives or restores a concession type of the current school (design 3.2, D11). Keys of $data:
 * `name`, required on create and unique within the school (`fees.concession_type.name_taken`); `archived`
 * (optional), true archives (keeping the first date, no longer offered for new concessions), false restores; a system
 * type is never archived (`type`, `fees.concession_type.system`). Audited by Auditable. Needs fees.setup.manage
 * (ArchiveConcessionType and RestoreConcessionType too, through it).
 */
final readonly class SaveConcessionType
{
    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?FeeConcessionType $type = null, ?string $reason = null): FeeConcessionType
    {
        $this->current->require();
        // Its own check (phase C review M9): every caller checks too.
        AccessContext::require(FeesPermission::SETUP);

        $type ??= new FeeConcessionType;
        $attributes = [];

        if (array_key_exists('name', $data) || ! $type->exists) {
            $attributes['name'] = FieldInput::requiredText($data['name'] ?? null, new FieldError('name', 'fees.concession_type.name_required'));
        }

        if (array_key_exists('archived', $data)) {
            $archived = FieldInput::bool($data['archived'], new FieldError('archived', 'fees.concession_type.archived_invalid'));
            if ($archived && $type->system_key !== null) {
                throw new FieldError('type', 'fees.concession_type.system');
            }
            $attributes['archived_at'] = $archived ? ($type->archived_at ?? now()) : null;
        }

        try {
            return Transactions::run(function () use ($type, $attributes, $reason): FeeConcessionType {
                $type->fill($attributes)->withAuditReason($reason)->save();

                return $type;
            });
        } catch (UniqueConstraintViolationException) {
            throw new FieldError('name', 'fees.concession_type.name_taken');
        }
    }
}
