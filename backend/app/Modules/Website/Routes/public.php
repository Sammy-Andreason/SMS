<?php

declare(strict_types=1);

use App\Modules\Website\Http\Public\NotFound;
use App\Modules\Website\Http\Public\SitePages;
use Illuminate\Support\Facades\Route;

// The school's public website, loaded twice by routes/web.php: on the school's own domain (names `site.host.*`) and
// under /site/{site} on a staff host (names `site.slug.*`), both with school.public and module:website. Visitors only:
// no `auth`, no `can:`; GET pages, and POST forms behind a throttle (W11). Controllers live in Http\Public and read
// only through Queries\PublicSite. Each content task adds its pages above the last route.

Route::get('/', [SitePages::class, 'home'])->name('home');

// Last: any other path is the site's not-found page (404), so on a school's domain nothing of the staff side answers.
Route::get('/{path}', NotFound::class)->where('path', '.*')->name('missing');
