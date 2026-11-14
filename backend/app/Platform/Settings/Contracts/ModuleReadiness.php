<?php

declare(strict_types=1);

namespace App\Platform\Settings\Contracts;

use App\Platform\Http\FieldError;

/**
 * A switchable module's own "ready to switch on?" check, named in its manifest (`switch.readiness`) and resolved
 * from the container in the current school. SwitchModule refuses to switch the module on with the refusal it
 * returns (for example "Books setup is not complete"); null means ready. A readiness check only reads.
 */
interface ModuleReadiness
{
    public function refusal(): ?FieldError;
}
