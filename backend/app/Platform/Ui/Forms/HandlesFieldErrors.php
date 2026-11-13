<?php

declare(strict_types=1);

namespace App\Platform\Ui\Forms;

use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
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

    /**
     * After a save: shows $status on the next page, which is $route in the current school.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function finishSave(string $status, string $route, array $parameters = []): void
    {
        session()->flash('status', $status);
        $this->redirectRoute($route, ['school' => app(CurrentSchool::class)->require(), ...$parameters]);
    }
}
