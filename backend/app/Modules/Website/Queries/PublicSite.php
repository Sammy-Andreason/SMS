<?php

declare(strict_types=1);

namespace App\Modules\Website\Queries;

/**
 * The only class the public website's controllers read through (website plan, Global Constraints, "Public reads"; an
 * architecture rule pins it): every method returns published rows of the current school only, under RLS. Drafts are
 * read only by the staff preview routes, under website.manage. Empty until the content tasks add their reads (W6 on):
 * the layout reads only the current school's name until the site's own page text exists (W9).
 */
final readonly class PublicSite {}
