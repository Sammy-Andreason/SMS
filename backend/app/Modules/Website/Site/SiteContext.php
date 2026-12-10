<?php

declare(strict_types=1);

namespace App\Modules\Website\Site;

use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\PublicAddress;

/**
 * What a public page is rendered for: the school, the address it was asked by (`host`: the school's own domain;
 * `slug`: /site/{slug} on a staff host; `preview`: a staff preview route under website.manage), and whether it is a
 * preview (drafts, the ribbon, noindex, the striped placeholders). Public controllers get it from the container, built
 * from what SetPublicSchool resolved (WebsiteServiceProvider); a preview controller makes its own.
 */
final readonly class SiteContext
{
    public const string HOST = PublicAddress::HOST;

    public const string SLUG = PublicAddress::SLUG;

    public const string PREVIEW = 'preview';

    /**
     * @param  self::HOST|self::SLUG|self::PREVIEW  $mode
     */
    public function __construct(public School $school, public string $mode, public bool $preview) {}

    /** The public request's context: its school (CurrentSchool) and the address SetPublicSchool found it by. */
    public static function forPublicRequest(CurrentSchool $current, PublicAddress $address): self
    {
        return new self($current->require(), $address->mode, false);
    }

    /** A staff preview of the current school's site. */
    public static function forPreview(CurrentSchool $current): self
    {
        return new self($current->require(), self::PREVIEW, true);
    }
}
