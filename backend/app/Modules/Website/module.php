<?php

declare(strict_types=1);

use App\Modules\Website\WebsiteServiceProvider;

// The school's public website (website design, plan 2026-12-10): its pages, news, events, gallery and forms, kept up
// to date from the Website area of the staff side by holders of website.manage. Imports only App\Platform (it reaches
// no other module, so it declares none). Switched on by its start page (/website/start).
return [
    'key' => 'website',
    'tier' => 'feature',
    'dependsOn' => [],
    'permissions' => [
        'website.manage' => 'permission.website.manage',
    ],
    'roleGrants' => [
        // Facilitator, accountant, librarian, parent, student and support: nothing. A school may give it to a role of
        // its own (a "Website editor") on the Roles screen.
        'principal' => ['website.manage'],
        'school_admin' => ['website.manage'],
    ],
    'notifications' => [
        // The emailed notice of a new enquiry or contact message (W5 builds the email channel, W11 sends it).
        'website.new_message' => ['channels' => ['email']],
    ],
    'nav' => [
        // The Website group: the start page (switch.startRoute, so it shows while the website is off too), current on
        // itself and the home page's preview; each content screen has its own entry, shown while the website is on.
        ['group' => 'website', 'route' => 'website.start', 'labelKey' => 'website.nav.website', 'icon' => 'list', 'permission' => 'website.manage', 'active' => ['website.start', 'website.preview.home']],
        // Page text (W9): the pages list, current on a page's form and preview too.
        ['group' => 'website', 'route' => 'website.pages', 'labelKey' => 'website.nav.pages', 'icon' => 'list', 'permission' => 'website.manage', 'active' => ['website.pages', 'website.pages.*', 'website.preview.page']],
        // News & Updates (W6): the posts list, current on a post's form and preview too.
        ['group' => 'website', 'route' => 'website.posts', 'labelKey' => 'website.nav.posts', 'icon' => 'list', 'permission' => 'website.manage', 'active' => ['website.posts', 'website.posts.*', 'website.preview.post']],
        // Events (W7): the events list, current on an event's form and preview too.
        ['group' => 'website', 'route' => 'website.events', 'labelKey' => 'website.nav.events', 'icon' => 'list', 'permission' => 'website.manage', 'active' => ['website.events', 'website.events.*', 'website.preview.event']],
        // The gallery (W8): the albums list, current on an album's screen too.
        ['group' => 'website', 'route' => 'website.gallery', 'labelKey' => 'website.nav.gallery', 'icon' => 'list', 'permission' => 'website.manage', 'active' => ['website.gallery', 'website.gallery.*']],
        // Our People (W10): the groups and people of the About page.
        ['group' => 'website', 'route' => 'website.people', 'labelKey' => 'website.nav.people', 'icon' => 'list', 'permission' => 'website.manage', 'active' => ['website.people']],
        // Messages (W11): the enquiries and contact messages the public forms keep.
        ['group' => 'website', 'route' => 'website.messages', 'labelKey' => 'website.nav.messages', 'icon' => 'list', 'permission' => 'website.manage', 'active' => ['website.messages']],
    ],
    'switch' => [
        // Switches the website on the first time only (R2); after the school admin switches it off, only they switch back.
        'setupPermission' => 'website.manage',
        'startRoute' => 'website.start',
    ],
    'provider' => WebsiteServiceProvider::class,
];
