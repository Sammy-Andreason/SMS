<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Annex;

use App\Platform\Http\FieldError;
use App\Platform\Settings\Contracts\ModuleReadiness;
use App\Platform\Settings\Settings;

/** Annex is not ready until its own setting `annex.ready` is true (a test saves it when it wants Annex ready). */
final readonly class AnnexReadiness implements ModuleReadiness
{
    public function __construct(private Settings $settings) {}

    public function refusal(): ?FieldError
    {
        return $this->settings->bool('annex.ready') ? null : new FieldError('module', 'settings.module.not_ready');
    }
}
