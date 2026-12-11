<?php

declare(strict_types=1);

use App\Modules\Website\Http\Public\EventPages;
use App\Modules\Website\Http\Public\GalleryPage;
use App\Modules\Website\Http\Public\LimitFormBody;
use App\Modules\Website\Http\Public\NewsPages;
use App\Modules\Website\Http\Public\NotFound;
use App\Modules\Website\Http\Public\Robots;
use App\Modules\Website\Http\Public\SiteForms;
use App\Modules\Website\Http\Public\Sitemap;
use App\Modules\Website\Http\Public\SitePages;
use Illuminate\Support\Facades\Route;

// The school's public website, loaded twice by routes/web.php: on the school's own domain (names `site.host.*`) and
// under /site/{site} on a staff host (names `site.slug.*`), both with school.public and module:website. Visitors only:
// no `auth`, no `can:`; GET pages, and POST forms behind a throttle (W11). Controllers live in Http\Public and read
// only through Queries\PublicSite. Each content task adds its pages above the last route.

Route::get('/', [SitePages::class, 'home'])->name('home');

// News & Updates (W6): the list, its kind as ?kind= and its page as ?page=, and one article by its slug.
Route::get('/news', [NewsPages::class, 'index'])->name('news');
Route::get('/news/{slug}', [NewsPages::class, 'show'])->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')->name('news.show');

// Events (W7): the calendar page (upcoming and past events) and one event's page by its slug.
Route::get('/events', [EventPages::class, 'index'])->name('events');
Route::get('/events/{slug}', [EventPages::class, 'show'])->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')->name('events.show');

// The gallery (W8): every album with a public photo, each photo opening large in the lightbox.
Route::get('/gallery', GalleryPage::class)->name('gallery');

// About (with Our People), Academics and Admissions (W10), from their page text.
Route::get('/about', [SitePages::class, 'about'])->name('about');
Route::get('/academics', [SitePages::class, 'academics'])->name('academics');
Route::get('/admissions', [SitePages::class, 'admissions'])->name('admissions');

// Contact (W9): the map, the contact details and the quick message form.
Route::get('/contact', [SitePages::class, 'contact'])->name('contact');

// The forms (W11): the admission enquiry and the contact message, each behind the forms' throttle (3 a minute and 20
// a day per IP, WebsiteServiceProvider) and the 16 KB body limit; CSRF comes with the web group.
Route::middleware(['throttle:website.forms', LimitFormBody::class])->group(function (): void {
    Route::post('/admissions/enquiry', [SiteForms::class, 'enquiry'])->name('forms.enquiry');
    Route::post('/contact', [SiteForms::class, 'contact'])->name('forms.contact');
});

// Sharing and search (W12, N30): the sitemap and robots.txt, answered on the school's own domain only; under
// /site/{slug} their controllers render the not-found page (one route file feeds both groups).
Route::get('/sitemap.xml', Sitemap::class)->name('sitemap');
Route::get('/robots.txt', Robots::class)->name('robots');

// Last: any other path is the site's not-found page (404), so on a school's domain nothing of the staff side answers.
Route::get('/{path}', NotFound::class)->where('path', '.*')->name('missing');
