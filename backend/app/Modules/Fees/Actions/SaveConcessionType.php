<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Models\FeeConcessionType;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Creates or renames a concession type of the current school (design 3.2, D11). `name` is required (on update
 * too, when given) and unique within the school (`fees.concession_type.name_taken`). Auditable writes
 * `fees.concession_type.created` / `.updated`.
 */
final readonly class SaveConcessionType
{
    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?FeeConcessionType $type = null): FeeConcessionType
    {
        $this->current->require();

        $type ??= new FeeConcessionType;
        $attributes = [];

        if (array_key_exists('name', $data) || ! $type->exists) {
            $required = new FieldError('name', 'fees.concession_type.name_required');
            $attributes['name'] = FieldInput::text($data['name'] ?? null, $required) ?? throw $required;
        }

        try {
            return Transactions::run(function () use ($type, $attributes): FeeConcessionType {
                $type->fill($attributes)->save();

                return $type;
            });
        } catch (UniqueConstraintViolationException) {
            throw new FieldError('name', 'fees.concession_type.name_taken');
        }
    }
}
