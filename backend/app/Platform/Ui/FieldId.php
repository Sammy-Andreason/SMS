<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;

/** A kit field's element id and ARIA state, computed once per field and shared by the field and its frame. */
final readonly class FieldId
{
    private function __construct(
        public string $id,
        public bool $invalid,
        /** The hint's and the error's ids, or null when the field has neither (never an empty attribute). */
        public ?string $describedBy,
    ) {}

    public static function of(string $name, mixed $hint, mixed $errors): self
    {
        $id = Str::slug(str_replace(['.', '[', ']'], '-', $name));
        $invalid = ($errors instanceof ViewErrorBag || $errors instanceof MessageBag) && $errors->has($name);

        $described = array_filter([$invalid ? $id.'-error' : null, filled($hint) ? $id.'-hint' : null]);

        return new self($id, $invalid, $described === [] ? null : implode(' ', $described));
    }
}
