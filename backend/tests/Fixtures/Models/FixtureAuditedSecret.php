<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

/** Test-only: the audited fixture with an attribute of its own to redact (the auditRedact() hook). */
class FixtureAuditedSecret extends FixtureAudited
{
    /**
     * @return list<string>
     */
    protected function auditRedact(): array
    {
        return ['name'];
    }
}
