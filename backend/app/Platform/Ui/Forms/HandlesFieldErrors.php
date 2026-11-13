<?php

declare(strict_types=1);

namespace App\Platform\Ui\Forms;

use App\Platform\Http\FieldError;
use Closure;

/**
 * For a Livewire component whose form calls a module Action: a FieldError the Action throws is shown under the
 * field it names, like a validation error. The screen's data lives in a Livewire Form object (by default the
 * `form` property), so the error key is the field under that prefix (`form.name`).
 */
trait HandlesFieldErrors
{
    /**
     * Runs the Action. Its FieldError becomes an error on `{$prefix}{field}` and the result is null. $fields maps
     * an Action's field name to the screen's own where they differ (the Action's `class_facilitator_staff_id` is
     * the form's `facilitator`), so every refusal shows under a field the screen renders.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $action
     * @param  array<string, string>  $fields  Action field => screen field
     * @return TResult|null
     */
    protected function handleFieldErrors(Closure $action, string $prefix = 'form.', array $fields = []): mixed
    {
        try {
            return $action();
        } catch (FieldError $e) {
            $this->addError($prefix.($fields[$e->field] ?? $e->field), __($e->messageKey));

            return null;
        }
    }
}
