<?php

declare(strict_types=1);

use App\Modules\People\Import\StudentRowValidator;
use App\Modules\People\NestedFieldError;
use App\Platform\Http\FieldError;

it('keeps the placeholders when a part\'s error is nested, and in an import row\'s refusal', function (): void {
    $inner = new FieldError('phone', 'fees.setup.month_after_period_for', ['name' => 'Pema Dorji']);
    $nested = NestedFieldError::in('guardians.father', $inner);

    expect($nested->field)->toBe('guardians.father.phone')
        ->and($nested->replace)->toBe(['name' => 'Pema Dorji'])
        ->and($nested->message())->toBe('Pema Dorji: that month is after their billing period.')
        ->and(StudentRowValidator::refused('father_phone', $nested))->toContain('Pema Dorji: that month is after their billing period.')
        ->and(StudentRowValidator::refused('father_phone', $nested))->toContain('father_phone');
});
