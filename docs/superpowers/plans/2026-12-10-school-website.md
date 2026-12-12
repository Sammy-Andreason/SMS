# School Website Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking. Don't tick them; the controller does.

**Goal:** The pilot school's public website (every page of the Nazhoen demo) is served by this system at the school's own address, and staff with `website.manage` keep all of it up to date from a "Website" area on the staff side.

**Architecture:** A new switchable feature module, `Website`, that imports nothing from any other module. Its staff screens are Livewire with the UI kit, like every module; its public pages are plain Blade controllers (no Livewire, so they work with JavaScript off) rendered from the demo's own markup, `styles.css` and `main.js`. Public requests set the school through a new Platform middleware, from the request's host (a unique `schools.website_domain`) or from `/site/{site}`, so RLS applies and only published rows are read. Photos keep their original in the private file store; resized copies are written to a separate public disk by one Platform class, only while the item that shows them is published. The emailed notice of a new message goes through a new email channel of the Platform `Notifier`.

**Tech Stack:** Laravel 13, Livewire 4 (staff side), Blade (public side), Postgres 17 with RLS, Pest, PHPStan max. One new package: `symfony/html-sanitizer` (latest, unpinned). Markdown parsing uses `league/commonmark`, already present through the framework (`Str::markdown`).

**Spec:** `docs/superpowers/specs/2026-12-10-school-website-design.md` (the design, binding, with its owner's ruling and controller's calls) and `docs/ARCHITECTURE.md` (binding). The look is the static demo at `/Users/sam/Desktop/Sam/web/nazhoen`, frozen into the repo by Task W1 (never modify the demo folder itself). "ARCH §x" means ARCHITECTURE.md.

**Starts after:** HEAD `d50b8730` or later. The school roles plan (`docs/superpowers/plans/2026-12-10-school-roles.md`) may land before or after this one; see Plan note N20.

## Global Constraints

