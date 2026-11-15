<?php

declare(strict_types=1);

namespace App\Platform\Files;

use App\Platform\Http\FieldError;

/**
 * FileStore refused an upload: too large, not an allowed type, or an image it cannot read. Always on the field
 * `file`; a screen whose upload property has another name maps it with handleFieldErrors()'s $fields
 * (['file' => 'photo']).
 */
final class UploadRefused extends FieldError
{
    public const string FIELD = 'file';

    public function __construct(string $messageKey)
    {
        parent::__construct(self::FIELD, $messageKey);
    }
}
