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
    /** Where the last handleFieldErrors() showed its refusal (a field, or `formError`); null when it was not refused. */
    protected ?string $refusedField = null;

    /**
     * Runs the Action. Its FieldError becomes an error on `{$prefix}{field}`, the field in camelCase (`staff_no` is
     * `staffNo`) unless $fields renames it, and the result is null. When the screen has no such property (the
     * Action names a field this form does not show), the message goes to the form itself (`formError`, which
     * `<x-ui::form>` shows above its submit bar), so a refusal is never invisible. The browser is then asked to
     * focus the first invalid field (`ui-form-invalid`), and $refusedField names where the error went.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $action
     * @param  array<string, string>|Closure(): array<string, string>  $fields  Action field => screen field (a closure is built only on a refusal)
     * @return TResult|null
     */
    protected function handleFieldErrors(Closure $action, string $prefix = '', array|Closure $fields = []): mixed
    {
        // Livewire keeps the error bag between updates: an earlier refusal must not stay beside (or after) this one.
        $this->resetErrorBag();
        $this->refusedField = null;

        try {
            return $action();
        } catch (FieldError $e) {
            $fields = $fields instanceof Closure ? $fields() : $fields;
            $target = $prefix.($fields[$e->field] ?? Str::camel($e->field));
            $this->refusedField = $this->hasFormField($target) ? $target : 'formError';

            $this->addError($this->refusedField, __($e->messageKey));
            $this->dispatch('ui-form-invalid');

            return null;
        }
    }

    /**
     * handleFieldErrors() for an Action whose result the screen does not need: true when it went through.
     *
     * @param  Closure(): mixed  $action
     * @param  array<string, string>|Closure(): array<string, string>  $fields
     */
    protected function attempt(Closure $action, string $prefix = '', array|Closure $fields = []): bool
    {
        return $this->handleFieldErrors(function () use ($action): bool {
            $action();

            return true;
        }, $prefix, $fields) === true;
    }

    /** Whether $name (dotted for a form object's field) is a public property of this screen. */
    private function hasFormField(string $name): bool
    {
        $segments = explode('.', $name);
        $public = $this->all();

        if (! is_array($public) || ! array_key_exists($segments[0], $public)) {
            return false;
        }

        if (count($segments) === 1) {
            return true;
        }

        $value = $public[$segments[0]];

        return is_array($value) || (is_object($value) && property_exists($value, $segments[1]));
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

    /** After a save that stays on the page (the form keeps its state): shows $status on this render only. */
    protected function showSaved(string $status): void
    {
        session()->now('status', $status);
    }
}