- **Tenancy.** Every new table is created with `$table->tenant()` (forced RLS, `unique(school_id, id)`), every foreign key to a tenant table with `$table->tenantForeign()`, every enum column with `$table->enum_check()`. Every model uses `BelongsToSchool`, carries `#[Classified(...)]` and has a factory. The guard rails in `tests/GuardRails` must pass untouched; never loosen one.
- **Dev database.** Migrations are additive only. Run them on the dev database with `php artisan migrate --database=pgsql_owner`; never `migrate:fresh`, `db:wipe` or a rollback against `sms`.
- **Words.** No em dashes in any staff-side text, translation, view, doc or commit message. The demo's public text is the school's content and is kept as written, except that every em dash in it is replaced (Plan note N10). The product says "facilitator", never the banned word; the four rewordings are exactly: "Parent–facilitator conferences"; "facilitators guide the learning, so children feel in control of their education"; "Community organisations and businesses join as real-world guides"; "expert facilitators from around the world". The guard rail stays as it is, and no test or plan text spells the banned word (build it as `'teach'.'er'` where a test must).
- **Demo design rules.** Brand cyan `#03C6F6`, white everywhere else, no dark background blocks; Plus Jakarta Sans (headings) and Inter (body); the contrast tokens `--blue-ink` (`#0279A1`) and `--ink-on-blue` (`#073B52`) keep their values and every use they have in the demo. The public site uses its own copies of the demo's `css/styles.css` and `js/main.js` under `public/website-assets/`, never the staff UI kit's CSS; the staff side never loads them. Breakpoints stay the demo's 640 px and 1024 px.
- **JavaScript off.** Every public page works with JavaScript off: FAQ `details` open natively, news tabs are links, the event list shows without the calendar, a lightbox link opens the large photo, the forms post normally. Scroll-reveal and the quotes carousel never leave content hidden, including when `main.js` fails to load, throws or never finishes (W2's script guard, which removes the `js` class).
- **Both addresses.** Every public page test runs in both modes with `dataset('site modes', ['host', 'slug'])` and `siteUrl(School $school, string $mode, string $path): string` from `tests/Support/Website.php` (W2), so a 404 or a link is never right in one mode only. Two deliberate differences, each tested: `slug` pages carry `<meta name="robots" content="noindex">` and `host` pages a canonical link (W12); `/sitemap.xml` and `/robots.txt` answer on the host only (W12, N30).
- **Public reads.** Public controllers read only through `Website\Queries\PublicSite`, and every method there returns published rows only. Drafts render only through the staff preview routes under `can:website.manage`.
- **Module boundary.** `Website` declares `dependsOn: []` and imports only `App\Platform\...` (a canary pins it, W1). Platform code added here imports nothing from `Modules`.
- **Uploads.** Every photo goes through `FileStore::putImage()` (W4: as `putUpload`, but a sniffed type `ImageReencoder::handles()` does not take is refused before anything is stored) into the private store under module key `website`; only `Platform\Files\PublicImages` writes to the public disk. At most 20 photos in one upload (PHP's `max_file_uploads`).
- **Staff screens.** Livewire class components under `Livewire/`, the kit's layout and fields, `#[Locked]` ids, every change through an Action that checks `AccessContext::require(WebsitePermission::MANAGE)`, every text through `__()` with its key in `lang/en.json`. A screen that writes through methods other than `save()` lists them in a `SUBMITS` constant (as `Banking\Livewire\Statements\Import` does), so `ScreenPermissionsTest`'s form walk sees them: the page form, the photo panels, the gallery album screen, People and Messages. Every editor of a published item (post, event, album, page) shows a "View on site" link.
- **Quality.** PHPStan at max with no baseline, Pest, Pint. Tests are written first.
- **Packages.** Install at the latest version with no constraint (`composer require symfony/html-sanitizer`). No other package is expected; if one is needed, the same rule.
- **Commits.** On local `main`, never pushed. Each commit message ends with exactly this one trailer line and no `Co-Authored-By` line:
  `Claude-Session: https://claude.ai/code/session_01TXFTEZ2UgiHcmCYE5TCKUF`

## Review Focus

1. **A link typed outside the safe text format** (the Facebook link, the hero's button targets, the map location) carrying `javascript:`, `data:` or another scheme. Expected: refused at save in words; the map location is stored as a place name and only ever built into a Google Maps embed URL by the code. Pinned in W9 (`PageContentTest`).
2. **Content left hidden by scroll-reveal** when `main.js` is blocked, fails, or JavaScript is off. Expected: everything visible within a moment (the testimonial quotes included), while with `main.js` working a block below the fold still fades in on scroll. Pinned in W2 (the script guard test) and checked in a browser in W13.
3. **Plain text pasted into the article box from Word, Google Docs or an email** (lines indented by spaces or tabs, numbered lines, bullet glyphs, backticks, a `#` at a line's start). Expected: every word survives as paragraphs and lists, a single line break stays a line break, and a long article is never cut short; only formatting beyond the safe set is lost. Pinned in W3 (`SafeTextTest`).
4. **An event on its last day, or spanning several days, near midnight.** Expected: it shows under upcoming until its last day has passed in the school's time zone (`SchoolClock::today()`), never by UTC. Pinned in W7 (`PublicEventsTest`).
5. **The old public address of a photo after its item is unpublished, deleted or replaced.** Expected: the copies are gone from the public disk (so the static address answers 404) once the item is unpublished or deleted; a page photo replaced in a draft keeps the old photo's copies until the draft is published, then they are removed. A post's cover and a person's photo lose their copies when replaced or removed. Tests assert on the public disk, not on an HTTP request (the address is a static file). Pinned in W4 (`PublicPhotosTest`), W6 (`PostsTest`), W7 (`EventsTest`), W8 (`GalleryTest`), W9 (`PageDraftTest`) and W10 (`PeopleTest`).

---

## Plan notes: where the design met the code

Each is a ruling for the ledger (`.superpowers/sdd/2026-12-10-school-website/ledger.md`), with its cost if wrong, for the owner to confirm at the end.

| # | Conflict | Resolution | Cost if wrong |
|---|----------|-----------|---------------|
| N1 | The design keeps the domain in a school setting `website.domain`, but `school_settings` is under RLS: a request cannot read it before it knows the school, and ARCH §2.4 allows no sixth cross-school function. | A unique nullable column on the global `schools` row, `website_domain`, set by the platform owner (`Platform\Owner\Actions\SetWebsiteDomain`, beside the SMS cap, as ARCH §8.3 did for `sms_monthly_cap`). Pointing the domain is an operator act at go-live anyway. | Low: a school asks the owner to change its domain. |
| N2 | `/site/{school:slug}`: any route with a `school` parameter is a staff tenant route to the guard rails (`RouteWalker::schoolRoutes`). | The parameter is `{site}` (a slug), as `school.login` uses `{schoolSlug}`. | None. |
| N3 | Module `Routes/web.php` files load inside the staff `/s/{school:slug}` group, and `/` redirects to `/schools`. | Public routes live in the module's `Routes/public.php`, loaded at the top of `routes/web.php` twice: a host group (`Route::domain('{websiteHost}')`, its pattern any host except a staff host) and a `/site/{site}` group. Staff hosts keep `/`, `/login` and `/s/...` exactly as today; on a school's domain every route of `routes/web.php` is the site's (see N26 for the routes registered elsewhere). Staff hosts: `config('sites.staff_hosts')`, the env value `STAFF_HOSTS` (comma separated) merged with the `APP_URL` host, `localhost` and `127.0.0.1`; any IP-literal host is a staff host (a phone on the LAN). | Low: a staff host missing from `STAFF_HOSTS` would show a 404 site; the ROADMAP go-live line (W12) says to list every staff address before pointing the domain. |
| N4 | The emailed notice: `Notifier` is SMS only, `Recipient` holds a +975 mobile, and modules never reach a channel (ARCH §8.3). | W5 builds the email channel in Platform: `Notifier::email()`, a `SendEmailDelivery` job on the notifications queue, a delivery row per email. It also serves Stage 1A's "fee reminders by email". | Low. |
| N5 | `files` is insert-only (Fact) with `Keep` retention on a private disk; `ImageReencoder` does not resize. | The private original stays for ever (never served publicly). "Removes its photos from the public area" means its resized copies: `PublicImages` deletes them. A draft's photos are never copied to the public disk; preview shows them through signed private links. | Low: originals of deleted items use storage. A browser or proxy that already fetched a public copy keeps it for up to a year (`immutable`), and the copy's address shows the school's id. |
| N6 | The design deletes posts, events, albums, photos, people and FAQ items; ARCH §3.4 and owner decision O12 say no screen deletes a row. | Controller's ruling, 2026-12-10, pending the owner's confirmation: website content (posts, events, albums, photos, people, page list items) may be deleted from its screens, as an exception to "no delete" for website content only; each delete asks to confirm and is audited as `.deleted` (the content tables are Config class). Messages are Master and never deleted (marked handled). Stored original files (`files` rows and their objects) are never deleted: deleting a photo deletes its `website_photos` row and its public copies only. Nothing else gains a delete. | Medium if the owner meant "unpublish": then the delete actions become archive. |
| N7 | The banned-word scan reads every file under `app`, `resources`, `database`, `lang`, `tests`, `routes`, `config`, `bootstrap`; the demo's HTML holds the banned word five times. | The raw frozen copy lives at the repo root in `website-demo/` (outside every scanned directory), byte for byte. The rewordings live in the extracted starting content (`app/Modules/Website/StartingContent/`). | None. |
| N8 | `main.js` cannot stay untouched: its demo-form handler blocks submit; its news filter is client-side but the list is paged; its calendar reads one `data-date` but events span days; `.js .reveal` hides content if the script never runs. | `public/website-assets/js/main.js` is the demo's file with four changes and nothing else: (1) the demo-form block becomes required-field marking that lets a valid form submit (W11); (2) the news-filter block is removed, tabs are links (W6); (3) the calendar reads `data-end` when present: `is-past` uses the last day, every day of a range is marked, and the starting month is that of the first event whose last day is today or later (W7); (4) its last line sets `window.__siteReady = true`, read by the layout's script guard (W2). The stylesheet keeps the demo's rules; tabs reuse `.tab`, the pager two `.more-link` links ("Newer", "Older"), a server-side field error a `.form-note` under the field with `.invalid` and `aria-invalid="true"` on the input; any rule the demo lacks (the reduced-motion rule, the honeypot, anything else) goes in one marked block at the end of `styles.css`, listed in the ledger and checked in W13. | Low. |
| N9 | "Only this school for now", yet `/site/{slug}` would answer for any slug. | `website` is a switchable module with a start page (`website.start`); public routes carry `module:website`, so a school that has not switched it on answers the same 404 as an unknown slug. Switching on from the start page loads the starting content (W12); the school admin can also switch it on from the Settings modules screen, which loads nothing, so the start page then offers the load and every page renders empty sections meanwhile (W9). | Low: another school switching it on gets Nazhoen's starting content to replace. |
| N10 | The owner's no-em-dash rule applies to the demo's public text. | Each em dash is rewritten by hand in the starting content: a colon after a bold label ("**Real-world projects**: learning happens..."), otherwise a comma, a colon or a new sentence as the sentence reads best; never an en dash or a hyphen standing in for it. The page titles become "Nazhoen Pelri School: ...". En dashes in ranges and in "Parent–facilitator" stay. | None. |
| N11 | The demo has one "Email or phone" field. | One field on the form; stored in two columns, `email` and `phone`, exactly one set (CHECK). A phone is any number a visitor types (`Phone::normalizeAny`, CHECK `Phone::STORED_ANY_PATTERN`), as suppliers' landlines got their own pattern; see N23 for a foreign number typed without a country code. | None. |
| N12 | The demo references `assets/img/academies/fine-arts.jpg`, which is not in the folder. | The import leaves that slot empty: the public card shows without a photo, the preview shows the striped placeholder. Go-live checklist: get the photo. | None. |
| N13 | The project rule gives a task its own review only where money is posted or the month close is decided. | By the caller's instruction, W2, W3, W4 and W11 (public routes and tenancy, the safe text format, the public photo area, the forms) also get a per-task review, and by the controller's call W9 (link boxes and page-photo publish and withdraw). Recorded as a ruling. | Time only. |
| N14 | Page sections hold photos in a fixed set of boxes, some inside lists (quote portraits). | Page content is `jsonb` (published and draft) validated against `PageSchema`; a photo box stores a `website_photos` id, checked on save to be a photo of this school (under RLS). A missing photo renders as an empty slot. | Low: a dangling id shows the section without its photo, never another school's photo (RLS). |
| N15 | The site's logo is the demo's file, and the design lists no logo box. | The logo is a photo box `site.logo` in Contact and footer, imported from the demo. | None. |
| N16 | "The school's website contact email" has no setting. | It is the Contact and footer page's email box; no new setting. | None. |
| N17 | The demo has no page per event, but events need Open Graph tags and sitemap entries. | One event page, `/events/{slug}`, in the article page's markup (page head, cover photo, note, write-up, photos). | None. |
| N18 | The demo's fonts load from Google Fonts. | Kept as in the demo (look is binding). | Low: a privacy note for later. |
| N19 | News is "newest first, paged" with the demo's tabs. | Tabs are links (`?kind=vacancy`), styled with the demo's `.tab.current`, `aria-current="page"`; 10 posts a page with the demo's markup for rows. | None. |
| N20 | The roles feature turns roles into per-school data and syncs new manifest permissions. | `website.manage` is declared and granted the normal manifest way only; this plan calls nothing of the roles feature and declares no `roleRules` (the permission is in no money pair). It touches that feature in one place: when the roles plan has landed, its Roles screen needs the group label `settings.roles.group.website` ("School website") in `lang/en.json` (W1). If the roles plan has landed first, its `SyncRolesAfterMigrating` listener grants `website.manage` to every school's built-in principal and school admin when W1 runs `php artisan migrate` (or `php artisan roles:sync` by hand); W1's grant test reads `PermissionRegistry`'s defaults, and W1 adds one gate-level check through `ActsInSchool::userWithRole`, which holds before and after that feature. | None. |
| N21 | The forms post inside the `web` group, so CSRF applies, and the framework skips the check while tests run. | Both forms carry `@csrf`; the public pages keep the `web` group (session, flashed errors, old input). Every anonymous visitor gets a session row (`SESSION_DRIVER=database`). | Low: session rows from crawlers, cleared by the session lottery. |
| N22 | `ScreenPermissionsTest` reports a row action whose permission equals its screen's route permission unless the permission is in `ScreenPermissions::SETUP_SCREEN_PERMISSIONS`, and every website list acts under `website.manage`. | `website.manage` joins `SETUP_SCREEN_PERMISSIONS` (W6) with the docblock clause "the website screens, which only their editors open". This fits the list's stated rule ("a permission joins this list only for a screen no viewer should open"); it does not loosen it. | Low: if a view-only website role is wanted later, the permission splits and leaves the list. |
| N23 | The design says the forms accept any number a visitor types; a foreign number typed without `+` or `00` (a ten digit Indian mobile) has no country code to read. | (changed 2026-12-12 by WR104, owner decision) `normalizeAny` keeps 9 to 15 digits typed without a country code as typed (digits only, no `+`); 7 or 8 digits typed without one that are not a Bhutan mobile or landline are refused (`reach|website.form.reach_check_number`, "Check the number or add the country code."); `STORED_ANY_PATTERN = '^\+?[0-9]{7,15}$'` unchanged. | Low: staff may have to guess the country of a 9 to 15 digit number kept as typed; a visitor from abroad with a 7 or 8 digit number must add the country code (WR104), and a number written with `+975` or `00975` that is not a Bhutan number is refused the same way (WR107). |
| N24 | A honeypot that throws the message away loses a real parent's enquiry when a browser fills the field. | The field is `office_note` (no autofill meaning; renamed from `nps_office_note` at the phase W2 end, so no school's initials are in it), hidden by an inline off-screen style. A filled honeypot stores the message with `suspected_spam = true`, queues no email and does not count among the "not emailed" messages; the Messages list hides such rows behind a "Possible spam" filter. Like every message they are never deleted (N6). | Low: spam rows kept for ever, bounded by the rate limit (20 a day per IP). |
| N25 | Keying the form limit by host or slug plus IP lets one sender double the allowance by using both addresses. | `website.forms` is keyed by the IP alone: 3 a minute and 20 a day. | Low: visitors behind one mobile-carrier address share the allowance; a failed validation counts as a try. |
| N26 | `/api/*`, `/up` and Livewire's own routes are registered outside `routes/web.php`, so they still answer on a school's domain. | Accepted: each needs a token or a staff session, or shows no school data (`/up`). A test pins that `GET /up` on a school's domain carries no school name, and `/login` there is the site's 404 (W2). | Low: a curious visitor sees the health check or an API problem response on the school's domain. |
| N27 | A refusal raised by middleware (419, 429, 413) or a 404 before the school is known (unknown host or slug, inactive school, website off) would show the framework's bare page, and 429 comes before `SetPublicSchool`. | A standalone `public/refused.blade.php` in the site's stylesheet that reads no school content (page head, one line, a link to the site's home worked out from the request). `WebsiteServiceProvider` registers the renderer with `ExceptionHandler::renderable()` (so Platform names no module view), for any request `PublicHosts::isSiteRequest()` recognises (not a staff host, or a path under `site/`), whether or not a route matched. A draft or unknown slug inside a controller renders the full `not-found` page instead. | Low: the refusal page shows no school name or logo. |
| N28 | About 8 MB of starting photos under `app/` would be stored twice in git and scanned as text by the banned-word scan on every run. | `LoadStartingContent` reads the photos from `config('sites.starting_photos')` (env `WEBSITE_STARTING_PHOTOS`, default `base_path('../website-demo/assets')`); a missing root leaves every photo box empty (N12's rule). | Medium if the production deploy ships only `backend/`: the school's site starts without photos unless the path is set; the go-live line (W12) says so. |
| N29 | PHP's `max_file_uploads` defaults to 20 and the whole batch is one request under `post_max_size`. | At most 20 photos in one upload (`photos|website.photos.too_many`). The go-live line names the server's `upload_max_filesize 12M`, `post_max_size 256M`, `max_file_uploads 20`. | Low: an editor uploads a large event in two goes. |
| N30 | The web server serves `backend/public/robots.txt` before PHP, and the same pages answer under `/site/{slug}` on the staff host once the domain is pointed. | `backend/public/robots.txt` is deleted; the staff host answers `/robots.txt` with `Disallow: /` from `routes/web.php`; the school's domain answers `/robots.txt` (naming the sitemap) and `/sitemap.xml`, which render the `not-found` page in `slug` mode. `slug` pages carry `noindex`, `host` pages a canonical link. | Low: before the domain is pointed, search engines index nothing of the site. |
| N31 | `symfony/html-sanitizer` cuts its input at a default maximum length, without saying so; the HTML made from a 20,000 character source is longer than the source. | `SafeText::MAX_HTML_BYTES = 200_000`, set explicitly with `withMaxInputLength(SafeText::MAX_HTML_BYTES)`: ten bytes per source character. That covers ordinary growth (a `"` becomes `&quot;`, a line break `<br />` and a new line, a Dzongkha letter is three bytes in UTF-8, plus the tags) but not the worst case (corrected at the phase W1 end, from the W3 build and review): a web address typed in Dzongkha is shown twice, percent-encoded in the link (nine bytes a letter) and as its words (three), so it grows by about 12 bytes a character, and a 20,000 character source of it passes the limit. `fromSource` checks the parsed HTML, and the cleaned HTML again, and refuses text over the limit in words rather than let the sanitizer cut it: over-limit text is refused, never cut. The package's default and the method's name are checked at build. | Low: an article of extreme shape is refused in words, never cut short. |

**Pre-build verification (2026-12-10).** Fable's verification (`2026-12-10-school-website-verify.md`) is applied into the tasks below: every Important (I1 to I15) and every Minor (M1 to M16). None was left out. The new judgment calls are N21 to N31; N6 now carries the controller's ruling on deletes, pending the owner.

---

## File Structure

```
website-demo/                                  frozen raw copy of the demo (W1): *.html, css/, js/, assets/ (no _originals)
backend/
  config/sites.php                             staff_hosts (W2), starting_photos (W12)
  config/files.php, config/filesystems.php     public_disk (env WEBSITE_DISK, default `website`), its disk and storage link (W4)
  database/migrations/{build day}_000001_add_website_domain_to_schools.php     (W2)
  public/website-assets/css/styles.css, public/website-assets/js/main.js                          (W1 copy, W2 changes)
  public/robots.txt                            deleted (W12)
  .gitignore                                   gains /public/website-media (W4)
  routes/web.php                               public groups at the top (W2), staff-host /robots.txt (W12)
  app/Platform/
    Tenancy/Http/SetPublicSchool.php, Tenancy/PublicHosts.php                 (W2; a new Http/ directory: only Platform\Tenancy may set the school)
    Owner/Actions/SetWebsiteDomain.php, Owner/Livewire/Schools.php            (W2)
    Files/PublicImages.php, Files/ImageReencoder.php (resize), Files/FileStore.php (putImage)   (W4)
    Notifications/{Notifier,Recipient}.php, Channels/EmailChannel.php,
      Jobs/SendEmailDelivery.php, Mail/NoticeMail.php                         (W5)
    Identity/Phone.php (normalizeAny, STORED_ANY_PATTERN)                     (W11)
    Ui/NavItem.php (group `website`)                                          (W1)
  app/Modules/Website/
    module.php, WebsiteServiceProvider.php, WebsitePermission.php
    PostKind.php, EventType.php, PublishStatus.php, PageKey.php, MessageKind.php
    Models/{WebsitePost,WebsiteEvent,WebsiteAlbum,WebsitePhoto,WebsitePeopleGroup,WebsitePerson,WebsitePage,WebsiteMessage}.php
    Database/Migrations/*, Database/Factories/*
    Text/SafeText.php                                                         (W3)
    Photos/{PublicPhotos,PhotoUrls}.php, Jobs/WritePhotoRenditions.php        (W4)
    Pages/{PageSchema,PageContent}.php                                        (W9)
    Site/{SiteContext,SiteUrls}.php                                           (W2)
    Queries/PublicSite.php                                                    (W2, extended per task)
    Actions/*                                                                 (per task)
    Http/Public/*, Http/Preview/*                                             (W2, per task)
    Livewire/*                                                                (per task)
    StartingContent/StartingContent.php (photos read from website-demo/assets at load, N28)   (W12)
    Routes/web.php (staff), Routes/public.php (public)
    Resources/views/{public,components,livewire}/**
  tests/Modules/Website/*, tests/Platform/{Tenancy,Files,Notifications,Owner}/*, tests/GuardRails/PublicSiteRoutesTest.php
docs/ARCHITECTURE.md (§8.1, §2.3 note, §1.6 note), docs/ROADMAP.md (Stage 1A line), docs/HANDOFF.md
```

## Data model

All tables are tenant tables; all class Config (audited, `Auditable`) but `website_messages` (Master, audited). Migrations in `app/Modules/Website/Database/Migrations/`, dated on the build day (they then sort after the roles plan's `2026_12_10` ones whichever lands first), created in this order so no foreign key is circular.

| Table | Columns (beyond `tenant()`) | Constraints |
|-------|------------------------------|-------------|
| `website_albums` (W4) | `name` text, `position` int | unique(school_id, name) |
| `website_events` (W4) | `title`, `slug` text; `starts_on` date; `ends_on` date null; `starts_at` time null (null: all day); `place` text null; `type` enum `EventType` (`school`, `parents`, `academic`, `holiday`); `note` text null; `write_up_source`, `write_up_html` text null; `status` enum `PublishStatus` (`draft`, `published`); `published_at` timestamptz null | unique(school_id, slug); CHECK `ends_on is null or ends_on >= starts_on`; CHECK `(status = 'published') = (published_at is not null)` |
| `website_photos` (W4) | `file_id` → `files`; `album_id` → albums null; `event_id` → events null; `alt` text; `caption` text null; `position` int; `is_cover` bool; `public` bool (should have public copies); `public_at` timestamptz null (copies written); `extension` text | CHECK `num_nonnulls(album_id, event_id) <= 1`; partial unique (school_id, album_id) and (school_id, event_id) where `is_cover` |
| `website_posts` (W6) | `kind` enum `PostKind` (`news`, `notice`, `circular`, `vacancy`); `title`, `slug`; `shown_on` date; `summary` text; `body_source`, `body_html` text; `cover_photo_id` → photos null; `job_type` text null; `apply_by` date null; `status`; `published_at` | unique(school_id, slug); CHECK job_type and apply_by null unless `kind = 'vacancy'`; the status CHECK above |
| `website_people_groups` (W10) | `name`, `position` | |
| `website_people` (W10) | `group_id` → groups; `name` text null (null: hidden from the public); `role` text; `photo_id` → photos null; `position` | |
| `website_pages` (W9) | `key` enum `PageKey` (`home`, `about`, `academics`, `admissions`, `events`, `news`, `gallery`, `contact`, `site`); `published` jsonb; `draft` jsonb null; `published_at` timestamptz | unique(school_id, key) |
| `website_messages` (W11) | `kind` enum `MessageKind` (`enquiry`, `contact`); `name`; `email` text null; `phone` text null; `child_name`, `grade` text null; `message` text; `noticed` bool (an email notice was queued); `suspected_spam` bool default false (the honeypot was filled, N24); `handled_at` timestamptz null; `handled_by_user_id` → users null; `handled_note` text null | CHECK `num_nonnulls(email, phone) = 1`; email lowercase, no whitespace; phone `~ Phone::STORED_ANY_PATTERN`; CHECK `not (suspected_spam and noticed)`; CHECK child fields null unless enquiry; index (school_id, created_at) |

Morph-map aliases (`Relation::morphMap` in the provider): `website.post`, `website.event`, `website.album`, `website.photo`, `website.people_group`, `website.person`, `website.page`, `website.message`.

## Demo to views

The public views keep the demo's classes, element structure and order. Each demo block maps to one view or component under `app/Modules/Website/Resources/views/` (anonymous components registered as `site`, so `<x-site::photo>`):

| Demo block (file: section) | View or component | Data |
|-----|-----|-----|
| every page: `head`, `.site-header`, `.site-footer`, closing script | `public/layout.blade.php` (slots: title, description, og, active nav, main) | `site` page content (logo, footer line, email, Facebook, address); `SiteUrls` |
| `.page-head` (eyebrow, h1, `.page-sub`) | `components/page-head.blade.php` | the page's content |
| `.photo` with inline `background-image` | `components/photo.blade.php` (`photo`, `width`, `label`, `class`, `round`) | `SiteUrls::photo()`; omitted when null in public, striped placeholder in preview. A real photo renders with class `has-img` and no `data-label` (the demo's `.photo::after` pill would otherwise show with JavaScript off); the preview placeholder renders `data-label` and no background |
| index: `section.hero` | inside `public/home.blade.php` | the hero photo is a `background-image` on `section.hero` with the demo's gradient over it; the gradient alone when the photo is empty |
| index: hero, stats, quotes carousel, why split, academies cards, events and news columns, mosaic, cta band | `public/home.blade.php` | `home` content; `PublicSite::upcomingEvents(3)`, `latestPosts(3)`, `albumCovers(3)` |
| about: story split, principal's welcome, people groups | `public/about.blade.php`, `components/person.blade.php` | `about` content; `PublicSite::peopleGroups()` |
| academics: PBE steps, clusters, academies cards, cta band | `public/academics.blade.php` | `academics` content |
| admissions: steps, documents, FAQ `details`, `#inquiry` form | `public/admissions.blade.php`, `components/enquiry-form.blade.php` | `admissions` content; old input and errors |
| events: calendar shell, `#event-list` rows, `#past-events` grid | `public/events.blade.php`, `components/event-row.blade.php`, `components/past-event.blade.php` | `PublicSite::upcomingEvents()`, `pastEvents()` |
| (new, N17) one event | `public/event.blade.php` in the article markup | `PublicSite::event($slug)` |
| news: filter tabs, `#news-list` rows | `public/news.blade.php`, `components/news-row.blade.php`, `components/pager.blade.php` | `PublicSite::posts($kind, $page)` |
| article | `public/article.blade.php` | `PublicSite::post($slug)` |
| gallery: album sections, `dialog.lightbox` | `public/gallery.blade.php`, `components/album.blade.php`, `components/lightbox.blade.php` | `PublicSite::albums()` |
| contact: map frame, contact list, quick message form | `public/contact.blade.php`, `components/contact-form.blade.php` | `contact` and `site` content |
| (new) not found | `public/not-found.blade.php` (page head and a link home) | |
| (new, N27) refused | `public/refused.blade.php` (standalone: the site's stylesheet, page head, one line, a link to the site's home) | no school content; lines `website.public.refused.not_found`, `.expired`, `.too_many`, `.too_large` |

The two `<noscript>` "This demo form needs JavaScript" notes are removed. Each page's closing band button target is fixed in its view (Home: `enquiry`; About: `contact`; Academics: `gallery`); the section headings "Upcoming events", "News & updates", "Life at NPS" and the nav and footer link labels are fixed text through `__()`, not page boxes.

Staff views use the UI kit only, under `Resources/views/livewire/`.

---

## Phase W1: foundations and content (Tasks W1 to W8)

### Task W1: the Website module, its permission and start page, and the frozen demo copy

**Per-task review:** no (whole-phase review).

**Files:**
- Create: `website-demo/` (copy), `backend/public/website-assets/css/styles.css`, `backend/public/website-assets/js/main.js` (byte copies for now).
- Create in `app/Modules/Website/`: `module.php`, `WebsiteServiceProvider.php`, `WebsitePermission.php`, `Actions/SwitchWebsiteOn.php`, `Livewire/Start.php` + view, `Routes/web.php`.
- Modify: `app/Platform/Ui/NavItem.php` (GROUPS gains `website`, before `settings`), `lang/en.json` (`permission.website.manage`, `ui.nav.group.website`, and, when the roles plan has landed, `settings.roles.group.website` "School website", N20), `tests/GuardRails/ScreenPermissionsTest.php` (pinned forms list gains `Start`), `tests/Platform/Authorization/PermissionRegistryTest.php` (the pinned map: `school_admin` and `principal` gain `website.manage`; the key list gains it).
- Test: `tests/Modules/Website/WebsiteModuleTest.php`.

**Interfaces:**
- Produces:
  - Manifest: `key 'website'`, `tier 'feature'`, `dependsOn []`, `permissions ['website.manage' => 'permission.website.manage']`, `roleGrants ['principal' => ['website.manage'], 'school_admin' => ['website.manage']]`, `notifications ['website.new_message' => ['channels' => ['email']]]`, `switch ['setupPermission' => 'website.manage', 'startRoute' => 'website.start']`, nav `['group' => 'website', 'route' => 'website.start', 'labelKey' => 'website.nav.website', 'icon' => 'list', 'permission' => 'website.manage', 'active' => ['website.*']]`.
  - `WebsitePermission::MANAGE = 'website.manage'`.
  - `SwitchWebsiteOn::handle(): void`: `AccessContext::require(MANAGE)`, then `SwitchModule::switchOnAtSetup('website')`. W12 adds the starting-content load.
  - Route `/s/{school:slug}/website/start` (`website.start`, `can:website.manage`, no `module:`); every other staff route of the module is under prefix `website`, names `website.*`, middleware `['can:website.manage', 'module:website']`.

- [ ] **Step 1: Freeze the demo.** From `/Users/sam/Desktop/Sam/web/nazhoen`, copy `*.html`, `css/`, `js/`, `assets/` into `/Users/sam/Desktop/Sam/dev/SMS/website-demo/`, excluding `assets/img/_originals/`, `.DS_Store` files and everything else (screenshots, `.git`, `docs`, `scripts`). Read-only source: never write to the demo folder. Copy `css/styles.css` and `js/main.js` to `backend/public/website-assets/`. Record the demo's `git rev-parse HEAD` and `git status --short` in the ledger.
- [ ] **Step 2: Write the failing tests.**

```php
it('declares website.manage and grants it to the principal and the school admin only', function () {
    $registry = app(PermissionRegistry::class);
    foreach (Role::cases() as $role) {
        expect($registry->allows($role, 'website.manage'))
            ->toBe(in_array($role, [Role::Principal, Role::SchoolAdmin], true));
    }
});
it('lets a principal through the website.manage gate and refuses a facilitator');   // ActsInSchool::userWithRole, Gate::allows
it('switches the website on from its start page');                     // school admin: SchoolModules::isOn('website')
it('refuses the start page to a facilitator and an accountant');       // 403
it('shows the Website menu entry only to holders of website.manage');
it('imports nothing from another module');                             // ArchitectureRules canary, as the Payables one (ArchitectureTest:843)
it('labels the permission and the menu group in lang/en.json');         // permission.website.manage, ui.nav.group.website
```

- [ ] **Step 3: Run** `cd backend && composer test -- tests/Modules/Website/WebsiteModuleTest.php`. Expected: FAIL (module missing).
- [ ] **Step 4: Implement** the files above. If the roles plan has landed, run `php artisan migrate --database=pgsql_owner` on the dev database so its sync grants `website.manage`.
- [ ] **Step 5: Light gates.** `cd backend && composer test -- --parallel && composer analyse && vendor/bin/pint --test && npm run build`. Expected: PASS.
- [ ] **Step 6: Commit** `feat(website): the Website module, website.manage and its start page; the demo frozen into website-demo/`.

---

### Task W2: public routing and tenancy, the public layout, and the preview gate

**Per-task review:** yes (public routes and tenancy).

**Files:**
- Create: `config/sites.php`, `database/migrations/{build day}_000001_add_website_domain_to_schools.php`, `app/Platform/Tenancy/PublicHosts.php`, `app/Platform/Tenancy/Http/SetPublicSchool.php`, `app/Platform/Owner/Actions/SetWebsiteDomain.php`.
- Create in `app/Modules/Website/`: `Routes/public.php`, `Site/{SiteContext,SiteUrls}.php`, `Queries/PublicSite.php`, `Http/Public/{SitePages,NotFound}.php`, `Resources/views/public/{layout,home,not-found,refused}.blade.php`, `components/{page-head,photo}.blade.php`.
- Modify: `routes/web.php` (public groups first), `bootstrap/app.php` (alias `school.public`; `prependToPriorityList(SubstituteBindings::class, SetPublicSchool::class)`), `app/Platform/Tenancy/Models/School.php` (`website_domain` property, fillable no; written by the Action only), `app/Platform/Owner/Livewire/Schools.php` + view (a Website domain field beside the SMS cap), `public/website-assets/js/main.js` (the ready flag, N8 change 4), `public/website-assets/css/styles.css` (the reduced-motion rule, in the marked block), `WebsiteServiceProvider.php` (the refusal renderer, N27), `lang/en.json`, `docs/ARCHITECTURE.md` (§2.3: the public website requests; §1.6: the staff hosts), `tests/GuardRails/ScreenPermissionsTest.php` (the owner screen's new save, if its owner walk pins saves), `tests/GuardRails/ArchitectureTest.php` (the `PublicSite` rule).
- Test: `tests/Platform/Tenancy/SetPublicSchoolTest.php`, `tests/Platform/Owner/SetWebsiteDomainTest.php`, `tests/Modules/Website/PublicRoutingTest.php`, `tests/GuardRails/PublicSiteRoutesTest.php`; helper `tests/Support/Website.php`; a fixture public route file under `tests/Fixtures/` for the canary.

**Interfaces:**
- Consumes: `CurrentSchool`, `SchoolModules`, `RequireModule` (`module:website`), the W1 manifest.
- Produces:
  - `schools.website_domain` text null, unique, CHECK `website_domain ~ '^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$'`.
  - `SetWebsiteDomain::handle(School $school, ?string $domain): void`: `EnsurePlatformOwner::authorize()`; trims, lowercases, drops a scheme, a path and a leading `www.`; refuses `domain|owner.schools.domain_invalid`, `domain|owner.schools.domain_taken`, and a staff host (`domain|owner.schools.domain_staff_host`); audited in `platform_audit_events` as `SetSmsCap` is.
  - `config/sites.php`: `staff_hosts` (N3: `STAFF_HOSTS` merged with the `APP_URL` host, `localhost`, `127.0.0.1`).
  - `PublicHosts::isStaffHost(string $host): bool` (a listed host or any IPv4 or bracketed IPv6 literal), `PublicHosts::pattern(): string` (route `where` regex: any host but a staff host, IP literals excluded), `PublicHosts::isSiteRequest(Request $request): bool` (not a staff host, or a path under `site/`; needs no matched route), `PublicHosts::schoolFor(string $host): ?School` (lowercased, a leading `www.` dropped, active schools only; one indexed query, no cross-request cache).
  - `SetPublicSchool` (`school.public`): resolves the school from route parameter `site` (slug, active) or else the `websiteHost` parameter; with none answers 404; sets `CurrentSchool` outside any transaction and clears it when the request terminates (as `SetSchoolTenant` does); binds `SiteContext`; no user, no `AccessContext`. Then it calls `URL::defaults(['websiteHost' => $host])` or `URL::defaults(['site' => $slug])` and `$route->forgetParameter('websiteHost')` and `forgetParameter('site')`: Laravel hands route parameters to a controller by position (`ControllerDispatcher::resolveParameters`, `array_values`), so without this `show(string $slug)` would receive the host.
  - `routes/web.php`, first lines: `foreach (app(ModuleList::class)->routeFiles('public.php') as $module => $file)`, `Route::domain('{websiteHost}')->where(['websiteHost' => PublicHosts::pattern()])->middleware(['school.public', "module:{$module}"])->name('site.host.')->group($file)` and `Route::prefix('site/{site}')->middleware([...same])->name('site.slug.')->group($file)`, so Platform names no module. Both groups stay inside the `web` middleware group (session, CSRF, flashed errors and old input; N21). `Routes/public.php` holds `GET /` (`home`) now; later tasks add theirs; a last `GET /{path}` with `where('path', '.*')` (`missing`) renders `not-found` with 404. A draft or unknown slug inside a controller also renders `not-found` with 404 (never a bare `abort(404)`).
  - The refusal renderer (N27): `WebsiteServiceProvider` registers `ExceptionHandler::renderable()` for an `HttpException` with status 404, 419, 429 or 413 on a request `PublicHosts::isSiteRequest()` accepts, rendering `public/refused` with the same status and the line for it; it reads no school content, so it works before `SetPublicSchool` has run (429 from `throttle`, 413 from `ValidatePostSize`) and gives the four "same 404" cases one identical page.
  - `SiteContext` (readonly): `School $school`, `string $mode` (`host`, `slug` or `preview`), `bool $preview`.
  - `SiteUrls::base(): string` (empty on the host, `/site/{slug}` in slug mode; W3's safe-text component prefixes root-relative links with it), `SiteUrls::to(string $name, array $parameters = []): string` (`site.host.{name}` or `site.slug.{name}`, the host or slug filled by the URL defaults; in preview, where `SetPublicSchool` has not run and no URL defaults exist, it passes the host or the slug explicitly and links to the public URL of the same page on the school's domain if set, else `/site/{slug}`), `SiteUrls::absolute(string $name, array $parameters = []): string`. W4 adds `photo()`.
  - `PublicSite` (Queries): the only class public controllers read through; empty in W2 (the layout reads only `CurrentSchool`'s name until W9). Architecture rule: classes under `Website\Http\Public` may use, of the module, only `Queries\PublicSite`, `Site\*`, the enums and the model classes as types; nothing there calls `::query()`, `::find`, `::where` or `DB::`.
  - Preview gate: staff routes `GET /s/{school:slug}/website/preview/...` under `can:website.manage`, `module:website`, each rendering a public view with `SiteContext::preview = true`, a "Preview" ribbon (`website.preview.ribbon`), `<meta name="robots" content="noindex">` and the striped placeholders. Each content task adds its preview route.
  - The script guard in `public/layout.blade.php` (no CSS animation, so scroll-reveal looks as in the demo): the inline head script that adds the `js` class also sets a 3 second timer that removes `js` unless `window.__siteReady` is true; the `main.js` script tag carries `onerror="document.documentElement.classList.remove('js')"`; `main.js` sets `window.__siteReady = true` as its last line. Without `js`, every `.reveal` block and every testimonial `.quote` (hidden by the demo's `styles.css:270` until the carousel marks one `.current`) shows. The stylesheet's marked block holds only `@media (prefers-reduced-motion: reduce)` showing `.reveal` at once.

**Tests:**
```php
// PublicRoutingTest
it('serves the site of the school whose domain is the request host');            // get('http://nazhoen.test/')
it('serves the same site under /site/{slug} on the staff host');
it('drops www. from the host');
it('answers the same 404 to an unknown host, an unknown slug, an inactive school and a school with the website off');
it('keeps / redirecting to /schools and /login answering on the staff host');
it('serves nothing of the staff side on a school domain');                        // get('http://nazhoen.test/login') is the site's 404 page; /up carries no school name (N26)
it('treats STAFF_HOSTS entries and any IP-literal host as staff hosts');          // get('http://192.168.1.20/') redirects to /schools
it('renders the not-found page in the site design with status 404 for an unknown path');
it('sets the school for the request and leaves none set afterwards');
it('shows school A nothing of school B through either address');                  // B's slug under A's host answers 404
it('builds links for the mode it is in: root paths on the host, /site/{slug}/ paths otherwise');
// PublicSiteRoutesTest (guard rail)
it('lets public controllers read only through PublicSite (architecture rule), and catches one that queries a model (canary)');
it('runs every route that has school.public through module:website, and no route without school.public has the site parameter');
it('gives no public route auth, can: or school.web, and only GET, or POST with throttle');
it('lets only the Website module own public.php routes');
it('reports a public route that skips school.public (canary)');                   // a fixture route under tests/Fixtures
// SetWebsiteDomainTest
it('stores the domain lowercase without scheme, path or www.');
it('refuses a domain another school has, an invalid one and a staff host');
it('refuses anyone but the platform owner');
// Script guard (Review Focus 2)
it('the layout removes the js class when main.js fails or never finishes');      // onerror on the script tag, the 3 s timer reading window.__siteReady, main.js's last line sets it
it('carries the reduced-motion rule and no reveal animation in the stylesheet');
```

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Website/PublicRoutingTest.php tests/GuardRails/PublicSiteRoutesTest.php tests/Platform/Tenancy/SetPublicSchoolTest.php tests/Platform/Owner/SetWebsiteDomainTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.** The layout converts the demo's `head`, header and footer per the Demo to views table, asset links through `asset('website-assets/...')`, nav labels through `__('website.public.nav.*')`. The home page is a minimal placeholder (the page head with the school's name) until W9: no demo text goes under `app/` before W12's reworded starting content. Create `tests/Support/Website.php` (`siteUrl`). Migrate the dev database (additive).
- [ ] **Step 4: Light gates.** `cd backend && composer test -- --parallel && composer analyse && vendor/bin/pint --test && npm run build`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(website): public pages by the school's domain or /site/{slug}, with the school set for RLS`.

---

### Task W3: the safe text format

**Per-task review:** yes (the safe text format).

**Files:**
- Create: `app/Modules/Website/Text/SafeText.php`, `app/Modules/Website/Resources/views/components/safe-text.blade.php`.
- Modify: `composer.json` (`composer require symfony/html-sanitizer`), `tests/Support/MutationScope.php` (`App\Modules\Website\Text`).
- Test: `tests/Modules/Website/SafeTextTest.php`.

**Interfaces:**
- Produces:
  - `final readonly class SafeText { public string $source; public string $html; }`
  - `SafeText::fromSource(string $source): self`: what staff type, a small set of marks (blank line: new paragraph; `**bold**`; `*italic*`; `[words](https://...)`; a line starting `- `: bulleted list). Before parsing, the source is pre-processed line by line so pasted plain text cannot make other blocks: leading spaces and tabs are trimmed; a leading `#`, `>`, run of backticks, and a leading number followed by `.` or `)` are escaped with a backslash; a leading bullet glyph (`•`, `·`, `*`, `–`) and a space become `- `. Parsed with `league/commonmark` (`html_input: 'escape'`, `allow_unsafe_links: false`, soft line breaks rendered as `<br />`), then sanitized. Refuses over `SafeText::MAX_SOURCE = 20000` characters, and parsed HTML over `SafeText::MAX_HTML_BYTES = 200_000` bytes (N31), with `InvalidArgumentException` (Actions turn it into a `FieldError`).
  - `SafeText::clean(string $html): string`: the sanitizer alone, run again on every render of stored HTML (defence in depth). Config: `HtmlSanitizerConfig` with `withMaxInputLength(SafeText::MAX_HTML_BYTES)` set explicitly (the package's default cut is below a long article's HTML; its value and the method name are checked at build); `allowElement` for `p`, `strong`, `em`, `ul`, `li`, `br`, and `a` with `href` only; `allowLinkSchemes(['https', 'http', 'mailto'])`; `allowRelativeLinks()`, after which `SafeText` unwraps (keeps the words, drops the link) any `a` whose `href` is relative but not root-relative (`gallery`, `../x`) or protocol-relative (`//host`), so only `/gallery`, `/news/x` pass as relative; `forceAttribute('a', 'rel', 'noopener nofollow')`; `blockElement` (children kept) for `div`, `span`, `h1` to `h6`, `blockquote`, `ol`, `pre`, `code`, `b`, `i`, `u`, `section`, `article`, `font`, `table`, `tr`, `td`, `th`, `hr`; `dropElement` for `script`, `style`, `iframe`, `object`, `embed`, `form`, `img`, `svg`, `math`.
  - The block and drop lists stay in `clean()` as the second line of defence behind the pre-processing.
  - Rendering: Blade shows `SafeText::clean($stored)` with `{!! !!}` only through `components/safe-text.blade.php`, which prefixes a root-relative `href` with `SiteUrls::base()` so the link works in both address modes; no other `{!! !!}` in the module's views (a test greps).

**Tests:**
```php
it('keeps paragraphs, bold, italic, links and bulleted lists');
it('shows typed HTML as text, never as markup');                          // '<script>alert(1)</script>' becomes escaped text
it('removes javascript:, data: and vbscript: links but keeps their words');
it('strips every on* attribute and style from stored HTML on clean()');    // '<p onclick="x" style="...">' -> '<p>'
it('drops script, style, iframe, img and svg with their contents');
it('keeps every word of plain text pasted with indents, tabs, numbered lines, bullet glyphs and backticks');  // Review Focus 3: CommonMark makes pre, code and ol of these
it('makes only p and ul at the top level, and li only inside ul, from pasted text');   // the same pasted sample
it('keeps a single line break inside a paragraph as br');                 // an address typed on three lines
it('keeps the words of headings, numbered lists and pasted spans and divs in stored HTML on clean()');
it('refuses a source longer than 20,000 characters');
it('keeps the last word of a 20,000 character source made of quotes, line breaks and Dzongkha');   // N31: the worst growth in bytes, on fromSource and again on clean()
it('forces rel="noopener nofollow" on every link and keeps root-relative and mailto links');
it('drops the link but keeps the words of a relative link that is not root-relative, and of //host');   // '[gallery](gallery)' -> 'gallery'
it('opens the gallery from an article link to /gallery in both address modes');   // dataset site modes: href is /gallery or /site/{slug}/gallery
it('leaves no {!! !!} in the Website views but the safe-text component');
```

- [ ] **Step 1: Write the failing tests.**
- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Website/SafeTextTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement**; `composer require symfony/html-sanitizer` (no constraint).
- [ ] **Step 4: Light gates.** `cd backend && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(website): the safe text format for articles and page text`.

---

### Task W4: website photos and the public photo area

**Per-task review:** yes (the public photo area).

**Files:**
- Create: `app/Platform/Files/PublicImages.php`.
- Modify: `app/Platform/Files/FileStore.php` (`putImage`), `app/Platform/Files/ImageReencoder.php` (`resize`), `config/files.php` (`public_disk` => `env('WEBSITE_DISK', 'website')`, switchable as `files.disk` is), `config/filesystems.php` (disk `website`: local, root `storage_path('app/website')`, `visibility public`; `links` gains `public_path('website-media')`), `backend/.gitignore` (`/public/website-media`), `docs/ARCHITECTURE.md` §8.1 and §3.4 (amendments, below), `app/Modules/Website/Site/SiteUrls.php` (`photo`), `WebsiteServiceProvider.php` (morph map).
- Create in `app/Modules/Website/`: `EventType.php`, `PublishStatus.php` (the events table needs both); migrations for `website_albums`, `website_events` (W7 adds its screens; the table is made here so photos can point at it) and `website_photos`; `Models/{WebsiteAlbum,WebsiteEvent,WebsitePhoto}.php` + factories; `Photos/{PublicPhotos,PhotoUrls}.php`; `Jobs/WritePhotoRenditions.php`; `Actions/{UploadPhotos,UploadPhoto,UpdatePhoto,ReorderPhotos,SetCoverPhoto,DeletePhoto}.php`.
- Test: `tests/Platform/Files/PublicImagesTest.php`, `tests/Modules/Website/PublicPhotosTest.php`, an `ArchitectureTest` rule.

**Interfaces:**
- Consumes: `FileStore::contents`, `FileStore::temporaryUrl`, `ImageReencoder`.
- Produces:
  - `FileStore::putImage(UploadedFile $file, string $module): StoredFile`: as `putUpload`, but a sniffed type `ImageReencoder::handles()` does not take is refused (`files.not_an_image`) before any object or `files` row is written. `UploadPhotos` and `UploadPhoto` call it; nothing in the module calls `putUpload`.
  - `ImageReencoder::resize(string $bytes, string $mime, int $maxWidth): string`: same format, at most `$maxWidth` wide, never upscaled, same pixel guard as `reencode`.
  - `PublicImages::WIDTHS = [480, 960, 1600]` (phone, laptop, lightbox). `PublicImages::put(StoredFile $source, string $photoId): void` writes `schools/{school_id}/website/{photo_id}/{width}.{ext}` on `config('files.public_disk')` with `CacheControl: public, max-age=31536000, immutable`; refuses (`LogicException`) a source that is not `image/jpeg`, `image/png` or `image/webp`, is not the current school's, or whose path is not under `schools/{school_id}/website/`. `PublicImages::url(string $schoolId, string $photoId, int $width, string $extension): string`: on the local disk built from the request's root (`url('website-media/...')`), so a photo on the school's domain loads from that domain and never shows the staff host; on a bucket from the disk's `url`. `PublicImages::delete(string $schoolId, string $photoId): void` (the whole folder).
  - `PublicPhotos::publish(WebsitePhoto $photo): void` sets `public = true` and dispatches `WritePhotoRenditions` after commit; `withdraw(WebsitePhoto $photo): void` sets `public = false`, `public_at = null` and deletes the copies after commit. `WritePhotoRenditions` (SchoolJob, default queue) locks the photo row, writes only while `public` is still true, then sets `public_at`; safe to run twice.
  - `PhotoUrls::public(WebsitePhoto $photo, int $width): ?string` (null until `public_at`), `PhotoUrls::preview(WebsitePhoto $photo): string` (`FileStore::temporaryUrl(..., inline: true)`). `SiteUrls::photo(?WebsitePhoto $photo, int $width): ?string` uses the first in public mode, the second in preview.
  - `EventType` (`school`, `parents`, `academic`, `holiday`) and `PublishStatus` (`draft`, `published`) string enums, with `label(): string` keys `website.event_type.*` and `website.status.*`.
  - ARCH §3.4 amendment (text, after "No delete button for anything"): "Exception, the school website (controller's ruling, 2026-12-10, pending the owner's confirmation; plan note N6): the website's own content (posts, events, albums, photos, people, page list items) is Config class and its screens may delete it, each delete confirmed and audited as `.deleted`. Website messages are never deleted. Stored original files are never deleted. Nothing else gains a delete."
  - `UploadPhotos::handle(list<UploadedFile> $files, ?WebsiteAlbum $album, ?WebsiteEvent $event, string $defaultAlt): list<WebsitePhoto>` (at most 20 a time, N29, `photos|website.photos.too_many`; a photo added to an album, or to an already published event, is published at once); `UploadPhoto::handle(UploadedFile $file, string $alt): WebsitePhoto` (a single box's photo, owned by nothing); `UpdatePhoto::handle(WebsitePhoto $photo, string $alt, ?string $caption)`; `ReorderPhotos::handle(list<string> $photoIds)` (one album's or event's); `SetCoverPhoto::handle(WebsitePhoto $photo)`; `DeletePhoto::handle(WebsitePhoto $photo)` (withdraws, deletes the `website_photos` row, never the `files` row or object (N6); refused while a post or person points at it, `photo|website.photos.in_use`; offered only in the album and event photo panels, never for a page box photo, whose rows W9's publish and discard tidy). Every Action requires `website.manage`; alt defaults to the item's title.
  - ARCH §8.1 amendment (text): "Website photos (owner's ruling, 2026-12-10). Photos a website editor uploads for the school's public site are also copied, resized, to a separate public disk (`files.public_disk`) at permanent, cacheable addresses `schools/{school_id}/website/{photo_id}/{width}.{ext}`. Only `Platform\Files\PublicImages` writes there, only re-encoded images of a website photo, and only while the item showing it is published; unpublishing or deleting the item removes the copies. In production the public disk is a public bucket (no local disk there, as for `files.disk`); development uses a local disk linked at `public/website-media`. The original stays private in `files` like every other file. Every other file stays private and is served as before."

**Tests:**
```php
// PublicImagesTest (Storage::fake on both disks)
it('writes three widths of a website photo and never upscales');
it('refuses a PDF, another school\'s file, and a file stored under another module');
it('deletes every width of a photo');
// guard rail, in ArchitectureTest
it('lets only Platform\Files\PublicImages name files.public_disk or the website disk');
it('keeps files.disk and files.public_disk different');                 // and FileStore never writes to the public disk
// PublicPhotosTest
it('copies an album photo to the public area once uploaded');
it('keeps a photo that was never published out of the public area, and gives preview a signed private link to it');   // UploadPhoto, no publish
it('deletes a photo, withdraws its copies and audits it as website.photo.deleted');
it('withdraw removes every width; delete removes every width');          // Review Focus 5, on PublicPhotos::withdraw and DeletePhoto: Storage::disk(public_disk)->assertMissing on every width; items with a status are tested in W6 to W10
it('writes nothing when the job runs after a withdraw');
it('caps an upload at 20 photos and refuses a file that is not a picture, in words');
it('refuses a PDF named photo.jpg and writes no files row and no object');   // FileStore::putImage
it('builds a local public URL from the request\'s host, not APP_URL');
it('defaults a photo\'s alt text to the item\'s title');
```

- [ ] **Step 1: Write the failing tests.**
- [ ] **Step 2: Run** `cd backend && composer test -- tests/Platform/Files/PublicImagesTest.php tests/Modules/Website/PublicPhotosTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement**; migrate the dev database; `php artisan storage:link` for the new link.
- [ ] **Step 4: Light gates.** `cd backend && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(website,files): website photos, resized into a public area only while published (ARCHITECTURE 8.1 amended)`.

---

### Task W5: email notices through the Notifier

**Per-task review:** no (whole-phase review).

**Files:**
- Create in `app/Platform/Notifications/`: `Channels/EmailChannel.php`, `Jobs/SendEmailDelivery.php`, `Mail/NoticeMail.php` + plain-text view.
- Modify: `Notifier.php` (`email`), `Recipient.php` (`email`), `lang/en.json`.
- Test: `tests/Platform/Notifications/EmailNoticeTest.php`.

**Interfaces:**
- Produces:
  - `Recipient::__construct(string $kind, string $id, ?string $phone = null, ?string $email = null)`; an email must equal `Identifier::normalizeEmail($email)`.
  - `Notifier::email(string $type, Recipient $to, string $subject, string $text): NotificationDelivery`: the type must name `email` among its channels; writes a `notification_deliveries` row (`channel email`, `to_value` the address, `segments 1`, `cost_amount 0`, status `queued`) in the caller's transaction and dispatches `SendEmailDelivery` after commit. Not metered, never capped.
  - `SendEmailDelivery` (SchoolJob, `ShouldBeEncrypted`, `Queues::NOTIFICATIONS`, `$tries = 1`, `failed()` marks the delivery lost): `EmailChannel::deliver(string $deliveryId, string $subject, string $text): void` sends `NoticeMail` (a Mailable, not queued itself) and sets `sent` and `sent_at`, or `failed` with the error class. `NoticeMail` sets no Reply-To and no header from the caller but the subject; callers pass a fixed subject (W11).

**Tests:**
```php
it('queues an email notice after the caller commits, and sends nothing when it rolls back');
it('writes one delivery row on the email channel and marks it sent');       // Mail::fake
it('marks the delivery failed when the mailer throws');
it('refuses a type whose channels do not include email');
it('refuses a recipient email that is not normalised');
it('sends from the configured address with no Reply-To');
```

- [ ] **Step 1: Write the failing tests.**
- [ ] **Step 2: Run** `cd backend && composer test -- tests/Platform/Notifications/EmailNoticeTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Light gates.** `cd backend && composer test -- --parallel && composer analyse && vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(notifications): an email channel for notices, queued after commit`.

---

### Task W6: News & Updates

**Per-task review:** no (whole-phase review; its public reads go through `PublicSite`, reviewed in W2).

**Files:**
- Create in `app/Modules/Website/`: `PostKind.php`, migration `website_posts`, `Models/WebsitePost.php` + factory, `Actions/{SavePost,PublishPost,UnpublishPost,DeletePost}.php`, `Livewire/Posts/{Index,Form}.php` + views, `Http/Public/NewsPages.php`, `Http/Preview/PreviewPost.php`, views `public/{news,article}.blade.php`, `components/{news-row,pager,og}.blade.php`.
- Modify: `public/website-assets/js/main.js` (the news-filter block removed, N8 change 2), `Routes/web.php`, `Routes/public.php`, `Queries/PublicSite.php`, `module.php` (nav entry News & Updates), `lang/en.json`, `tests/GuardRails/ScreenPermissionsTest.php`, `tests/Support/ScreenPermissions.php` (`SETUP_SCREEN_PERMISSIONS` gains `'website.manage'`, its docblock the clause "the website screens, which only their editors open"; N22; every later website list relies on it).
- Test: `tests/Modules/Website/PostsTest.php`, `tests/Modules/Website/PublicNewsTest.php`.

**Interfaces:**
- Consumes: `SafeText`, `UploadPhoto`, `PublicPhotos`, `SiteUrls`.
- Produces:
  - `SavePost::handle(?WebsitePost $post, array{kind: string, title: string, shown_on: string, summary: string, body: string, job_type: ?string, apply_by: ?string, cover: ?UploadedFile, cover_alt: ?string, remove_cover: bool} $input): WebsitePost`. Title 1 to 150 characters, summary up to 300, body through `SafeText::fromSource`; slug from the title (`Str::slug`; when that is empty, as for a title in Dzongkha, `post-` and the first 8 characters of the id), suffixed `-2`, `-3` when taken, kept once published; job type and apply-by only for a vacancy. Saving a published post keeps it published (live at once).
  - `PublishPost::handle(WebsitePost $post)` publishes the cover; `UnpublishPost::handle(WebsitePost $post)` withdraws it; replacing or removing a cover (`SavePost`) withdraws and deletes the old photo row; `DeletePost::handle(WebsitePost $post)` (confirmed in the screen) withdraws and deletes it. A new cover on a published post is published at once.
  - `PublicSite::posts(?PostKind $kind, int $page): LengthAwarePaginator` (published, `shown_on` desc then `published_at` desc, 10 a page), `PublicSite::post(string $slug): ?WebsitePost`, `PublicSite::latestPosts(int $count): Collection`.
  - Public routes: `GET /news` (`news`, `?kind=` one of `PostKind`, else all), `GET /news/{slug}` (`news.show`). Staff: `/website/posts` (`website.posts`), `/website/posts/new`, `/website/posts/{post}/edit`, `/website/preview/posts/{post}` (`website.preview.post`).
  - `components/og.blade.php`: `og:title`, `og:description`, `og:type` (`article` for a post), `og:url` (absolute), `og:image` (the cover's 1600 copy, absolute; else the home hero's), `twitter:card summary_large_image`.

**Tests:**
```php
// PostsTest
it('saves a draft post, publishes it, unpublishes and deletes it, each audited');
it('keeps the job type and apply-by date to vacancies');
it('gives two posts with the same title different slugs, and keeps a published slug when the title changes');
it('makes a slug from the id when the title gives none');                // a Dzongkha title: post- and 8 characters
it('copies the cover to the public disk on publish and removes every width on unpublish, on delete and when the cover is replaced');   // Review Focus 5it('stores the article through the safe text format');
it('refuses every Action and screen to a role without website.manage');
// PublicNewsTest
it('lists published posts newest first, 10 a page, and never a draft');
it('filters by kind with the tabs as links, and marks the current tab');   // .tab.current, aria-current="page"; the pager's "Newer" and "Older" .more-link links
it('answers 404 for a draft post\'s slug and for another school\'s post');
it('shows a draft in the staff preview to website.manage only, with the ribbon and noindex');
it('gives an article its title, description and Open Graph tags with its cover');
```

- [ ] **Step 1: Write the failing tests.**
- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Website/PostsTest.php tests/Modules/Website/PublicNewsTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement**; the staff form uses the kit fields, a textarea with a short hint of the marks (`website.text.hint`) and a "View on site" link once published; migrate the dev database.
- [ ] **Step 4: Light gates.** `cd backend && composer test -- --parallel && composer analyse && vendor/bin/pint --test && npm run build`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(website): News & Updates, edited by staff and shown on the site`.

---

### Task W7: events and event photos

**Per-task review:** no (whole-phase review).

**Files:**
- Create in `app/Modules/Website/`: `Actions/{SaveEvent,PublishEvent,UnpublishEvent,DeleteEvent,SaveEventWriteUp}.php`, `Livewire/Events/{Index,Form}.php` + views (the form holds the photo panel: multi-upload, order, cover, alt and caption, write-up), `Http/Public/EventPages.php`, `Http/Preview/PreviewEvent.php`, views `public/{events,event}.blade.php`, `components/{event-row,past-event,lightbox}.blade.php`.
- Modify: `public/website-assets/js/main.js` (the calendar, N8 change 3), `Routes/*.php`, `Queries/PublicSite.php`, `module.php` (nav entry Events), `lang/en.json`, `ScreenPermissionsTest.php`.
- Test: `tests/Modules/Website/EventsTest.php`, `tests/Modules/Website/PublicEventsTest.php`.

**Interfaces:**
- Consumes: `UploadPhotos`, `ReorderPhotos`, `SetCoverPhoto`, `UpdatePhoto`, `DeletePhoto`, `PublicPhotos`, `SafeText`, `SchoolClock::today()`.
- Produces:
  - `SaveEvent::handle(?WebsiteEvent $event, array{title: string, starts_on: string, ends_on: ?string, starts_at: ?string, place: ?string, type: string, note: ?string} $input): WebsiteEvent` (end not before start; time `HH:MM` or empty for all day; the slug as W6's rule, with `event-` as the fallback prefix). The form shows "View on site" once published.
  - `PublishEvent`, `UnpublishEvent` (publish or withdraw the event's photos with it), `DeleteEvent` (deletes its photos), `SaveEventWriteUp::handle(WebsiteEvent $event, string $source)`.
  - `PublicSite::upcomingEvents(?int $limit = null): Collection` (published, `coalesce(ends_on, starts_on) >= today`, by start), `PublicSite::pastEvents(): Collection` (published, last day before today, newest first, with their public photos), `PublicSite::event(string $slug): ?WebsiteEvent`.
  - Public routes `GET /events` (`events`), `GET /events/{slug}` (`events.show`); staff `/website/events`, `/website/events/new`, `/website/events/{event}/edit`, `/website/preview/events/{event}`.
  - Rows carry `data-date` (start), `data-end` (last day, when several), `data-type`; the badge shows the start, the line shows a range ("20–22 Nov") and the time or "All day".

**Tests:**
```php
// EventsTest
it('saves, publishes, unpublishes and deletes an event, each audited');
it('refuses an end before the start and a time that is not HH:MM');
it('uploads several photos at once, reorders them and picks the cover');
it('publishes an event\'s photos with it and withdraws them when it is unpublished');   // assert every width on the public disk
it('copies a photo uploaded to an already published event at once');
it('deletes an event with its photo rows and every public width, and keeps the stored originals');
// PublicEventsTest
it('lists an event under upcoming until its last day has passed in the school\'s time zone');   // Review Focus 4: travelTo 23:30 and 00:30 Asia/Thimphu
it('shows a past event with its write-up and photos in the demo\'s album markup, cover first');
it('never shows a draft event or its photos');
it('gives each event a page with Open Graph tags and its cover photo');
it('renders the event list and the past events with JavaScript off');   // the list is in the HTML; the calendar is [hidden]
it('puts data-end on a row only for an event of several days');         // main.js marks is-past by data-end and opens on the month of the first event not yet over
```

- [ ] **Step 1: Write the failing tests.**
- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Website/EventsTest.php tests/Modules/Website/PublicEventsTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Light gates.** `cd backend && composer test -- --parallel && composer analyse && vendor/bin/pint --test && npm run build`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(website): events with photos and write-ups, on the calendar and as past events`.

---

### Task W8: the gallery

**Per-task review:** no (whole-phase review).

**Files:**
- Create in `app/Modules/Website/`: `Actions/{SaveAlbum,ReorderAlbums,DeleteAlbum}.php`, `Livewire/Gallery/{Index,Album}.php` + views, `Http/Public/GalleryPage.php`, `public/gallery.blade.php`, `components/album.blade.php`.
- Modify: `Routes/*.php`, `Queries/PublicSite.php`, `module.php` (nav entry Gallery), `lang/en.json`, `ScreenPermissionsTest.php`.
- Test: `tests/Modules/Website/GalleryTest.php`.

**Interfaces:**
- Produces: `SaveAlbum::handle(?WebsiteAlbum $album, string $name): WebsiteAlbum` (unique name in the school, `name|website.album.name_taken`); `ReorderAlbums::handle(list<string> $albumIds)`; `DeleteAlbum::handle(WebsiteAlbum $album)` (withdraws and deletes its photo rows; the stored originals stay, N6). The album screen shows "View on site" (the gallery page). `PublicSite::albums(): Collection` (by position, each with its public photos and count), `PublicSite::albumCovers(int $count): Collection` (for the home mosaic). Public `GET /gallery` (`gallery`); staff `/website/gallery`, `/website/gallery/{album}`.

**Tests:**
```php
it('adds, renames, orders and deletes albums; deleting removes every public width of its photos');
it('leaves an album with no public photo off the public page');
it('shows each album with "N photos", its photos in order, and lightbox links to the 1600 copy');
it('labels each photo link "Album: photo n of N" and uses the caption, else the alt text');
it('uses each album\'s cover for the home page mosaic');
```

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Website/GalleryTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement**.
- [ ] **Step 4: Light gates.** `cd backend && composer test -- --parallel && composer analyse && vendor/bin/pint --test && npm run build`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(website): gallery albums with photos, captions and covers`.

**Phase W1 end** (after W8): `/simplify` on the phase diff; minors from the ledger fixed together; full gates `cd backend && composer test && composer test -- --parallel && composer analyse && vendor/bin/pint --test && npm run build`; the seed sweeps; mutation testing (`composer mutate`, `App\Modules\Website\Text` at 100%); then the whole-phase review by Fable and one fix wave.

---

## Phase W2: pages, forms, starting content (Tasks W9 to W13)

### Task W9: page text: the content model, the editor, and Home, Contact and the footer

**Per-task review:** yes (controller, 2026-12-10): its link boxes (Facebook, button targets, map place) and the page-photo publish and withdraw logic reach the public site. Review Focus 1.

**Files:**
- Create in `app/Modules/Website/`: `PageKey.php`, migration `website_pages`, `Models/WebsitePage.php` + factory, `Pages/{PageSchema,PageContent}.php`, `Actions/{SavePageDraft,PublishPage,DiscardPageDraft,EnsurePages}.php`, `Queries/WebsiteContent.php`, `Livewire/Pages/{Index,Form}.php` + views (one form renders any page's boxes from its schema), `Http/Preview/PreviewPage.php`, `public/contact.blade.php`, `components/contact-form.blade.php` (markup only; W11 makes it post).
- Modify: `Queries/PublicSite.php` (`page`), `public/{layout,home}.blade.php` (from content), `Routes/*.php` (`GET /contact`), `module.php` (nav entry Pages), `lang/en.json`, `ScreenPermissionsTest.php`.
- Test: `tests/Modules/Website/PageContentTest.php`, `tests/Modules/Website/PageDraftTest.php`, `tests/Modules/Website/PublicHomeTest.php`.

**Interfaces:**
- Produces:
  - `PageSchema::for(PageKey $key): array<string, Box>`, where `Box` is one of `text(max)`, `line(max)`, `safe(max)` (SafeText source), `photo()`, `url(schemes: ['https'] or ['https', 'http'])`, `internal()` (a button target from the fixed list `home`, `about`, `academics`, `academies` (`academics#academies`), `admissions`, `enquiry` (`admissions#inquiry`), `events`, `news`, `gallery`, `contact`), `place()` (a map place name, at most 200 characters, letters, digits, spaces and `,.-'&`), `email()`, `phone()` (`Phone::normalizeWithLandline`), `list(Box[] fields, min, max)`. Every page has `seo.title` (line 70) and `seo.description` (line 160). Every `photo` box has its alt text typed in a line under it in the form, defaulting to the section's heading. Boxes per page (design §6):
    - `home`: `hero.photo`, `hero.eyebrow`, `hero.headline` (`text(120)`, rendered escaped with each line break as `<br>`, for the demo's two-line "Locally rooted. / Globally competent."), `hero.subline`, `hero.primary` and `hero.secondary` (each `label` + `internal` target), `stats` (list of 4: `value`, `label`), `quotes` (list 1 to 6: `text`, `name`, `title`, `portrait`), `why.photo`, `why.eyebrow`, `why.heading`, `why.text`, `why.points` (list 1 to 6: `label`, `text`), `academies.heading`, `academies.line`, `academies.cards` (list of 3: `photo`, `title`, `line`), `cta.line`, `cta.button`.
    - `about`: `head` (eyebrow, title, sub), `story.photo`, `story.eyebrow`, `story.heading`, `story.text` (safe), `welcome.photo`, `welcome.quote`, `welcome.message` (safe), `welcome.name`, `welcome.title`, `people.heading`, `people.line`, `cta.line`, `cta.button` (the closing band, "Come and see the school for yourself", "Arrange a visit").
    - `academics`: `head`, `pbe.heading`, `pbe.line`, `pbe.steps` (list of 4: `title`, `text`), `curriculum.heading`, `curriculum.line`, `curriculum.clusters` (list 1 to 8: `title`, `subjects`, `accent` bool), `academies.heading`, `academies.line`, `academies.cards` (list of 3: `photo`, `title`, `text`), `cta.line`, `cta.button`.
    - `admissions`: `head`, `steps` (list of 4: `title`, `text`), `documents.heading`, `documents.items` (list 1 to 12: `label`, `text`), `faq.heading`, `faq.items` (list 0 to 20: `question`, `answer` safe) (WR56), `enquiry.heading`, `enquiry.line`.
    - `events`, `news`, `gallery`: `head` and `seo` only (and `past.heading`, `past.line` for events).
    - `contact`: `head`, `heading`, `place` (map), `address`, `message.heading`.
    - `site` (Contact and footer): `logo`, `name.line1`, `name.line2`, `email`, `phone` (optional), `facebook` (url https), `footer.line`, `footer.address`, `footer.copyright`.
  - `PageContent::validated(PageKey $key, array $input): array` (throws `FieldError` on the box's dotted path; every `photo` id must be a `website_photos` row of this school; unknown keys refused) and typed readers `text(string $path): string`, `html(string $path): string`, `photo(string $path): ?WebsitePhoto`, `items(string $path): list<PageContent>`.
  - `SavePageDraft::handle(WebsitePage $page, array $input): WebsitePage` (stores `draft`); `PublishPage::handle(WebsitePage $page)` (draft becomes published; photos newly referenced are published; photos no longer referenced are withdrawn, and the rows of page photos neither the new published content nor a draft references are deleted); `DiscardPageDraft::handle(WebsitePage $page)` (withdraws nothing; deletes the rows of photos uploaded only for the draft). Stored originals stay (N6).
  - `{page}` in a URL is the `WebsitePage` id (typed model binding), never a `PageKey`. `WebsitePageFactory` picks the first `PageKey` the current school has no row for, with valid empty content, so the route walkers can make several in one school; `EnsurePages` and `LoadStartingContent` fill an existing row instead of inserting.
  - The page form shows "View on site" once the page is published.
  - `PublicSite::page(PageKey $key): PageContent` (published content; a missing page row reads as empty content, so a school switched on from the Settings modules screen, or by the route walkers' `RouteWalker::switchModulesOn`, still renders every page and preview with empty sections, never a 404).
  - `EnsurePages::handle(): void` (Actions): creates any missing `website_pages` row with empty content; run by the Pages index and by `LoadStartingContent`.
  - `WebsiteContent::isEmpty(): bool` (Queries): no page row has `published_at` and the school has no post, event, album or person. This one definition decides "the school has no website content" everywhere (W12's load, its start-page offer and `SwitchWebsiteOn`); empty rows made by `EnsurePages` do not count as content.
  - Staff: `/website/pages` (`website.pages`), `/website/pages/{page}` (`website.pages.edit`; Save draft, Preview, Publish, Discard), `/website/preview/pages/{page}`.

**Tests:**
```php
// PageContentTest
it('refuses a javascript:, data: or other non-https link in the Facebook box, in words');           // Review Focus 1
it('takes a button target only from the fixed list, and links enquiry to admissions#inquiry in both address modes');
it('renders a two-line hero headline with a br and escapes markup typed in it');
it('makes nine factory pages in one school without a clash');
it('builds the map embed from the place name and refuses a URL or markup typed as the place');
it('refuses another school\'s photo id and an unknown box');
it('keeps list lengths to the schema (four stats, three cards, at most twenty FAQ items)');
// PageDraftTest
it('saves a draft that the public never sees, and shows it in preview to website.manage only');
it('publishes the draft at once; a photo replaced in the draft keeps its copies on the public disk until then, then they are removed');   // Review Focus 5: assert on the disk
it('discards a draft and deletes the photos uploaded only for it');
it('deletes the row of a page photo no longer referenced once published, and keeps its stored original');
// PublicHomeTest
it('renders the home page from its published content in the demo\'s sections and classes');
it('leaves out a section photo that is empty, and shows the striped placeholder only in preview');
it('shows the next three upcoming events and the latest three posts');
it('takes the footer and contact details from the site page');
it('renders every public page and preview with empty sections when the school has no page rows');   // keeps RouteAuthorisationTest's walk green
```

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Website/PageContentTest.php tests/Modules/Website/PageDraftTest.php tests/Modules/Website/PublicHomeTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement**; migrate the dev database.
- [ ] **Step 4: Light gates.** `cd backend && composer test -- --parallel && composer analyse && vendor/bin/pint --test && npm run build`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(website): page text as boxes per section, with drafts, preview and publish; Home, Contact and the footer`.

---

### Task W10: About with Our People, Academics and Admissions

**Per-task review:** no (whole-phase review).

**Files:**
- Create in `app/Modules/Website/`: migrations `website_people_groups`, `website_people`; `Models/{WebsitePeopleGroup,WebsitePerson}.php` + factories; `Actions/{SavePeopleGroup,ReorderPeopleGroups,SavePerson,ReorderPeople,DeletePerson}.php`; `Livewire/People.php` + view; `public/{about,academics,admissions}.blade.php`; `components/person.blade.php`.
- Modify: `Routes/*.php` (`GET /about`, `/academics`, `/admissions`), `Queries/PublicSite.php`, `module.php` (nav entry Our People), `lang/en.json`, `ScreenPermissionsTest.php`.
- Test: `tests/Modules/Website/PeopleTest.php`, `tests/Modules/Website/PublicInnerPagesTest.php`.

**Interfaces:**
- Produces: `SavePeopleGroup::handle(?WebsitePeopleGroup $group, string $name): WebsitePeopleGroup`; `SavePerson::handle(?WebsitePerson $person, WebsitePeopleGroup $group, array{name: ?string, role: string, photo: ?UploadedFile, remove_photo: bool} $input): WebsitePerson` (the photo of a named person is published at once; a person without a name has no public copies, so clearing the name withdraws the photo and adding one publishes it; replacing or removing the photo withdraws and deletes the old photo row); `DeletePerson` (withdraws and deletes the photo row; the stored original stays, N6); the two reorders. `PublicSite::peopleGroups(): Collection` (groups in order, each with its people that have a name, in order; a group with none is left out). Staff `/website/people` (`website.people`).
- Consumes: `PublicSite::page(PageKey::Admissions)`, whose lists are read at `documents.items` and `faq.items` (WR56), never `documents` or `faq`.

**Tests:**
```php
it('adds, renames and orders the three groups, and people within them');
it('hides a person without a name from the public, and shows them once named');
it('copies a named person\'s photo to the public disk and removes every width on replace, on remove, on DeletePerson and when the name is cleared');   // Review Focus 5
it('renders About, Academics and Admissions from their published content in the demo\'s markup');
it('ends About with its closing band, its button to Contact');
it('renders the FAQ as details elements that open without JavaScript');
```

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Website/PeopleTest.php tests/Modules/Website/PublicInnerPagesTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement**; migrate the dev database.
- [ ] **Step 4: Light gates.** `cd backend && composer test -- --parallel && composer analyse && vendor/bin/pint --test && npm run build`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(website): Our People, and the About, Academics and Admissions pages from content`.

---

### Task W11: the enquiry and contact forms, and the Messages list

**Per-task review:** yes (the forms).

**Files:**
- Create in `app/Modules/Website/`: `MessageKind.php`, migration `website_messages`, `Models/WebsiteMessage.php` + factory, `Actions/{ReceiveMessage,MarkMessageHandled}.php`, `Http/Public/SiteForms.php`, `Http/Public/LimitFormBody.php` (route middleware), `Livewire/Messages/Index.php` + view, `components/enquiry-form.blade.php`.
- Modify: `app/Platform/Identity/Phone.php`, `WebsiteServiceProvider.php` (rate limiter), `Routes/*.php`, `public/website-assets/js/main.js` (demo-form block, N8 change 1), `public/website-assets/css/styles.css` (the honeypot and any form rule, in the marked block), `components/contact-form.blade.php`, `module.php` (nav entry Messages), `lang/en.json`, `tests/GuardRails/ScreenPermissionsTest.php` (the Messages list; its "Mark handled" row action passes through N22's `SETUP_SCREEN_PERMISSIONS` entry from W6).
- Test: `tests/Modules/Website/FormsTest.php`, `tests/Modules/Website/MessagesTest.php`, `tests/Platform/Identity/PhoneAnyTest.php`.

**Interfaces:**
- Consumes: `Notifier::email` (W5), `PageContent` (`site.email`), `Identifier::normalizeEmail`.
- Produces:
  - `Phone::STORED_ANY_PATTERN = '^\+?[0-9]{7,15}$'`; `Phone::normalizeAny(string|int|float|null $raw): ?string`: a Bhutan mobile or landline as `normalizeWithLandline`; else a number written with `+` or `00` and 7 to 15 digits, stored with `+`; else 9 to 15 digits typed without a country code, stored as typed without `+` (N23); 7 or 8 digits typed without one that are not a Bhutan number null (WR104), and so is a number written with `+975` or `00975` that is not a Bhutan mobile or landline (WR107; `975` typed without `+` or `00` is not read as the code); `Phone::isMistypedBhutan(string|int|float|null $raw): bool` says which of the nulls are these two, for the form's words; spaces, dots, dashes and brackets ignored; anything else null.
  - Public `POST /admissions/enquiry` (`forms.enquiry`) and `POST /contact` (`forms.contact`), each `throttle:website.forms` and `LimitFormBody`. The limiter (`RateLimiter::for('website.forms')`, keyed by the IP alone, N25; `ThrottleRequests` sorts before `SubstituteBindings` in the framework's priority list, so it runs before `SetPublicSchool` sets the school): 3 a minute and 20 a day. `LimitFormBody` aborts 413 on a body over 16 KB; a body over PHP's `post_max_size` is refused by the framework's `ValidatePostSize` before routing; both, and 419 and 429, render W2's refusal page (N27) with lines `website.public.refused.expired`, `.too_many`, `.too_large`. Both forms carry `@csrf` (N21). Fields: name (1 to 120), `reach` (email or phone, one field), child's name and grade (enquiry, 1 to 120 and 1 to 40), message (1 to 2,000). The honeypot is a field named `office_note` (`SiteForms::HONEYPOT`), hidden by an inline off-screen style (never `hidden` or `display:none`), with `tabindex="-1"` and `autocomplete="off"` (N24). Errors return to the form (`#inquiry` or the contact form) with old input, each as a `.form-note` under its field with `.invalid` and `aria-invalid="true"` on the input; success redirects back with the demo's thank-you line in `.form-success` (not hidden), the em dash replaced.
  - `ReceiveMessage::handle(MessageKind $kind, array{name: string, reach: string, child_name: ?string, grade: ?string, message: string} $input, bool $suspectedSpam = false): WebsiteMessage`: `reach` with `@` is an email, else a phone; 7 or 8 digits without a country code (WR104), or a number written with `+975` or `00975` (WR107), that are not a Bhutan number are refused as `reach|website.form.reach_check_number` ("Check the number or add the country code."), any other number or text that is neither as `reach|website.form.reach_invalid`; a suspected spam message is stored with `suspected_spam = true` and queues nothing; otherwise it queues `Notifier::email('website.new_message', new Recipient('school', $schoolId, email: $siteEmail), $subject, $text)` unless more than 30 notices went out in the last hour for the school (the message is kept, `noticed = false`, and the Messages list shows how many were not emailed, spam rows not counted). The subject is fixed text plus the kind ("New admission enquiry from the website", "New message from the website"); nothing a visitor typed goes into a header, and no Reply-To is set. The notice text names the kind, the sender, how to reach them, child and grade, the message, and links to the Messages list.
  - `MarkMessageHandled::handle(WebsiteMessage $message, string $note): WebsiteMessage` (`website.manage`; note up to 500).
  - Staff `/website/messages` (`website.messages`): a kit table, newest first: kind, who, how to reach them, child and grade, message, date, handled; row action "Mark handled" with a note; suspected spam hidden unless the "Possible spam" filter is on. `SUBMITS` lists its write methods.
  - `main.js`: the form block marks empty required fields and prevents submit only while one is empty; a valid form submits normally.

**Tests:**
```php
// FormsTest
it('keeps an enquiry and queues one email notice to the site\'s contact email');
it('works with JavaScript off: a plain POST stores the message and shows the thank-you line');
it('accepts a landline, a mobile and a number from abroad, and stores each with its country code');
it('keeps a foreign number typed without a country code as typed');
it('stores a message as possible spam when office_note is filled, emails nothing, and answers as success');
it('refuses the fourth message in a minute from one IP with 429, across the host and the /site/{slug} address');
it('refuses the twenty-first message in a day from one IP');                // travelTo across the day
it('refuses a body over 16 KB and a message over 2,000 characters');
it('puts a CSRF token field in both forms');                               // name="_token" in the rendered HTML
it('answers a POST without a token with the refusal page, with CSRF checking switched on for the test');   // a PreventRequestForgery subclass with runningUnitTests() false bound for the test; 419
it('renders the refusal page in the site design for 419, 429 and 413');    // the site stylesheet, the line, the link home; same status
it('stops emailing after 30 notices in an hour but keeps every message');
it('keeps the message and sends nothing, without an error, while the site has no contact email');
it('stores the message in the host\'s school only, and the other school cannot read it as sms_app');
// MessagesTest
it('lists messages newest first and marks one handled with a note, audited');
it('hides possible spam behind its filter and leaves it out of the not-emailed count');
it('refuses the Messages list and Mark handled to a role without website.manage');
// PhoneAnyTest
it('normalises Bhutan mobiles and landlines, +44 and 0044 numbers, keeps 9812345678 as typed, and refuses letters and too few digits');
```

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Website/FormsTest.php tests/Modules/Website/MessagesTest.php tests/Platform/Identity/PhoneAnyTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement**; migrate the dev database.
- [ ] **Step 4: Light gates.** `cd backend && composer test -- --parallel && composer analyse && vendor/bin/pint --test && npm run build`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(website): enquiry and contact forms with spam limits, the Messages list and the email notice`.

---

### Task W12: starting content from the frozen demo, sitemap and sharing

**Per-task review:** no (whole-phase review).

**Files:**
- Create in `app/Modules/Website/`: `StartingContent/StartingContent.php` (every page's content, the posts, events, albums, people groups and rows, as plain arrays with photo paths relative to `website-demo/assets/`, including `logo.jpg`; no photo bytes under `app/`, N28), `Actions/LoadStartingContent.php`, `Http/Public/{Sitemap,Robots}.php`; three small fixture images under `tests/Fixtures/website-photos/`.
- Modify: `config/sites.php` (`starting_photos`, N28), `Actions/SwitchWebsiteOn.php` (loads the starting content while `WebsiteContent::isEmpty()`), `Livewire/Start.php` + view (while the website is on and `WebsiteContent::isEmpty()`, for example after the school admin switched it on from the Settings modules screen, the start page offers "Load the starting content"), `Routes/public.php` (`GET /sitemap.xml`, `GET /robots.txt`, before the `missing` catch-all), `routes/web.php` (staff-host `GET /robots.txt`, N30), `public/layout.blade.php` (noindex in `slug` mode, canonical link in `host` mode), `docs/ROADMAP.md` (Stage 1A line), `docs/HANDOFF.md`.
- Delete: `backend/public/robots.txt` (the web server would serve it before PHP, N30).
- Test: `tests/Modules/Website/StartingContentTest.php`, `tests/Modules/Website/SitemapTest.php`.

**Interfaces:**
- Produces:
  - `StartingContent::pages(): array<string, array>` (keyed by `PageKey` value, valid for `PageContent::validated`, in the shape `SavePageDraft` takes: a photo box as `{id: null, alt, upload}`, a safe box as its source string, the admissions lists at `documents.items` and `faq.items` (WR56)), `posts(): list<array>` (the demo's eight posts; the sample article's text as the "Sports Academy wins inter-school meet" body, its gallery link written as `[...](/gallery)`, root-relative (W3); the others with their title and a one-line summary), `events(): list<array>` (the demo's upcoming and past events with their write-ups and photo paths, all published), `albums(): list<array>`, `people(): list<array{group: string, rows: list<array{name: ?string, role: string, photo: ?string}>}>` (the demo's placeholder names become null; the principal and the founder keep their real names where the demo has them).
  - `LoadStartingContent::handle(?string $photoRoot = null): void` (`website.manage`; the root defaults to `config('sites.starting_photos')`): in one transaction, every row through the module's own Actions (so photos go through `FileStore::putImage` and `PublicPhotos`); a photo path that is missing, or a missing root, leaves its box empty (Plan notes N12, N28); runs only while `WebsiteContent::isEmpty()` (refused otherwise, `form|website.start.has_content`).
  - Text rules: the four rewordings verbatim; every em dash rewritten (N10); no "Name Surname", no "Demo note", no `REPLACE` or `CONFIRM` comment, no "(Demo mode" text.
  - `/sitemap.xml`: absolute URLs (on the school's domain) of the nine pages, every published post and every published event, with `lastmod`; `/robots.txt` allows all and names the sitemap. Both answer on the host only; in `slug` mode their controllers render the `not-found` page with 404 (one route file feeds both groups). The staff host's `/robots.txt` (`routes/web.php`, a Platform route) answers `User-agent: *` and `Disallow: /`.
  - Layout: in `slug` mode every page carries `<meta name="robots" content="noindex">`; in `host` mode `<link rel="canonical">` to `SiteUrls::absolute()` of the page.
  - ROADMAP Stage 1A gains one line: "The school website: collect the Our People names (board, management, facilitators) and the Academies fine-arts photo from the school for staff to fill in; list every staff address in STAFF_HOSTS, then point nazhoenpelri.com and www at the server and set it with Website domain in the owner area; set `upload_max_filesize` 12M, `post_max_size` 256M and `max_file_uploads` 20 on the server; make the public disk a public bucket; ship `website-demo/assets` with the deploy or set `WEBSITE_STARTING_PHOTOS` before switching the website on."

**Tests:**
```php
// StartingContentTest
it('loads the demo\'s pages, posts, events, albums and people when the website is switched on, once');
it('offers the load on the start page when the website was switched on from the Settings modules screen');
it('still loads after the Pages screen was opened first and made empty page rows');
it('says facilitator in the four reworded places and never the banned word');      // build the word as 'teach'.'er'
it('carries no em dash, no "Name Surname" and no "Demo note" into any public text');
it('hides the people without a real name and keeps their rows for staff to fill in');
it('leaves the missing fine-arts photo\'s card without a photo');
it('serves the home page after loading with the demo\'s text and photos');   // the three fixture images as the photo root
it('loads the real photo set from website-demo/assets');                     // one test, the configured root
it('fetches every public page after loading and finds no em dash and no banned word in the rendered HTML');   // views and lang included: titles, aria-labels, the grade placeholder
// SitemapTest
it('lists the pages, published posts and published events, and no draft, on the school\'s domain');
it('answers /sitemap.xml and /robots.txt with the not-found page under /site/{slug}');
it('leaves no public/robots.txt and answers Disallow: / on the staff host');
it('marks slug-mode pages noindex and gives host-mode pages a canonical link');
```

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Website/StartingContentTest.php tests/Modules/Website/SitemapTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement**; the photos are read at load from `website-demo/assets/` (never from the demo folder, never copied under `app/`).
- [ ] **Step 4: Light gates.** `cd backend && composer test -- --parallel && composer analyse && vendor/bin/pint --test && npm run build`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(website): the demo's content as the starting content, and the sitemap`.

---

### Task W13: look and behaviour against the demo

**Per-task review:** no (whole-phase review). A checking task: fixes found here are made in place.

**Files:**
- Modify: whichever public view or `public/website-assets/*` a difference points to.
- Evidence: `.superpowers/sdd/2026-12-10-school-website/w13-evidence/` (screenshots).

- [ ] **Step 1: Seed a scratch school.** Run the queue worker (`composer dev`), or no photo gets its public copies. Switch the website on in a dev school (start page), so the starting content loads.
- [ ] **Step 2: Compare each page** with the frozen demo opened from `website-demo/` at 390, 1024 and 1280 px wide, with Playwright screenshots side by side: Home, About, Academics, Admissions, Events, News, an article, Gallery, Contact, the 404 page. Expected: the same sections, order, colours and type; differences only where content changed (rewordings, hidden placeholder people).
- [ ] **Step 3: JavaScript off** (Playwright `javaScriptEnabled: false`): every page shows all content; FAQ opens; tabs filter by link; a gallery photo opens large; both forms submit and show the thank-you line; no photo shows an empty label pill. Then with `main.js` blocked: both quotes and every `.reveal` block are visible after 4 seconds; with it loaded, a block below the fold is still hidden until scrolled to.
- [ ] **Step 4: Contrast and the stylesheet.** Check that `--blue-ink` and `--ink-on-blue` are unchanged in `public/website-assets/css/styles.css` and that every staff-edited text sits on white or uses `--ink-on-blue` on cyan. Diff `styles.css` against `website-demo/css/styles.css`: the only difference is the marked block at the end, and each rule in it is listed in the ledger (N8).
- [ ] **Step 5: Light gates** `cd backend && composer test -- --parallel && composer analyse && vendor/bin/pint --test && npm run build`, then commit fixes, if any, as `fix(website): look and behaviour matched to the demo`.

**Phase W2 end** (after W13): `/simplify` on the phase diff; minors fixed together; full gates (serial and parallel tests, analyse, pint, build); the seed sweeps; mutation testing; the whole-phase review by Fable over both phases' security points (public reads, tenancy by host, the photo area, the forms, the safe text), and one fix wave. Then the owner confirms the ledger's rulings (N1 to N31, N6 the controller's ruling on deletes).

---

## Task summary

| Task | Deliverable | Per-task review |
|------|-------------|-----------------|
| W1 | Module, `website.manage`, start page, frozen demo copy | no |
| W2 | Public routing by host and `/site/{site}`, tenancy, layout, preview gate, owner's domain setting | **yes** |
| W3 | Safe text format | **yes** |
| W4 | Website photos and the public photo area, ARCH §8.1 and §3.4 amended | **yes** |
| W5 | Email notices through the Notifier | no |
| W6 | News & Updates | no |
| W7 | Events and event photos | no |
| W8 | Gallery | no |
| W9 | Page content model and editor; Home, Contact, footer | **yes** |
| W10 | Our People; About, Academics, Admissions | no |
| W11 | Enquiry and contact forms, Messages, email notice | **yes** |
| W12 | Starting content, sitemap, go-live line | no |
| W13 | Look and behaviour check against the demo | no |

---

## Ledger

Every website ruling made during the build, in one place for the owner to confirm at the end (with the plan notes N1 to N31 above). The working records are in `.superpowers/sdd/2026-12-10-school-website/` (progress.md, ledger.md and each task's report).

### Rulings made during the build, for the owner

| # | Ruling | Cost if wrong |
|---|--------|---------------|
| WR1 | (W1) The frozen demo copy (`website-demo/`) is the owner's working folder as he sees it (events.html and its photos untracked there, other pages modified), not the demo repo's last commit 66790d6. That is the site the owner showed and approved. | An unfinished local edit in the demo is frozen into the start content; fixed by recopying one page. |
| WR2 | (W2) `SetPublicSchool` (Platform) binds a Platform `PublicAddress` (host or slug, as asked), not the Website module's `SiteContext`: Platform may not name a module. `WebsiteServiceProvider` builds `SiteContext` from it. | None; one more small class. |
| WR3 | (W2) The public route groups register before every package route, so on a school's domain every GET path is the site's, `/up` and Livewire's script included (the site's not-found page). Only non-GET routes registered elsewhere (`/livewire/update`, `POST /logout`, `/api/*`) still answer there, each needing a token or a staff session the domain does not have. Uptime checks use a staff host. | Low: a monitor pointed at `https://<domain>/up` sees 404. |
| WR4 | (W2) A preview's links to a school with a domain are `{the preview's scheme}://{domain}{path}` on the default port (the staff address's port is never carried over). Without a domain they are `/site/{slug}/...`. | Low: a preview on a non-standard port links to the live domain's standard port. |
| WR5 | (W2) The tests' extra staff hosts come from `STAFF_HOSTS` in `phpunit.xml`, because the host pattern is fixed when the routes register; the tests use made-up domains (`hillview.test`, `riverside.test`), never the pilot's name. | None found: test setup only. |
| WR6 | (W2) The refusal page's home link is `/site/{slug}` only on a staff host and only when the segment is shaped as a slug; otherwise `/`. API and JSON requests keep the framework's problem response. | Low: a visitor on a malformed address gets a home link to `/`. |
| WR7 | (W2) Until W9 the header and footer show the school's name (no logo, no footer text), the copyright line has no year, and nav and footer links show only the pages that exist yet (`SiteUrls::has`), so later tasks' pages appear as they land. | None once W9 lands. |
| WR8 | (W2) The preview gate was built in W2 as `website.preview.home` (`/s/{school}/website/preview`, `can:website.manage`, then `module:website`), tested in PublicRoutingTest; the brief named no file for it. | None found. |
| WR9 | (W4) One refused file in an upload of several refuses the whole batch: no photo and no `files` row is kept, and the refusal is shown on `photos` in the store's words. Objects already written for earlier files stay as orphans in private storage, as the file store already accepts. | Low: a few unreachable private objects after a refused batch. |
| WR10 | (W4) `DeletePhoto` refuses a photo still in use (`website.photos.in_use`) by reading the database's foreign key refusal (Postgres 23503) from a table that points at the photo (a post's cover; a person's portrait in W10). Withdraw and delete run in one transaction, so a refusal changes nothing. | Low: a later table that points at photos without a restricting foreign key would not be protected; each such table needs its test (W6 has one). |
| WR11 | (W4) An empty upload is refused (`website.photos.required`); a blank alt text with no item title to fall back on is refused (`website.photos.alt_required`); captions are up to 500 characters. | None found. |
| WR12 | (W4) Reordering needs exactly the full set of one album's or one event's photos, each once (`reorder_mismatch` otherwise). Only `SetCoverPhoto` sets a cover; no photo becomes the cover by itself on upload, so an item with no chosen cover shows its first photo by position (W8). | Low: an editor who reorders in two tabs at once must reload. |
| WR13 | (W4) A preview's link to a private original lasts 60 minutes (`PhotoUrls::PREVIEW_MINUTES`), not the file store's usual 5, so a previewed page's photos do not expire while the editor looks. It still needs sign-in and the permission, and is signed. | Low: a copied preview link works for an hour, for a signed-in editor of that school only. |
| WR14 | (W4) Deleting public copies works for the current school only; building a public address needs no school. | None found. |
| WR15 | (W4) `website_photos.extension` has a database check (jpg, png, webp), so a stored row can never make an unsafe address. | None. |
| WR16 | (controller, W4) Switching the website module off does not withdraw photos already public: they stay reachable at their addresses until their item is unpublished or deleted. The pages linking them go dark at once. The same holds when the platform owner makes the school inactive (`schools.is_active` false): its pages answer 404 at once and its public photo copies stay at their addresses (added after the phase W1 review, M9, so both cases are confirmed together). Added at the W4 review (Minor 11): public copies are sent with a one-year cache header, so a CDN or proxy in front of the bucket may keep serving a withdrawn photo; "unpublish removes the photo" means from our storage. A true takedown also needs a CDN purge. | A school wanting a full takedown must unpublish its items (and, behind a CDN, purge it), before it is switched off or made inactive; a "withdraw all" on switch-off or deactivation could be added later. |
| WR17 | (W6) A published post keeps its slug when its title changes. Once unpublished it is a draft again, and a title change then gives it a new slug: "was ever published" is not stored, and an unpublished post's address already answers 404. | An old shared link to a post that was unpublished, retitled and republished answers 404; the fix is one column (`first_published_at`). |
| WR18 | (W6) A post with no cover has no `og:image` until W9 adds the home hero's copy as the fallback (event pages likewise, WR32). | None once W9 adds it. |
| WR19 | (W6) The News page head is fixed translated text ("News & Updates") until W9 and W12 give it page content. The events and gallery heads do the same (W7, WR37). | None once W9 lands. |
| WR20 | (W6) `website.manage` joins `SETUP_SCREEN_PERMISSIONS`, as plan note N22 says. | None found. |
| WR21 | (W6) Publish, Unpublish and Delete are confirmed row actions on the posts list; the form only saves. The list has no permission check of its own on mount, like every other setup list: the route checks `website.manage` and each Action checks again. | None found: the route refuses everyone else (ScreenPermissionsTest walks it). |
| WR22 | (W6) A news page number past the last shows the site's not-found page (404); a page number that is not a number means page 1. | Low: an old link to a page that no longer exists answers 404 rather than the last page. |
| WR23 | (W6) Staff nav: the Start entry is current only on itself and the home preview, and each content screen has its own entry (News & Updates first). | None; one line in `module.php`. |
| WR24 | (W7) Event photos link to their event by the photo's own `event_id`, and the cover is a flag on the photo, so no event column points at a photo: an event's photo is deleted freely from its panel and with the event (the W4 "in use" carry does not apply). | None. |
| WR25 | (W7) An event's last day equal to its first is stored as none (one day), and the calendar's `data-end` is written only for an event of several days. | None. |
| WR26 | (W7) The past events list is every published event whose last day is before today, with or without photos, with no limit (the brief gave none). With no write-up the note shows; with no photos the photo block is left out. | After some years a long page; a limit or pager can be added in W13 or later. |
| WR27 | (W7) Event titles link to their event pages, in the upcoming rows and the past cards; one CSS rule pair in the marked block (listed below). | Low: remove the links and the rule. |
| WR28 | (W7) The calendar opens on today's month when the first event not yet over began before today (an event running now); otherwise on that event's start month. N8 says "the month of the first event whose last day is today or later", which for a running event would open on an earlier month and hide today. | One line in `main.js`. |
| WR29 | (W7) The upcoming row shows "All day" for every all-day event, one-day ones included (the brief read literally); the demo's all-day rows showed only the place. | One line in `components/event-row`. |
| WR30 | (W7) A write-up can be written on any event, not only a past or current one (the design says past or current): it shows on the event's page at once, and on the past card once the event is over. | None: staff may prepare it ahead. |
| WR31 | (W7) One extra component, `components/event-photos.blade.php`, holds the album markup that the past card and the event page share. | None found. |
| WR32 | (W7) The event page's `og:image` is the cover's 1600 copy, else the first photo by position; an event with no photos has none until W9's fallback (WR18). | None once W9 adds it. |
| WR33 | (W7) Saving a new event opens its edit page, so photos can be added at once; saving an existing one stays on the page. Posts go back to the list. | Low: one redirect to change. |
| WR34 | (W7) The event page shows the cover at 960 at the top and again as the first photo of its album below (the album keeps the demo's markup whole, cover first). | Low: skip the first album photo on the event page. |
| WR35 | (W8) A public album shows its photos in the order the editor sets (Up and Down); the cover is not pulled first. The cover only stands for the album on the home page mosaic. Event albums keep cover first. | Low: a one-line order change in `PublicSite::albums()`. |
| WR36 | (W8) A gallery photo's caption, else its alt text, goes into its link's label (":album: photo n of N. text") and hover title; `main.js` copies the label into the large view's alt. Nothing visible was added to the demo's grid. | Low: the owner may want a visible caption under each photo or in the large view (a view and `main.js` change). |
| WR37 | (W8) The demo's gallery head ("Life at NPS", a line with an em dash and "Three albums") becomes fixed text: "Life at :school" and "Click any photo to view it large.", placeholders until W9's page content. | None: W9 replaces them. |
| WR38 | (W8) Each public album section has the anchor `album-{id}` (the demo used readable names); nothing links to it yet. | None. |
| WR39 | (W8) The staff gallery list is a plain list in the kit's style, not a kit table, because Up and Down ordering does not fit the table; its writes are walked by the screen permission test like every form. | Low. |
| WR40 | (W8) Album names are unique within a school exactly as typed (case counts), as the database index is: "Campus" and "campus" may both exist. | Low: a case-insensitive check needs a raw query in `Queries`. |
| WR41 | (W8, worded at the phase end) Deleting an album one of whose photos a post or a person still shows is refused whole: nothing is deleted, and the list says so in the album's words (`website.album.photo_in_use`). No screen can make this happen yet (a post's cover is its own photo); W9 and W10 may. | Low: the editor changes the post or person first. |
| WR42 | (phase end, W6-m1 and W7-m1) Two posts (or two events) saved in the same instant with the same new web address: the database refuses the second, and the editor is told in words to save again (`website.posts.slug_taken`, `website.events.slug_taken`); saved again it takes the next free address. It is not retried by itself. | Very rare with one or two editors; one extra click when it happens. |
| WR43 | (phase end, W4-m10) Two editors choosing a cover for the same album or event in the same instant: the second is refused in words (`website.photos.cover_changed`, reload and try again), not a server error. | Very rare; one reload. |
| WR44 | (phase end, W3-m2) A line that starts with `<` is shown as typed (CommonMark would otherwise take a pasted `<div>` or `<p>` line as a block of HTML, shown outside any paragraph with its lines run together). So a web address typed in angle brackets at the start of a line shows as typed, with its brackets, not as a link; anywhere else in a line it still links. | Low: an editor who starts a line with `<https://...>` sees brackets; typing the address without brackets links it. |
| WR45 | (phase end, W2-m3) A request on a school's site in a method no page takes (a POST to a page) gets the site's own refusal page ("This page is not available.") with status 405, not the framework's page. | None. |
| WR46 | (W3 review note) Every link in staff-typed text carries `rel="noopener nofollow"`, the school's own links (`/gallery`) included, as the plan asked. `nofollow` on the school's own links slightly weakens how search engines follow its site; `noopener` does nothing without a new tab. | Low: a search ranking cost; the fix is to force `nofollow` on outside links only. |
| WR47 | (phase W1 fix wave, review I1) A bullet mark (`-`, `*`, `+`, `•`, `·`, `–`) with nothing after it but spaces or tabs is shown as typed, as part of the line above or its own paragraph, never as an empty list item and never as a heading's underline that strips the paragraph above of its `<p>`. | Low: someone who types `• ` alone to make an empty bullet sees the dot as text. |
| WR48 | (phase W1 fix wave, review M4; reworded at the phase W2 end, re-review RR-m1) Stored HTML whose elements nest more than 256 deep, measured on the tree the HTML parser makes of it (as the sanitizer parses it; a first version counted tags and was fooled by stray or commented closing tags), renders as nothing, because the sanitizer walks it recursively and about 10,000 levels crash PHP. Stored HTML over 200,000 bytes (`SafeText::MAX_HTML_BYTES`, the most the editor ever stores) also renders as nothing, checked before any parsing, so the sanitizer never cuts it short and the parser never sees it. The parse costs more than linearly with the depth (about depth squared), so the cap bounds the worst case: measured at the phase W2 end, 50,000 nested `<ul>` (200,000 bytes) take about 2.4 s a render and 40,000 nested `<div>` about 1.5 s, while 200 KB of ordinary text takes about 2 ms and 2 KB about 0.04 ms (before the cap, 100,000 nested divs took 13.5 s). Text saved through the editor never nests more than 32 levels, so only HTML written straight into the database can reach either limit. | Very low: an article made deep or long by hand shows empty instead of crashing or slowing the page past about 2.4 s; nothing saved through the app reaches either limit. |
| WR49 | (phase W1 fix wave, review I2) A photo that should be on the website and is not (`public` with no `public_at`: its write failed its last try, or the queue worker never ran it) is marked "Not on the website yet" in its album's or event's photo panel, with "Try again" (`RetryPublicPhoto`, website.manage), which queues the write again. A draft event's photo is not marked, and trying again for it is refused in words. A photo whose write is still queued is marked too, until the worker runs it. | Low: an editor may click "Try again" for a photo seconds from being written; the job then finds it written and does nothing. |
| WR50 | (phase W1 fix wave, review M5) An event lasts at most 366 days, first and last day included (`website.events.too_long`), because the public calendar walks an event day by day in the visitor's browser. | Low: a year-long programme longer than 366 days must be entered as two events. |
| WR51 | (phase W1 fix wave, review M6) A `STAFF_HOSTS` entry typed with a scheme, a path or a port keeps only its host. The cached routes and the cached config must be rebuilt together after a change (`php artisan optimize`); this is a go-live note in HANDOFF, not a code check. | Low: a deploy that rebuilds only one cache shows a staff address as a site 404, or keeps the staff sign-in on a removed one, until both are rebuilt. |
| WR52 | (phase W1 fix wave, review M2) An album or event delete locks its row before reading its photos, as an upload does, so the two never interleave. An upload that waited for a delete finds its album or event gone and gets the not-found page, not a refusal in words. | Very rare with one or two editors; the photo is not uploaded and the editor sees the item is gone. |
| WR53 | (phase W1 fix wave, review M7) The photo panel shows a photo on the website by its 480-wide public copy; only a photo with no public copies (a draft event's, or one not written yet) loads its private original through a signed link. | None: the copy is the same picture, resized. |
| WR54 | (phase W1 fix wave, review M3, deferred) `/events` still renders every past event's whole write-up on every request. Capping the past list or moving the write-up to the event's page changes what the page shows against the demo, a design choice for W13 with WR26 (about 8 ms a request for fifty 1 KB write-ups; about a second only for thirty write-ups near the 20,000-character limit). | Medium if a school writes many long write-ups before W13: the public events page slows by up to a second a request, unthrottled. |
| WR55 | (phase W1 fix wave, review M8, deferred by the review's own advice) `WritePhotoRenditions` holds the photo row while it decodes and writes three copies, and `UploadPhotos` holds the event (now also the album) row across up to 20 re-encodes. This is what keeps the ordering right, so it stays; an Unpublish or a delete click waits for a running write, and while an album upload runs, renaming that album and reordering the gallery's albums wait too (re-review RR-m2). W9's page photos are re-encoded inside the page row's lock in the same way (W9 review m4). Goes with W4-m5 on the go-live hardening list, to be measured with real files and the real bucket. | Low: a click waits a few seconds behind a slow bucket. |
| WR56 | (task W9, accepted by its review) The Admissions page's lists live at `documents.items` and `faq.items`, not `documents` and `faq` as the W9 brief had them: a section cannot be a list and also hold a `heading` box beside it. Moving each list one level down keeps the `{section}.heading` pattern every other page uses. W10 reads and W12 loads these paths. | Low: only the stored paths differ; nothing a visitor or editor sees changes. |
| WR57 | (task W13) A person or an Academics card with no photo stays without a photo block on the public site, as W9 and W10 built and test it; the demo always has a photo there. On the About people grid the names of photo-less people sit higher than their neighbours'. A blank circle was not added: it reverses a tested choice and is a design call for the owner. | Low: a grid looks uneven until the school adds the photos. |
| WR58 | (task W13) A past event with no photos sits at its own height in the past grid (new marked CSS rule) rather than stretching to the height of a neighbour with an album, which the demo never shows because all its past events have photos. | Low: only the card height changes. |
| WR59 | (task W13) The home page's upcoming rows drop the type chip (an `event-row` `chip` prop, false on home), as the demo's home rows have none; the events page keeps its chips. | Low: one small label less on the home page. |
| WR60 | (task W13) A home page with one quote shows it without the carousel (no `data-carousel`, no dots): main.js leaves a lone quote alone, and the carousel CSS hid it. | Low: one quote never rotated anyway. |
| WR61 | (task W13, left as found) Differences from the demo kept: the page-head lines on Events and News are plain text (the demo links "News & Updates" and "events calendar" in them); the gallery heading says "Life at" and the school's name; the mosaic follows the album covers' order; the sitemap's home `loc` has no trailing slash while the canonical has one. | Low: wording and order only; a visitor or crawler sees the same pages. |
| WR62 | (task W9, ruling 1) Page text is typed into `Box`es of a few kinds, one of them a `flag` (the Academics accent card); multi-line text such as the hero headline is shown through a `lines` component, never raw output. | Low: a new kind of box is a schema change. |
| WR63 | (task W9, ruling 3) A page photo box stores `{id, alt}` in the page text, and a blank alt takes the section's heading. A draft therefore never changes the alt of the published photo. | Low: a photo's alt lives in two places (the photo row at upload, the page text after). |
| WR64 | (task W9, ruling 4; review m3) Publish on the page form saves what is on screen, then publishes, as two transactions. Another editor's save between the two is what gets published, and if the publish fails after the save, a retry stores the chosen photos again (the first copy is then deleted as draft-only). Recorded at the phase W2 end; not changed. | Low: one school's office, one or two editors; the published text is still one of theirs. |
| WR65 | (task W9, ruling 5) Button targets are a fixed list of paths (`PageSchema::TARGETS`), never typed addresses. | Low: a new target is a code change. |
| WR66 | (task W9, ruling 6) The map's place name takes letters and marks of any script (Dzongkha's tsheg and shad included), digits, spaces and `, . - ' &`; it is only ever URL-encoded into the fixed map embed. | None for safety; a place name with other punctuation is refused in words. |
| WR67 | (task W9, rulings 7, 8, 12) The Site page's search title and description are the site's defaults; blank list items are left out on the public site; the Events, News and Gallery heads fall back to fixed text while their page text is blank. | None. |
| WR68 | (task W9, rulings 9, 10) A page photo id must already be on the page (published or previous draft) or be a new upload in the same save; a draft-only photo replaced in a later draft is deleted at save. Publish and Discard therefore only ever touch the page's own photos. | None: a crafted id is refused (`photo_unknown`). |
| WR69 | (task W9, rulings 13, 14) `EnsurePages` needs website.manage and runs only on the Pages list; `PublicSite::page` reads only photos whose public copies are written, and a missing page row reads as empty. | None. |
| WR70 | (task W9, ruling 15, as fixed after its review) The page factory hands back the stored row only when no key was named and every key is taken (the route walkers); a named key the school already has throws. Test setup only. | None for the app. |
| WR71 | (task W9, rulings 16, 17) A refused upload is shown on its photo box's path; every write method on the page form, the list helpers included, checks the permission first. | None. |
| WR72 | (task W9, review m6) The Facebook box takes any `https` address with a host, not only facebook.com, as the brief's `url(https)` says; the link is refused at save for any other scheme, a userinfo part or markup. | Low: a school may put another site's address behind the Facebook label; restricting it to `facebook.com` and `fb.com` is one check. |
| WR73 | (task W10, rulings 1, 4) An Our People group cannot be deleted (no Action in the brief); a group with no named person is not shown, and the whole section is left out while nobody is named. | Low: an unwanted empty group stays on the staff screen. |
| WR74 | (task W10, rulings 2, 3) A person moved to another group goes last there. A person's photo is described by the name, else the role, at upload; the public page labels it with the name. | Low: the stored alt of a photo uploaded before the person was named stays the role (staff screens only). |
| WR75 | (task W10, ruling 6) `WebsiteContent::isEmpty()` counts people, not groups. | Low: a school that only added empty groups still gets the starting content beside them. |
| WR76 | (task W10, rulings 7, 8, 9) The welcome's eyebrow ("Principal's welcome") is fixed text; the quote is shown as typed, so the starting content stores the demo's own quote marks; Admissions documents read "label text" as the demo has them; FAQ answers, the story and the welcome are safe text. | Low: one view line if the owner wants the page to add quote marks. |
| WR77 | (task W10, rulings 10, 11, 12) The person form's group is an editable choice loaded in the current school (RLS); "Try again" is offered only for a named person's stuck photo; `DeletePerson` locks the group the caller's copy names, then the person and the photo. | Very low: a delete racing a move may lock the old group needlessly. |
| WR78 | (task W11, ruling 2) The message is required on the enquiry form too (1 to 2,000 characters), as the brief says; the demo's was optional. | Low: a parent must write a line; dropping it is one line. |
| WR79 | (task W11, ruling 3, reworded at the phase W2 end) Mark handled asks "What was done" in the kit's confirm box (`RowAction::reasonWords`): at least 5 characters (the kit's minimum), at most 500; the Action itself refuses a blank note. The earlier "Reason" label is gone. | Low: a 4-character note such as "done" is refused. |
| WR80 | (task W11, rulings 4, 6) The "not emailed" count covers only messages not yet handled (spam not counted); the list shows each whole message in its cell, line breaks kept (phase W2 end). | Low: a 2,000-character message makes a tall row. |
| WR81 | (task W11, ruling 5; review m9) The 30-an-hour notice cap counts this school's noticed messages of the last hour and takes no lock. | Very low: one extra email when two messages land in the same instant. |
| WR82 | (task W11, ruling 8) `LimitFormBody` counts UTF-8 bytes after percent-decoding, of the parsed fields, the query, uploaded files and the raw body, so a full 2,000-character Dzongkha message (about 6 KB) passes. PHP's `post_max_size` refuses a larger body first, with the same refusal page. | Low: the body is measured after PHP parsed it. |
| WR83 | (task W11, rulings 7, 9, 10, 11) Two shared form components (`form-field`, `honeypot`); a handled message is frozen and the visitor's columns never change; the contact form's anchor is `#message`; a field's error is a `span.form-note` inside its label. | Low: a handled note cannot be corrected. |
| WR84 | (controller, W11; narrowed at the phase W2 end) The Messages list has no `SUBMITS`: its one write is the kit row action, which the row-action walk finds by itself. The public-read guard rail allows `Actions\ReceiveMessage` in `Http/Public/SiteForms.php` alone (it first allowed the whole `Http\Public` namespace); any other public controller using it, or any other Action, fails the rail. | Low: the row-action walk is the only check on the list's write. |
| WR85 | (SUPERSEDED by WR104, 2026-12-12) (controller, W11; OWNER DECISION) N23 is kept as the plan states: 7 to 15 digits typed without a country code are kept as typed, so a Bhutan mobile missing a digit (`1712345`, `77 12345`) is kept and may be unreachable. The W11 review recommends refusing, in words, 7 or 8 digits that are not a valid Bhutan number. | Medium: an enquiry with a mistyped mobile cannot be answered and nobody is told. |
| WR86 | (task W12, rulings 1, 2, 3) The frozen demo is at the repository root (`website-demo/`); `phpunit.xml` points `WEBSITE_STARTING_PHOTOS` at three fixture images (one test reads the real set); starting content is valid page text once each photo box's `upload` key is taken off. | Low: the config default is one expression. |
| WR87 | (task W12, ruling 4; minor kept) The sitemap lists the eight addresses of the nine page texts (the Site text has none), each with its last publish as `lastmod`; the Events, News and Gallery list pages carry their page text's date, not their newest item's. | Low: a crawler may revisit those lists later than it could. |
| WR88 | (task W12, ruling 5; controller OWNER DECISION) The demo's events and vacancies load with the demo's 2026 dates, some already past (Sports Day 20 Nov, Showcase 27 Nov, examinations 1 Dec, vacancies apply by 20 and 30 Nov). Staff replace them with the real calendar before go-live. | Low: stale items on a live site until staff edit them (on the go-live list in HANDOFF). |
| WR89 | (task W12, rulings 6, 7, 8, 9, 10) The demo's event lines become the event's place and time; past events have no chosen cover (first photo by position); the Events and News page heads lose the demo's inline links (the sub is plain text); em dashes were rewritten by hand; the seven posts other than the sample article have only a title and a one-line summary. | Low: wording only; staff edit it. |
| WR90 | (task W12, rulings 11, 12, 17) People rows keep the demo's photo paths, so only the principal's portrait loads; a starting file that exists but is not a photo refuses the whole load in words; photo alts are the demo's own or fall back to the title. | Low: the frozen set is all JPEGs. |
| WR91 | (task W12, ruling 13) Switching the website on loads the starting content only when that call switched it on, in the same transaction (a refused load leaves the website off); otherwise the start page's own button loads it. | None. |
| WR92 | (task W12, ruling 14) The canonical link carries no query string (`/news?kind=vacancy&page=2` names `/news`); the not-found page has none. | Low: filtered and paged lists count as views of the list. |
| WR93 | (task W12, ruling 15) The home mosaic follows the gallery's album order (the demo's was hand-ordered). | Low: the editor reorders the albums. |
| WR94 | (task W12, ruling 16; controller) Loading the starting content never replaces staff work: a page with a saved draft or published text is skipped, its photos untouched; `isEmpty` is unchanged. | Low: that page gets none of the demo's text. |
| WR95 | (controller, W13) The W13 browser pass ran on a scratch database `sms_w13` served on :8002 with `QUEUE_CONNECTION=sync`, not `composer dev`, because the owner's rule forbids running queued jobs. `sms_w13` and its photo copies are left in place. | Low: worker-only faults (memory limits, retries) were not seen in the browser; the go-live notes cover the worker. |
| WR96 | (phase W2 end, W13 minor) The honeypot field is `office_note` for every school (`SiteForms::HONEYPOT`): no school's initials. A honeypot holding only spaces is no honeypot, since the framework trims every field first. | None. |
| WR97 | (phase W2 end, W13 minor) The sitemap's home address and the home page's canonical link come from the same `SiteUrls::absolute('home')` and are pinned to the same string (no trailing slash) by SitemapTest; the difference W13 saw in the browser was not reproduced. To recheck on the real domain at go-live. | Low: a crawler treats `/` and no slash as one address. |
| WR98 | (phase W2 end, W9 review m1, m2) Page text drops control characters other than the tab and line breaks (a NUL gave a server error from Postgres), and a box name with a dot in it is refused on its path rather than silently dropped. | None. |
| WR99 | (phase W2 end, mutation) Mutants of the form code that no input can tell apart are ignored on their lines, each with its reason above: PCRE `(string)` casts, `ReceiveMessage::check`'s starting values (the loop always sets them), the translator's int, the notice's string map, `getSize()`'s cast, and Phone's sign bounds that only change how 0 and -1 (never a phone) are read. | Low: a later library change could make one matter unseen. |
| WR100 | (phase W2 fix wave, review I1; controller's ruling, narrows N9) Only the school named by WEBSITE_STARTING_CONTENT_SCHOOL is offered or loaded the starting content; any other school switches on empty. `LoadStartingContent::isFor` reads config `sites.starting_content_school` (no default: unset, no school is offered it); `LoadStartingContent` refuses any other school in words (`website.start.not_offered`), `SwitchWebsiteOn` switches it on and loads nothing, and its start page says the website starts empty for staff to fill in. | A new school gets no demo text to start from. |
| WR101 | (phase W2 fix wave, review m1) `LoadStartingContent` refuses while the website module is off (`website.start.website_off`), whether never switched on or switched off by the school admin, so a load sent by hand from the start page cannot write public photo copies for a module that is off. Inside `SwitchWebsiteOn` the module is on by the time it loads. | None: the start page offers the load only while the website is on. |
| WR102 | (phase W2 fix wave, review m2) On the school's own domain, the canonical link, the sitemap's addresses, robots.txt's sitemap line and og:url are built from the stored domain (`schools.website_domain`) over https (`SiteUrls::absolute`), never from the host or scheme the visitor used: `www.` and the bare domain name one address, and a TLS-ending proxy with `TRUSTED_PROXIES` unset no longer writes them `http://`. Photo addresses (og:image, the page's photos) are not among the four and still follow the request; the HANDOFF `TRUSTED_PROXIES` note says so. | Low: a school served only over plain http would name https addresses that do not answer; the go-live line serves https. On a local dev host the canonical says https too. |
| WR103 | (phase W2 fix wave, review m3) The three reorders (albums, Our People groups, a group's people) refuse an empty list or one with an id twice before their transaction (`Positions::refuseMalformed`), as before the simplify commit 407fcbcc, which had moved the check behind the row locks and, in `ReorderPeople`, behind the group's `findOrFail` (an empty list for a group gone meanwhile became a not-found). The simplify commit's "behaviour unchanged" was true for every list a screen sends, not for these two. | None: no screen sends either list. |
| WR104 | (OWNER DECISION 2026-12-12) N23 changed, WR85 superseded: on the public forms a number typed without a country code (`+` or `00`) that has 7 or 8 digits and is not a valid Bhutan mobile or landline (`1712345`, `77 12345`, `1812 3456`, `99123456`) is refused with "Check the number or add the country code." (`reach|website.form.reach_check_number`). `Phone::normalizeAny` keeps 9 to 15 digits typed without a country code (N23 unchanged for those, a ten digit Indian mobile passes) and returns null for the 7 or 8; the new `Phone::isMistypedBhutan` (named `isShortWithoutCountryCode` until WR107) tells `ReceiveMessage::check` which words to use (other junk keeps `website.form.reach_invalid`). Every Bhutan mobile and landline `normalizeWithLandline` takes passes as before; `+` or `00` with 7 to 15 digits passes as before. `STORED_ANY_PATTERN` and the CHECK are unchanged, so rows kept earlier with 7 or 8 digits still satisfy it. `ReceiveMessage` is `normalizeAny`'s only caller. | Low: a visitor from abroad with a 7 or 8 digit number must add the country code. |
| WR105 | (owner follow-up 2026-12-12; controller's ruling) On the public About page a named person with no photo on the site (none chosen, or its public copies not yet written) gets a blank circle of the photo's size (`.photo.photo--round.photo--blank`, `aria-hidden`, no label) so their name lines up with their neighbours'. It is filled with the site's own light neutral `var(--line)` (#F0F0F0), with the demo's stripes and label pill removed; the staff preview keeps the striped placeholder. | Low: the circle is faint on the white section; one CSS value to change. |
| WR106 | (owner follow-up 2026-12-12; controller's ruling on emptiness, builder's on positions) `DeletePeopleGroup` deletes only an empty group of Our People; a group with anyone in it, a nameless (hidden) person included, is refused with "Move or delete the people in this group first." (`group|website.people.group_not_empty`). It needs website.manage like rename and reorder, locks the group's row before looking for its people (SavePerson locks the same row before adding one, so no one is added between the look and the delete), is audited as `website.people_group.deleted`, and is asked to be confirmed on the People screen as the other deletes are. The other groups are not renumbered: their positions keep a gap, as after DeleteAlbum and DeletePerson; the order is unchanged, a new group still goes last (max + 1) and the next move renumbers 1, 2, ... | Low: staff must move people out before deleting a group (one extra step); a gap in positions is never shown. |
| WR107 | (follow-ups fix wave, review M3; controller's ruling) On the public forms a number written with the Bhutan country code (`+975` or `00975`) that is not a valid Bhutan mobile or landline (`+975 1712345`, `00975 1712345`, `+975 171234567`, `+975 12`) is refused with the WR104 words "Check the number or add the country code." (`reach|website.form.reach_check_number`). `975` typed without `+` or `00` is not read as the code: 10 digits without a code may be an Indian mobile starting 975 and stays as typed (`9751712345`). `Phone::isShortWithoutCountryCode` is renamed `Phone::isMistypedBhutan` and covers both shapes; `normalizeAny` and `isMistypedBhutan` have one caller, `ReceiveMessage`, so the staff side (`normalize`, `normalizeWithLandline`) is unchanged. | Low: a visitor who typed +975 with a mistyped number is asked to correct it, which is the point. |
| WR108 | (follow-ups fix wave, review M9; builder's ruling) The public site's stylesheet and script are linked with `?v=` and the first 12 hex digits of the file's xxh3 hash (`SiteAssets::url`), on the site's pages and its refusal page, so a returning visitor fetches a changed file at once. The script is versioned too, though the review named only the stylesheet: a stale script beside new markup is the worse failure. A content hash, not the file's time, so a deploy that does not change the file keeps the visitor's cached copy. | Low: each file is hashed once per PHP process (cached in a static); a missing file is linked without a version, not an error. |
| WR109 | (follow-ups fix wave, review M7; controller's ruling) On a public site request a 405 is answered as the site's not-found page with status 404 and no Allow header, so cached routes (which refuse a path with a `.` segment as a 405 under HEAD) and uncached ones (404) agree, and a POST to a site page is a 404 too. The 405 stays in `WebsiteServiceProvider::REFUSALS` for its line; the router's own matcher outcome is unchanged (`CompiledPublicRoutesTest` pins it). | Low: a client that relies on Allow to learn the site's verbs gets none; the site serves GET and HEAD only. |

### Rules added to the stylesheet (N8)

`backend/public/website-assets/css/styles.css` is the demo's file with one marked block at its end ("Added for the school website system"). Checked against `website-demo/css/styles.css` at the phase W1 end: the block is the only difference, and it holds these rules.

| Task | Rule | Why |
|------|------|-----|
| W2 | `@media (prefers-reduced-motion: reduce) { .js .reveal { opacity: 1; transform: none; transition: none; } }` | Scroll-reveal content shows at once for a visitor who asks for less motion. |
| W6 | `.pager { display: flex; justify-content: space-between; gap: 16px; margin-top: 24px; }` | The news list's pager: "Newer" on the left, "Older" on the right. |
| W7 | `.event-row strong a, .past-body h3 a { color: inherit; text-decoration: none; }` and the same selectors with `:hover { text-decoration: underline; }` | Event titles link to their pages in the title's own colour (WR27). |
| W11 | `.field .form-note { display: block; margin-top: 6px; color: #b42318; font-family: var(--font-body); font-weight: 600; }` | A refused form field's reason, as a line under its input, in a red that reads on white. |
| W13 | `ul.events { list-style: none; padding: 0; margin-top: 0; }` | The home page's upcoming events are list items (the demo's are divs): the list's indent and bullets go, as `.events--page` does on the events page. |
| W13 | `.past-event:not(:has(.past-photos)) { align-self: start; }` | A past event with no photos keeps its own height beside one with an album, not a tall empty card (WR58). |
| Follow-up 2026-12-12 | `.photo--blank { background-image: none; background-color: var(--line); }` and `.photo--blank::after { display: none; }` | Our People: a person without a photo gets a plain blank circle the photo's size, so names line up (WR105). |

### Minors list (filled during the build)

Fixed together at the phase W1 end (root `CLAUDE.md` rule 1). "Fixed" means commit `bc77745a` unless another is named; "simplify" means commit `7dea292d`. The review findings are in `.superpowers/sdd/2026-12-10-school-website/task-W2-review.md`, `task-W2-rereview.md`, `task-W3-review.md` and `task-W4-review.md`; the rest are in `progress.md`.

| Minor | What | Outcome |
|-------|------|---------|
| W2-m1 | A typed domain that is only a path (`/hillview.test`) normalised to nothing and cleared the school's live domain. | Fixed: typed text that normalises to nothing is refused (`domain_invalid`); only blank input removes the domain. |
| W2-m2 | The domain race was also matched on the error message's text. | Fixed: the constraint name only (`Violation::is`); the race test still passes. |
| W2-m3 | On a school's domain a POST to a page got the framework's 405 page; `POST /` falls through to the staff redirect. | Fixed in part: a 405 shows the site's own refusal page (WR45). Left: `POST /` redirects to `/schools`, which on a school's domain is the site's not-found page; nothing of the staff side shows. |
| W2-m4 | Photo addresses go inside CSS `url('...')`. | Fixed in W4 (`3033fab5`): `PublicImages::url` refuses a quote, parenthesis, backslash or space, and a test pins every address against a strict pattern in both site modes and the preview. |
| W2-m5 | The PublicSite rule ran twice on the real files. | Fixed: it runs in ArchitectureTest; its canary stays in PublicSiteRoutesTest. |
| W2-m6 | The compiled-routes guard rail lacked a port, an uppercase host, a trailing-dot host and a `./` path. | Fixed: seven rows added, checked with routes cached and uncached. |
| W3-m1 | Text that is not UTF-8 threw a server error. | Fixed in the W3 fix round (`62329860`): refused in words. |
| W3-m2 | A pasted line that is an HTML tag (`<div ...>`, `<p>`, `<!-- -->`) became a block outside any paragraph, its lines run together. | Fixed: a leading `<` is shown as typed (WR44). |
| W3-m3 | A test comment said "Seven items" for nine. | Fixed in the W3 fix round (`62329860`). |
| W3-m4 | The raw-output guard looked only for `{!!` and PHP tags, not an `HtmlString` passed to `{{ }}`. | Fixed: a test pins that nothing in the Website module names `HtmlString`, `Htmlable` or `toHtml`. |
| W3-m5 | A regular-expression failure in SafeText would give empty text silently. | Left: the review could not cause one with text of 200 KB or less, the result is empty rather than unsafe, and a branch no test can reach would break the 100% mutation bar on `Website\Text`. |
| W3 note | `nofollow` on the school's own links. | Recorded for the owner as WR46. |
| W4-m1 | A photo uploaded just after its event was unpublished could go public (the event's status was read from the caller's copy). | Fixed: the event's status is read from the database under its row lock inside the upload; a test covers stale copies both ways. |
| W4-m2 | A batch upload for neither an album nor an event was accepted. | Fixed: refused (LogicException). |
| W4-m3 | `DeletePhoto` takes a photo that belongs to no album or event. | Left: a post's cover is such a photo, and SavePost and DeletePost remove it through DeletePhoto. Carry for W9: a page box's photo is protected by its own restricting foreign key, as a post's cover is (WR10). |
| W4-m4 | Writing a photo's public copies had no retry and no record of a last failure. | Fixed: 5 tries with the delete job's backoff; the last failure is logged and reported. |
| W4-m5 | The original is decoded once per width (three times). | Left: speed only, small at pilot volumes; on the go-live hardening list, with real sample files (root `CLAUDE.md` rule 6). |
| W4-m6 | The preview address was said to be checked but was not. | Fixed: the docblock says what holds (the public address is checked; the preview's is a signed route of a slug and a UUID, pinned by the test's strict pattern). |
| W4-m7 | No test for a rolled-back publish or withdraw. | Fixed in the W4 fix round (`45dc7572`). |
| W4-m8 | An over-long alt text was refused as missing. | Fixed: `website.photos.alt_too_long` in all three photo Actions. |
| W4-m9 | Three writes and three audit rows per uploaded photo. | Left: two audit events per publish is the recorded W4 behaviour, and fewer rows change nothing that is public; revisit if the audit list proves noisy. |
| W4-m10 | Two covers chosen at once for one album gave a server error. | Fixed: refused in words (WR43). |
| W4-m11 | A one-year cache header means a CDN may keep a withdrawn photo. | Recorded in WR16 and in HANDOFF's go-live notes. |
| W4-m12 | A web server listing `public/website-media/` would show every school's ids. | In HANDOFF's go-live notes: listing off on the server and the bucket. |
| W5-m1 | ARCHITECTURE §8.3 named only `Notifier::send`. | Fixed in the docs commit: §8.3 names `Notifier::email` too. |
| W5-m2 | EmailChannel repeated SmsChannel's "lost delivery" logic. | Fixed (simplify): one `LostDelivery::mark`, used by both channels. |
| W6-m1, W7-m1 | Two posts or events saved in the same instant with the same new slug gave a server error. | Fixed: refused in words (WR42); the slug code is shared (`Website\Slugs`, simplify). |
| W6-m2, W7-m2 | The `.pager` rule and the event title link pair must be listed. | Fixed: listed under "Rules added to the stylesheet". |
| W8-m1 | The album screen repeated the event form's photo panel. | Fixed (simplify): `Livewire\PhotoPanel` trait, one `partials/photo-panel` view, neutral `website.photo_panel.*` words; the Up and Down swap is `Livewire\OneStep`, used by the gallery list too. |
| W8-m2 | `PublicSite::albums()` loads every public photo. | Left, as WR26: a pilot school's gallery is small; a limit or pager can come in W13 or later. |
| W8-m3 | A refused album delete spoke of "this photo". | Fixed: `website.album.photo_in_use`, in the album's words (WR41). |

### Phase W1 review fix wave

Fable's whole-phase review is `.superpowers/sdd/2026-12-10-school-website/phase-W1-review.md`; the fix wave's report is `phase-W1-fixwave-report.md` beside it.

| Finding | What | Outcome |
|---------|------|---------|
| I1 | An empty bullet line made an empty list item, or under a line of text stripped that paragraph of its `<p>`. | Fixed (`3cce92dd`, WR47). |
| I2 | A photo whose public copies were never written had no sign on the staff side and, in an album, no way to try again. | Fixed (`29b8df2d`, WR49); HANDOFF: the main queue worker must run. |
| M1 | The post Actions read status and cover from the caller's copy. | Fixed (`15c040ad`): `WebsitePost::lockAsStored()` in SavePost, PublishPost and UnpublishPost. |
| M2 | Deleting an album or event while photos were being uploaded to it gave a server error. | Fixed (`15c040ad`, WR52). |
| M3 | `/events` sanitises every past write-up on every request. | Deferred to W13 with WR26 (WR54). |
| M4 | `SafeText::clean()` crashed PHP on deeply nested stored HTML. | Fixed (`ff71407e`, then measured on the parsed tree in the follow-up commit named in the fix-wave report, WR48); mutation score of `App\Modules\Website\Text` still 100%. |
| M5 | An event's length had no bound; the calendar loops once per day. | Fixed (`032b4eea`, WR50). |
| M6 | Staff host settings: a scheme or port never matched; `.env.example` named neither setting; the two caches must be rebuilt together. | Fixed (`1f328414`, WR51). |
| M7 | Staff thumbnails loaded the full-size originals, one `files` query each. | Fixed (`dde20532`, WR53). |
| M8 | Two transactions hold row locks during image work. | Recorded, no change (WR55), with W4-m5 on the go-live hardening list. |
| M9 | An inactive school's public photos stay reachable. | Added to WR16's wording, for the owner to confirm with the switched-off case. |
| M10 | `PublicSite::publicPhotos` had an opt-out for photos that are not public. | Fixed (`2c3ba803`): the cover-first order is the `WebsitePhoto::coverFirst` scope; a guard-rail test keeps any true or false switch off `PublicSite`. |
| M11 | The gate report's ruling on the lone `+` claimed more than the code did. | Wording corrected in `phase-W1-end-report.md`; after I1 the plain wording holds. The ledger never copied it. |

### Phase W2 minors (W9 to W13)

Fixed together at the phase W2 end (root `CLAUDE.md` rule 1). The findings are in `.superpowers/sdd/2026-12-10-school-website/`: `progress.md` (RR-m1 to RR-m5 from the W1 fix wave re-review, and the W13 list), `task-W9-review.md`, `task-W11-review.md` and the W10 to W13 reports. The gate report is `phase-W2-end-report.md` beside them.

| Minor | What | Outcome |
|-------|------|---------|
| RR-m1 | Stored HTML over 200,000 bytes was cut by the sanitizer, and its parse cost grows with depth squared. | Fixed (`b64a101a`): renders nothing, checked before parsing; WR48 reworded with measured figures. |
| RR-m2 | WR55 did not say an album upload also holds up a rename and a gallery reorder. | WR55 reworded. |
| RR-m3 | A `STAFF_HOSTS` entry `//host` was dropped; `user@host` and `host?q` never matched. | Fixed (`e4f51468`). |
| RR-m4 | The PublicSite switch rail caught only a parameter typed exactly `bool`. | Fixed (`e4f51468`): `?bool`, unions, `true`, `false`, `mixed` and untyped, with a canary. |
| RR-m5 | A bullet mark followed only by a zero-width space looked like an empty bullet. | Fixed (`88b4e303`): shown as typed. |
| W9 m1 | A NUL typed in page text gave a server error. | Fixed (`72fcfefb`, WR98). |
| W9 m2 | A dotted box name was silently dropped. | Fixed (`72fcfefb`, WR98). |
| W9 m3 | Publish is two transactions. | Recorded (WR64). |
| W9 m4 | Page photos are re-encoded inside the page row's lock. | Recorded with WR55, on the go-live hardening list. |
| W9 m5 | Each public page reads the Site page (and article and event pages the Home page) again. | Deferred: two to four small queries a view; memoising adds request state for little gain at pilot volume. |
| W9 m6 | The Facebook box takes any https host. | Recorded (WR72). |
| W9 m7 | The contact form answered 405 until W11. | Closed by W11. |
| W9 m8 | Section headings group by text; `Form::status` placement; no "View on site" per Pages row. | `status` moved to `WebsitePage::statusLabel` (`407fcbcc`); the other two deferred (no repeated heading today; a link per row is a feature). |
| W10 | Three reorders repeated one full-set check. | Fixed (`407fcbcc`): `Website\Positions`. |
| W10 | The People screen re-reads every group and person each render. | Deferred: fine at pilot sizes. |
| W10 | `website.photos.not_public` spoke only of events. | Fixed (`b9b3ab9f`). |
| W11 m1 | The raw-body 413 test did not tell the two body limits apart. | Fixed (`5c21b7bf`): fails on the first version. |
| W11 m2 | Untested branches. | Fixed (`5c21b7bf`, `b425769b`); mutation 100%. |
| W11 m3 | N23, a mistyped Bhutan mobile kept as typed. | Owner decision (WR85). |
| W11 m4 | The guard rail allowed ReceiveMessage in all of `Http\Public`. | Fixed (`5c21b7bf`, WR84). |
| W11 m5 | Some form tests run in one address mode. | Kept: those paths do not depend on the mode. |
| W11 m6 | 20 a day per IP across schools behind carrier NAT. | Go-live note in HANDOFF. |
| W11 m7 | The Messages list flattened a message's line breaks. | Fixed (`b9b3ab9f`): `Column::keepLines`. |
| W11 m8 | The dialog said "Reason"; the honeypot label sits in an `aria-hidden` block; the form checks input twice. | "What was done" (`72ba1c22`, WR79); the other two kept (the hidden label reads to no one; the Action stays the authority). |
| W11 m9 | The notice cap takes no lock. | Recorded (WR81). |
| W12 | `SitePages::render` takes `notFound` in its data; `LoadStartingContent` has 14 dependencies; list pages' `lastmod`. | Deferred (one caller; an orchestrator; WR87). |
| W12 | The real school's name in `app/` and in tests. | Kept in `StartingContent` (the pilot's own text, by design); tests no longer type it (`88b4e303`). |
| W13 | Honeypot `nps_office_note`. | Fixed (`5c21b7bf`, WR96). |
| W13 | Messages dialog "Reason". | Fixed (`72ba1c22`). |
| W13 | Page photo box said "Photo" twice. | Fixed (`b9b3ab9f`). |
| W13 | Lightbox label repeated the album's name. | Fixed (`b9b3ab9f`). |
| W13 | Sitemap home without a trailing slash, canonical with one. | Not reproduced (WR97). |
