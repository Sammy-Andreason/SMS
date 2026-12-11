<?php

declare(strict_types=1);

namespace App\Modules\Website;

/**
 * A page of the school's website whose text staff edit as boxes (website plan W9, Pages\PageSchema): the eight pages
 * of the demo, and `site`, the contact details and footer every page shows. One `website_pages` row each per school.
 */
enum PageKey: string
{
    case Home = 'home';

    case About = 'about';

    case Academics = 'academics';

    case Admissions = 'admissions';

    case Events = 'events';

    case News = 'news';

    case Gallery = 'gallery';

    case Contact = 'contact';

    case Site = 'site';

    public function labelKey(): string
    {
        return 'website.pages.name.'.$this->value;
    }

    public function label(): string
    {
        return (string) __($this->labelKey());
    }

    /** What the page's text covers, for the Pages list. */
    public function description(): string
    {
        return (string) __('website.pages.about.'.$this->value);
    }

    /** The public route name (`site.*.{name}`) the page is shown at: the home page for the site's own text. */
    public function routeName(): string
    {
        return $this === self::Site ? 'home' : $this->value;
    }
}
