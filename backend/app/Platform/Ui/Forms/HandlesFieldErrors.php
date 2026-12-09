<?php

declare(strict_types=1);

namespace App\Platform\Ui\Forms;

use App\Platform\Http\FieldError;
use App\Platform\Money\InvalidAmount;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use Closure;
use Illuminate\Support\Str;
use LogicException;

/** For a Livewire component whose form calls a module Action: the Action's FieldError shows under its field. */
trait HandlesFieldErrors
{
    /** Where the last handleFieldErrors() showed its refusal (a field, or `formError`); null when it was not refused. */
    protected ?string $refusedField = null;

    /** The message key of the last handleFieldErrors() refusal; null when it was not refused. */
    protected ?string $refusedKey = null;

    /** The message of the last handleFieldErrors() refusal, its placeholders filled; null when it was not refused. */
    protected ?string $refusedMessage = null;

    /**
     * Runs the Action. Its FieldError becomes an error on `{$prefix}{field}`, the field in camelCase (`staff_no` is
     * `staffNo`) unless $fields renames it, and the result is null. When the screen has no such property (the
     * Action names a field this form does not show), the message goes to the form itself (`formError`, which
     * `<x-ui::form>` shows above its submit bar), so a refusal is never invisible. The browser is then asked to
     * focus the first invalid field (`ui-form-invalid`), and $refusedField names where the error went ($refusedKey its
     * message key).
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
        $this->refusedKey = null;
        $this->refusedMessage = null;

        try {
            return $action();
        } catch (FieldError $e) {
            $fields = $fields instanceof Closure ? $fields() : $fields;
            $target = $prefix.($fields[$e->field] ?? Str::camel($e->field));
            $this->refusedField = $this->hasFormField($target) ? $target : 'formError';
            $this->refusedKey = $e->messageKey;
            $this->refusedMessage = $e->message();

            $this->addError($this->refusedField, $this->refusedMessage);
            $this->dispatch('ui-form-invalid');

            return null;
        }
    }

    /**
     * One pass over what the form holds before its Action runs (live test M8): every check is run, and each refusal
     * shows under its field (mapped as handleFieldErrors() maps it) at once, not one per send. Each check is a
     * closure that throws a FieldError (the Action's own message key) or returns. True when none was refused; the
     * Action itself then checks everything again, so a check here only says sooner what it would say.
     *
     * @param  list<Closure(): mixed>  $checks
     * @param  array<string, string>|Closure(): array<string, string>  $fields
     */
    protected function checkAll(array $checks, array|Closure $fields = []): bool
    {
        $this->resetErrorBag();
        $refused = [];
        foreach ($checks as $check) {
            try {
                $check();
            } catch (FieldError $e) {
                $fields = $fields instanceof Closure ? $fields() : $fields;
                $target = $fields[$e->field] ?? Str::camel($e->field);
                $target = $this->hasFormField($target) ? $target : 'formError';
                // One message a field: the first check that refused it.
                if (! isset($refused[$target])) {
                    $this->addError($target, $e->message());
                    $refused[$target] = true;
                }
            }
        }
        if ($refused !== []) {
            $this->dispatch('ui-form-invalid');
        }

        return $refused === [];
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

    /**
     * The amount typed in the money field bound to $property (dotted for a form object's field), which the screen
     * holds as a string. The whitespace around it is trimmed first (a pasted amount often brings a tab or a line
     * break; a NUL is not whitespace and is refused). Call it inside handleFieldErrors(): text it cannot read is a
     * FieldError on $property, so the message shows under the field. The error names the whole property, so the
     * handleFieldErrors() call around it takes no prefix (with one, the message would go to `formError` instead).
     */
    protected function money(string $property): Money
    {
        return $this->moneyOrNull($property) ?? throw new FieldError($property, 'ui.money.required');
    }

    /**
     * An optional money field (a part cancellation, a manual split): as money(), but blank (or only whitespace) is
     * null, no amount given, rather than a FieldError. Text it cannot read is still the FieldError under the field.
     */
    protected function moneyOrNull(string $property): ?Money
    {
        $typed = data_get($this, $property);

        if (! is_string($typed)) { // a misnamed or non-string property is the screen's mistake, not a blank amount
            throw new LogicException("The money field [{$property}] is not a string property of this screen.");
        }

        $typed = trim($typed, " \t\n\r\x0B"); // trim()'s default list without the NUL byte

        if ($typed === '') {
            return null;
        }

        try {
            return Money::parse($typed);
        } catch (InvalidAmount) {
            throw new FieldError($property, 'ui.money.invalid');
        }
    }

    /**
     * The money field $property as the person leaves it (live test M11): text that is not an amount shows its message
     * under the field at once; anything readable, or blank, clears it. Nothing is saved.
     */
    protected function checkAmountTyped(string $property): void
    {
        $this->resetErrorBag($property);
        try {
            $this->moneyOrNull($property);
        } catch (FieldError $e) {
            $this->addError($property, $e->message());
        }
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
