<?php

declare(strict_types=1);

namespace App\Modules\School\Actions;

use App\Modules\School\ClosedFor;
use App\Modules\School\ClosureKind;
use App\Modules\School\Models\SchoolClosure;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;

/**
 * Adds a holiday or a break to the current school's calendar ($closure null), or changes one. Needs
 * school.calendar.manage on the request's own access. Every field of $input is required, on a change too:
 *  - name: up to 100 characters, trimmed;
 *  - kind: a ClosureKind value (`holiday`, `break`);
 *  - first_day, last_day: real Y-m-d dates, the last not before the first (one day: both the same).
 * One field is optional:
 *  - closed_for: a ClosedFor value (`everyone`, `students`). Not given, a new closure is for everyone and a changed
 *    one keeps what it has; given, it must be one of the two.
 * A closure may overlap another (a break with a holiday inside it). Audited through the model.
 */
final readonly class SaveClosure
{
    public const string PERMISSION = 'school.calendar.manage';

    private const int MAX_NAME = 100;

    /**
     * @param  array<string, mixed>  $input
     */
    public function handle(?SchoolClosure $closure, array $input): SchoolClosure
    {
        AccessContext::require(self::PERMISSION);

        $name = FieldInput::requiredText($input['name'] ?? null, new FieldError('name', 'school.calendar.name_required'), self::MAX_NAME);
        $kind = FieldInput::enum($input['kind'] ?? null, ClosureKind::class, new FieldError('kind', 'school.calendar.kind_invalid'));
        $firstDay = FieldInput::requiredDate($input['first_day'] ?? null, new FieldError('first_day', 'school.calendar.date_invalid'));
        $lastDay = FieldInput::requiredDate($input['last_day'] ?? null, new FieldError('last_day', 'school.calendar.date_invalid'));

        if ($lastDay < $firstDay) {
            throw new FieldError('last_day', 'school.calendar.last_before_first');
        }

        $closure ??= new SchoolClosure;
        $closure->fill(['name' => $name, 'kind' => $kind, 'first_day' => $firstDay, 'last_day' => $lastDay]);
        if (array_key_exists('closed_for', $input)) {
            $closure->closed_for = FieldInput::enum($input['closed_for'], ClosedFor::class, new FieldError('closed_for', 'school.calendar.closed_for_invalid'));
        }
        $closure->save();

        return $closure;
    }
}
