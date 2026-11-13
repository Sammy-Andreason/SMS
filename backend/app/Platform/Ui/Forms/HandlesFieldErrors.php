<?php

declare(strict_types=1);

namespace App\Platform\Ui\Forms;

use App\Platform\Http\FieldError;
use Closure;
use Illuminate\Support\Str;

/** For a Livewire component whose form calls a module Action: the Action's FieldError shows under its field. */
trait HandlesFieldErrors
{
    /**
     * Runs the Action. Its FieldError becomes an error on `{$prefix}{field}`, the field in camelCase (`staff_no` is
     * `staffNo`) unless $fields renames it, and the result is null.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $action
     * @param  array<string, string>  $fields  Action field => screen field, for the fields the screen calls otherwise
     * @return TResult|null
     */
    protected function handleFieldErrors(Closure $action, string $prefix = '', array $fields = []): mixed
    {
        try {
            return $action();
        } catch (FieldError $e) {
            $this->addError($prefix.($fields[$e->field] ?? Str::camel($e->field)), __($e->messageKey));

            return null;
        }
    }
}
