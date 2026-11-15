<?php

declare(strict_types=1);

use App\Platform\Http\FieldError;
use App\Platform\Owner\FirstAdminFieldError;

it('keeps the placeholders when the first admin\'s error is renamed for the owner form', function (): void {
    $error = FirstAdminFieldError::from(new FieldError('email', 'fees.setup.month_after_period_for', ['name' => 'Pema Dorji']));

    expect($error->field)->toBe('admin_email')
        ->and($error->replace)->toBe(['name' => 'Pema Dorji'])
        ->and($error->message())->toBe('Pema Dorji: that month is after their billing period.');
});
