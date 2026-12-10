<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

/**
 * The address a public website request came by, as SetPublicSchool resolved it: the school's own domain (`host`,
 * with the host as asked, `www.` included) or `/site/{slug}` on a staff host (`slug`, with the slug). Bound for the
 * request only, beside CurrentSchool; the module that renders the site builds its own view of the request from it
 * (Platform names no module).
 */
final readonly class PublicAddress
{
    public const string HOST = 'host';

    public const string SLUG = 'slug';

    /**
     * @param  self::HOST|self::SLUG  $mode
     */
    public function __construct(public string $mode, public string $value) {}
}
