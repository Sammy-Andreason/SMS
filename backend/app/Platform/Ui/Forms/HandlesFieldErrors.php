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
     * Runs the Action. Its FieldError becomes an error on `{$prefix}{field}` and the result is null.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $action
     * @return TResult|null
     */
    protected function handleFieldErrors(Closure $action, string $prefix = 'form.'): mixed
    {
        try {
            return $action();
        } catch (FieldError $e) {
            $this->addError($prefix.$e->field, __($e->messageKey));

            return null;
        }
    }
}
