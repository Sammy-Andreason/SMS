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
- **JavaScript off.** Every public page works with JavaScript off: FAQ `details` open natively, news tabs are links, the event list shows without the calendar, a lightbox link opens the large photo, the forms post normally. Scroll-reveal never leaves content hidden, including when `main.js` fails to load (W2's CSS failsafe).
- **Both addresses.** Every public page test runs in both modes with `dataset('site modes', ['host', 'slug'])` and `siteUrl(School $school, string $mode, string $path): string` from `tests/Support/Website.php` (W2), so a 404 or a link is never right in one mode only.
- **Public reads.** Public controllers read only through `Website\Queries\PublicSite`, and every method there returns published rows only. Drafts render only through the staff preview routes under `can:website.manage`.
- **Module boundary.** `Website` declares `dependsOn: []` and imports only `App\Platform\...` (a canary pins it, W1). Platform code added here imports nothing from `Modules`.
- **Uploads.** Every photo goes through `FileStore::putUpload()` (sniffed type, size limit, re-encoded) into the private store under module key `website`; only `Platform\Files\PublicImages` writes to the public disk.
- **Staff screens.** Livewire class components under `Livewire/`, the kit's layout and fields, `#[Locked]` ids, every change through an Action that checks `AccessContext::require(WebsitePermission::MANAGE)`, every text through `__()` with its key in `lang/en.json`.
- **Quality.** PHPStan at max with no baseline, Pest, Pint. Tests are written first.
- **Packages.** Install at the latest version with no constraint (`composer require symfony/html-sanitizer`). No other package is expected; if one is needed, the same rule.
- **Commits.** On local `main`, never pushed. Each commit message ends with exactly this one trailer line and no `Co-Authored-By` line:
  `Claude-Session: https://claude.ai/code/session_01TXFTEZ2UgiHcmCYE5TCKUF`

## Review Focus

1. **A link typed outside the safe text format** (the Facebook link, the hero's button targets, the map location) carrying `javascript:`, `data:` or another scheme. Expected: refused at save in words; the map location is stored as a place name and only ever built into a Google Maps embed URL by the code. Pinned in W9 (`PageContentTest`).
2. **Content left hidden by scroll-reveal** when `main.js` is blocked, fails, or JavaScript is off. Expected: everything visible within a moment. Pinned in W2 (stylesheet failsafe test) and checked in a browser in W13.
3. **Plain text pasted into the article box from Word, Google Docs or an email** (lines indented by spaces or tabs, numbered lines, bullet glyphs, backticks, a `#` at a line's start). Expected: every word survives as paragraphs and lists; only formatting beyond the safe set is lost. Pinned in W3 (`SafeTextTest`).
4. **An event on its last day, or spanning several days, near midnight.** Expected: it shows under upcoming until its last day has passed in the school's time zone (`SchoolClock::today()`), never by UTC. Pinned in W7 (`PublicEventsTest`).
5. **The old public address of a photo after its item is unpublished, deleted or replaced.** Expected: the copies are gone from the public disk (so the static address answers 404) once the item is unpublished or deleted; a page photo replaced in a draft keeps the old photo's copies until the draft is published, then they are removed. Tests assert on the public disk, not on an HTTP request (the address is a static file). Pinned in W4 (`PublicPhotosTest`) and W9 (`PageDraftTest`).

---

## Plan notes: where the design met the code

Each is a ruling for the ledger (`.superpowers/sdd/2026-12-10-school-website/ledger.md`), with its cost if wrong, for the owner to confirm at the end.

| # | Conflict | Resolution | Cost if wrong |
|---|----------|-----------|---------------|
| N1 | The design keeps the domain in a school setting `website.domain`, but `school_settings` is under RLS: a request cannot read it before it knows the school, and ARCH §2.4 allows no sixth cross-school function. | A unique nullable column on the global `schools` row, `website_domain`, set by the platform owner (`Platform\Owner\Actions\SetWebsiteDomain`, beside the SMS cap, as ARCH §8.3 did for `sms_monthly_cap`). Pointing the domain is an operator act at go-live anyway. | Low: a school asks the owner to change its domain. |
| N2 | `/site/{school:slug}`: any route with a `school` parameter is a staff tenant route to the guard rails (`RouteWalker::schoolRoutes`). | The parameter is `{site}` (a slug), as `school.login` uses `{schoolSlug}`. | None. |
| N3 | Module `Routes/web.php` files load inside the staff `/s/{school:slug}` group, and `/` redirects to `/schools`. | Public routes live in the module's `Routes/public.php`, loaded at the top of `routes/web.php` twice: a host group (`Route::domain('{websiteHost}')`, its pattern any host except `config('sites.staff_hosts')`) and a `/site/{site}` group. Staff hosts keep `/`, `/login` and `/s/...` exactly as today; a school's domain serves only its site. | Low: a staff host missing from `sites.staff_hosts` would show a 404 site; the default list holds the `APP_URL` host, `localhost` and `127.0.0.1`. |
| N4 | The emailed notice: `Notifier` is SMS only, `Recipient` holds a +975 mobile, and modules never reach a channel (ARCH §8.3). | W5 builds the email channel in Platform: `Notifier::email()`, a `SendEmailDelivery` job on the notifications queue, a delivery row per email. It also serves Stage 1A's "fee reminders by email". | Low. |
| N5 | `files` is insert-only (Fact) with `Keep` retention on a private disk; `ImageReencoder` does not resize. | The private original stays for ever (never served publicly). "Removes its photos from the public area" means its resized copies: `PublicImages` deletes them. A draft's photos are never copied to the public disk; preview shows them through signed private links. | Low: originals of deleted items use storage. |
| N6 | The design deletes posts, events, albums, photos, people and FAQ items; ARCH §3.4 and owner decision O12 say no screen deletes a row. | Website content tables are Config class (audited), and their screens may delete, as an exception for website content only that the owner approved in this design; each delete asks to confirm and is audited as `.deleted`. Messages are Master and never deleted (marked handled). Nothing else gains a delete. | Medium if the owner meant "unpublish": then the delete actions become archive. |
| N7 | The banned-word scan reads every file under `app`, `resources`, `database`, `lang`, `tests`, `routes`, `config`, `bootstrap`; the demo's HTML holds the banned word five times. | The raw frozen copy lives at the repo root in `website-demo/` (outside every scanned directory), byte for byte. The rewordings live in the extracted starting content (`app/Modules/Website/StartingContent/`). | None. |
| N8 | `main.js` cannot stay untouched: its demo-form handler blocks submit; its news filter is client-side but the list is paged; its calendar reads one `data-date` but events span days; `.js .reveal` hides content if the script never runs. | `public/website-assets/js/main.js` is the demo's file with four changes: the demo-form block becomes required-field marking that lets a valid form submit; the news-filter block is removed (tabs are links); the calendar also reads `data-end` and marks each day; nothing else. `styles.css` gains one failsafe rule (W2). | Low. |
| N9 | "Only this school for now", yet `/site/{slug}` would answer for any slug. | `website` is a switchable module with a start page (`website.start`); public routes carry `module:website`, so a school that has not switched it on answers the same 404 as an unknown slug. Switching on from the start page loads the starting content (W12); the school admin can also switch it on from the Settings modules screen, which loads nothing, so the start page then offers the load and every page renders empty sections meanwhile (W9). | Low: another school switching it on gets Nazhoen's starting content to replace. |
| N10 | The owner's no-em-dash rule applies to the demo's public text. | Each em dash is rewritten by hand in the starting content: a colon after a bold label ("**Real-world projects**: learning happens..."), otherwise a comma, a colon or a new sentence as the sentence reads best; never an en dash or a hyphen standing in for it. The page titles become "Nazhoen Pelri School: ...". En dashes in ranges and in "Parent–facilitator" stay. | None. |
| N11 | The demo has one "Email or phone" field. | One field on the form; stored in two columns, `email` and `phone`, exactly one set (CHECK). A phone is any number a visitor types (`Phone::normalizeAny`, CHECK `Phone::STORED_ANY_PATTERN`), as suppliers' landlines got their own pattern. | None. |
| N12 | The demo references `assets/img/academies/fine-arts.jpg`, which is not in the folder. | The import leaves that slot empty: the public card shows without a photo, the preview shows the striped placeholder. Go-live checklist: get the photo. | None. |
| N13 | The project rule gives a task its own review only where money is posted or the month close is decided. | By the caller's instruction, W2, W3, W4 and W11 (public routes and tenancy, the safe text format, the public photo area, the forms) also get a per-task review. Recorded as a ruling. | Time only. |
| N14 | Page sections hold photos in a fixed set of boxes, some inside lists (quote portraits). | Page content is `jsonb` (published and draft) validated against `PageSchema`; a photo box stores a `website_photos` id, checked on save to be a photo of this school (under RLS). A missing photo renders as an empty slot. | Low: a dangling id shows the section without its photo, never another school's photo (RLS). |
| N15 | The site's logo is the demo's file, and the design lists no logo box. | The logo is a photo box `site.logo` in Contact and footer, imported from the demo. | None. |
| N16 | "The school's website contact email" has no setting. | It is the Contact and footer page's email box; no new setting. | None. |
| N17 | The demo has no page per event, but events need Open Graph tags and sitemap entries. | One event page, `/events/{slug}`, in the article page's markup (page head, cover photo, note, write-up, photos). | None. |
| N18 | The demo's fonts load from Google Fonts. | Kept as in the demo (look is binding). | Low: a privacy note for later. |
| N19 | News is "newest first, paged" with the demo's tabs. | Tabs are links (`?kind=vacancy`), styled with the demo's `.tab.current`, `aria-current="page"`; 10 posts a page with the demo's markup for rows. | None. |
| N20 | The roles feature turns roles into per-school data and syncs new manifest permissions. | `website.manage` is declared and granted the normal manifest way only; this plan calls nothing of the roles feature and declares no `roleRules` (the permission is in no money pair). If the roles plan has landed first, its `SyncRolesAfterMigrating` listener grants `website.manage` to every school's built-in principal and school admin when W1 runs `php artisan migrate` (or `php artisan roles:sync` by hand); W1's grant test reads `PermissionRegistry`'s defaults, and W1 adds one gate-level check through `ActsInSchool::userWithRole`, which holds before and after that feature. | None. |

---

## File Structure

```
website-demo/                                  frozen raw copy of the demo (W1): *.html, css/, js/, assets/ (no _originals)
backend/
  config/sites.php                             staff_hosts (W2)
  config/files.php, config/filesystems.php     public_disk `website`, its disk and storage link (W4)
  database/migrations/2027_01_20_000001_add_website_domain_to_schools.php     (W2)
  public/website-assets/css/styles.css, public/website-assets/js/main.js                          (W1 copy, W2 changes)
  routes/web.php                               public groups at the top (W2)
  app/Platform/
    Tenancy/Http/SetPublicSchool.php, Tenancy/PublicHosts.php                 (W2)
    Owner/Actions/SetWebsiteDomain.php, Owner/Livewire/Schools.php            (W2)
    Files/PublicImages.php, Files/ImageReencoder.php (resize)                 (W4)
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
    StartingContent/{StartingContent.php, photos/**}                          (W12)
    Routes/web.php (staff), Routes/public.php (public)
    Resources/views/{public,components,livewire}/**
  tests/Modules/Website/*, tests/Platform/{Tenancy,Files,Notifications,Owner}/*, tests/GuardRails/PublicSiteRoutesTest.php
docs/ARCHITECTURE.md (§8.1, §2.3 note, §1.6 note), docs/ROADMAP.md (Stage 1A line), docs/HANDOFF.md
```

## Data model

All tables are tenant tables; all class Config (audited, `Auditable`) but `website_messages` (Master, audited). Migrations in `app/Modules/Website/Database/Migrations/`, dated `2027_01_20_*`, created in this order so no foreign key is circular.

| Table | Columns (beyond `tenant()`) | Constraints |
|-------|------------------------------|-------------|
| `website_albums` (W4) | `name` text, `position` int | unique(school_id, name) |
| `website_events` (W4) | `title`, `slug` text; `starts_on` date; `ends_on` date null; `starts_at` time null (null: all day); `place` text null; `type` enum `EventType` (`school`, `parents`, `academic`, `holiday`); `note` text null; `write_up_source`, `write_up_html` text null; `status` enum `PublishStatus` (`draft`, `published`); `published_at` timestamptz null | unique(school_id, slug); CHECK `ends_on is null or ends_on >= starts_on`; CHECK `(status = 'published') = (published_at is not null)` |
| `website_photos` (W4) | `file_id` → `files`; `album_id` → albums null; `event_id` → events null; `alt` text; `caption` text null; `position` int; `is_cover` bool; `public` bool (should have public copies); `public_at` timestamptz null (copies written); `extension` text | CHECK `num_nonnulls(album_id, event_id) <= 1`; partial unique (school_id, album_id) and (school_id, event_id) where `is_cover` |
| `website_posts` (W6) | `kind` enum `PostKind` (`news`, `notice`, `circular`, `vacancy`); `title`, `slug`; `shown_on` date; `summary` text; `body_source`, `body_html` text; `cover_photo_id` → photos null; `job_type` text null; `apply_by` date null; `status`; `published_at` | unique(school_id, slug); CHECK job_type and apply_by null unless `kind = 'vacancy'`; the status CHECK above |
| `website_people_groups` (W10) | `name`, `position` | |
| `website_people` (W10) | `group_id` → groups; `name` text null (null: hidden from the public); `role` text; `photo_id` → photos null; `position` | |
| `website_pages` (W9) | `key` enum `PageKey` (`home`, `about`, `academics`, `admissions`, `events`, `news`, `gallery`, `contact`, `site`); `published` jsonb; `draft` jsonb null; `published_at` timestamptz | unique(school_id, key) |
| `website_messages` (W11) | `kind` enum `MessageKind` (`enquiry`, `contact`); `name`; `email` text null; `phone` text null; `child_name`, `grade` text null; `message` text; `noticed` bool (an email notice was queued); `handled_at` timestamptz null; `handled_by_user_id` → users null; `handled_note` text null | CHECK `num_nonnulls(email, phone) = 1`; email lowercase, no whitespace; phone `~ Phone::STORED_ANY_PATTERN`; CHECK child fields null unless enquiry; index (school_id, created_at) |

Morph-map aliases (`Relation::morphMap` in the provider): `website.post`, `website.event`, `website.album`, `website.photo`, `website.people_group`, `website.person`, `website.page`, `website.message`.

## Demo to views

The public views keep the demo's classes, element structure and order. Each demo block maps to one view or component under `app/Modules/Website/Resources/views/` (anonymous components registered as `site`, so `<x-site::photo>`):

| Demo block (file: section) | View or component | Data |
|-----|-----|-----|
| every page: `head`, `.site-header`, `.site-footer`, closing script | `public/layout.blade.php` (slots: title, description, og, active nav, main) | `site` page content (logo, footer line, email, Facebook, address); `SiteUrls` |
| `.page-head` (eyebrow, h1, `.page-sub`) | `components/page-head.blade.php` | the page's content |
| `.photo` with inline `background-image` | `components/photo.blade.php` (`photo`, `width`, `label`, `class`, `round`) | `SiteUrls::photo()`; omitted when null in public, striped `data-label` placeholder in preview |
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

Staff views use the UI kit only, under `Resources/views/livewire/`.

---

## Phase W1: foundations and content (Tasks W1 to W8)

### Task W1: the Website module, its permission and start page, and the frozen demo copy

**Per-task review:** no (whole-phase review).

**Files:**
- Create: `website-demo/` (copy), `backend/public/website-assets/css/styles.css`, `backend/public/website-assets/js/main.js` (byte copies for now).
- Create in `app/Modules/Website/`: `module.php`, `WebsiteServiceProvider.php`, `WebsitePermission.php`, `Actions/SwitchWebsiteOn.php`, `Livewire/Start.php` + view, `Routes/web.php`.
- Modify: `app/Platform/Ui/NavItem.php` (GROUPS gains `website`, before `settings`), `lang/en.json`, `tests/GuardRails/ScreenPermissionsTest.php` (pinned forms list gains `Start`).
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
```

- [ ] **Step 3: Run** `cd backend && composer test -- tests/Modules/Website/WebsiteModuleTest.php`. Expected: FAIL (module missing).
- [ ] **Step 4: Implement** the files above.
- [ ] **Step 5: Light gates.** `cd backend && composer test -- --parallel && composer analyse && vendor/bin/pint --test && npm run build`. Expected: PASS.
- [ ] **Step 6: Commit** `feat(website): the Website module, website.manage and its start page; the demo frozen into website-demo/`.

---

### Task W2: public routing and tenancy, the public layout, and the preview gate

**Per-task review:** yes (public routes and tenancy).

**Files:**
- Create: `config/sites.php`, `database/migrations/2027_01_20_000001_add_website_domain_to_schools.php`, `app/Platform/Tenancy/PublicHosts.php`, `app/Platform/Tenancy/Http/SetPublicSchool.php`, `app/Platform/Owner/Actions/SetWebsiteDomain.php`.
- Create in `app/Modules/Website/`: `Routes/public.php`, `Site/{SiteContext,SiteUrls}.php`, `Queries/PublicSite.php`, `Http/Public/{SitePages,NotFound}.php`, `Resources/views/public/{layout,home,not-found}.blade.php`, `components/{page-head,photo}.blade.php`.
- Modify: `routes/web.php` (public groups first), `bootstrap/app.php` (alias `school.public`; `prependToPriorityList(SubstituteBindings::class, SetPublicSchool::class)`), `app/Platform/Tenancy/Models/School.php` (`website_domain` property, fillable no; written by the Action only), `app/Platform/Owner/Livewire/Schools.php` + view (a Website domain field beside the SMS cap), `public/website-assets/css/styles.css` (failsafe), `lang/en.json`, `docs/ARCHITECTURE.md` (§2.3: the public website requests; §1.6: the staff hosts), `tests/GuardRails/ScreenPermissionsTest.php` (the owner screen's new save, if its owner walk pins saves), `tests/GuardRails/ArchitectureTest.php` (the `PublicSite` rule).
- Test: `tests/Platform/Tenancy/SetPublicSchoolTest.php`, `tests/Platform/Owner/SetWebsiteDomainTest.php`, `tests/Modules/Website/PublicRoutingTest.php`, `tests/GuardRails/PublicSiteRoutesTest.php`; helper `tests/Support/Website.php`; a fixture public route file under `tests/Fixtures/` for the canary.

**Interfaces:**
- Consumes: `CurrentSchool`, `SchoolModules`, `RequireModule` (`module:website`), the W1 manifest.
- Produces:
  - `schools.website_domain` text null, unique, CHECK `website_domain ~ '^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$'`.
  - `SetWebsiteDomain::handle(School $school, ?string $domain): void`: `EnsurePlatformOwner::authorize()`; trims, lowercases, drops a scheme, a path and a leading `www.`; refuses `domain|owner.schools.domain_invalid`, `domain|owner.schools.domain_taken`, and a staff host (`domain|owner.schools.domain_staff_host`); audited in `platform_audit_events` as `SetSmsCap` is.
  - `PublicHosts::pattern(): string` (route `where` regex: any host but `config('sites.staff_hosts')`), `PublicHosts::schoolFor(string $host): ?School` (lowercased, a leading `www.` dropped, active schools only; one indexed query, no cross-request cache).
  - `SetPublicSchool` (`school.public`): resolves the school from route parameter `site` (slug, active) or else the `websiteHost` parameter; with none answers 404; sets `CurrentSchool` outside any transaction and clears it when the request terminates (as `SetSchoolTenant` does); binds `SiteContext`; no user, no `AccessContext`. Then it calls `URL::defaults(['websiteHost' => $host])` or `URL::defaults(['site' => $slug])` and `$route->forgetParameter('websiteHost')` and `forgetParameter('site')`: Laravel hands route parameters to a controller by position (`ControllerDispatcher::resolveParameters`, `array_values`), so without this `show(string $slug)` would receive the host.
  - `routes/web.php`, first lines: for each `ModuleList::routeFiles('public.php')`, `Route::domain('{websiteHost}')->where(['websiteHost' => PublicHosts::pattern()])->middleware(['school.public', 'module:website'])->name('site.host.')->group($file)` and `Route::prefix('site/{site}')->middleware([...same])->name('site.slug.')->group($file)`. `Routes/public.php` holds `GET /` (`home`) now; later tasks add theirs; a last `GET /{path}` with `where('path', '.*')` (`missing`) renders `not-found` with 404.
  - `SiteContext` (readonly): `School $school`, `string $mode` (`host`, `slug` or `preview`), `bool $preview`.
  - `SiteUrls::to(string $name, array $parameters = []): string` (`site.host.{name}` or `site.slug.{name}`, the host or slug filled by the URL defaults; in preview, where `SetPublicSchool` has not run and no URL defaults exist, it passes the host or the slug explicitly and links to the public URL of the same page on the school's domain if set, else `/site/{slug}`), `SiteUrls::absolute(string $name, array $parameters = []): string`. W4 adds `photo()`.
  - `PublicSite` (Queries): the only class public controllers read through; empty in W2 (the layout reads only `CurrentSchool`'s name until W9). Architecture rule: classes under `Website\Http\Public` may use, of the module, only `Queries\PublicSite`, `Site\*`, the enums and the model classes as types; nothing there calls `::query()`, `::find`, `::where` or `DB::`.
  - Preview gate: staff routes `GET /s/{school:slug}/website/preview/...` under `can:website.manage`, `module:website`, each rendering a public view with `SiteContext::preview = true`, a "Preview" ribbon (`website.preview.ribbon`), `<meta name="robots" content="noindex">` and the striped placeholders. Each content task adds its preview route.
  - The failsafe in `public/website-assets/css/styles.css`: `.js .reveal` also runs `animation: reveal-failsafe 0s 1.5s forwards` to `opacity: 1; transform: none`, and `@media (prefers-reduced-motion: reduce)` shows `.reveal` at once.

**Tests:**
```php
// PublicRoutingTest
it('serves the site of the school whose domain is the request host');            // get('http://nazhoen.test/')
it('serves the same site under /site/{slug} on the staff host');
it('drops www. from the host');
it('answers the same 404 to an unknown host, an unknown slug, an inactive school and a school with the website off');
it('keeps / redirecting to /schools and /login answering on the staff host');
it('serves nothing of the staff side on a school domain');                        // get('http://nazhoen.test/login') is the site's 404 page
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
// Stylesheet failsafe
it('never leaves .reveal hidden: the stylesheet carries the failsafe animation and the reduced-motion rule');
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
  - `SafeText::fromSource(string $source): self`: what staff type, a small set of marks (blank line: new paragraph; `**bold**`; `*italic*`; `[words](https://...)`; a line starting `- `: bulleted list). Parsed with `league/commonmark` (`html_input: 'escape'`, `allow_unsafe_links: false`), then sanitized. Refuses over `SafeText::MAX_SOURCE = 20000` characters with `InvalidArgumentException` (Actions turn it into a `FieldError`).
  - `SafeText::clean(string $html): string`: the sanitizer alone, run again on every render of stored HTML (defence in depth). Config: `HtmlSanitizerConfig` with `allowElement` for `p`, `strong`, `em`, `ul`, `li`, `br`, and `a` with `href` only; `allowLinkSchemes(['https', 'http', 'mailto'])`; `allowRelativeLinks()`; `forceAttribute('a', 'rel', 'noopener nofollow')`; `blockElement` (children kept) for `div`, `span`, `h1` to `h6`, `blockquote`, `ol`, `pre`, `code`, `b`, `i`, `u`, `section`, `article`, `font`, `table`, `tr`, `td`, `th`, `hr`; `dropElement` for `script`, `style`, `iframe`, `object`, `embed`, `form`, `img`, `svg`, `math`.
  - Rendering: Blade shows `SafeText::clean($stored)` with `{!! !!}` only through `components/safe-text.blade.php`; no other `{!! !!}` in the module's views (a test greps).

**Tests:**
```php
it('keeps paragraphs, bold, italic, links and bulleted lists');
it('shows typed HTML as text, never as markup');                          // '<script>alert(1)</script>' becomes escaped text
it('removes javascript:, data: and vbscript: links but keeps their words');
it('strips every on* attribute and style from stored HTML on clean()');    // '<p onclick="x" style="...">' -> '<p>'
it('drops script, style, iframe, img and svg with their contents');
it('keeps every word of plain text pasted with indents, tabs, numbered lines, bullet glyphs and backticks');  // Review Focus 3: CommonMark makes pre, code and ol of these
it('keeps the words of headings, numbered lists and pasted spans and divs in stored HTML on clean()');
it('refuses a source longer than 20,000 characters');
it('forces rel="noopener nofollow" on every link and keeps relative and mailto links');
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
- Modify: `app/Platform/Files/ImageReencoder.php` (`resize`), `config/files.php` (`public_disk`), `config/filesystems.php` (disk `website`: local, root `storage_path('app/website')`, `url` `APP_URL/website-media`, `visibility public`; `links` gains `public_path('website-media')`), `docs/ARCHITECTURE.md` §8.1 and §3.4 (amendments, below), `app/Modules/Website/Site/SiteUrls.php` (`photo`), `WebsiteServiceProvider.php` (morph map).
- Create in `app/Modules/Website/`: `EventType.php`, `PublishStatus.php` (the events table needs both); migrations for `website_albums`, `website_events` (W7 adds its screens; the table is made here so photos can point at it) and `website_photos`; `Models/{WebsiteAlbum,WebsiteEvent,WebsitePhoto}.php` + factories; `Photos/{PublicPhotos,PhotoUrls}.php`; `Jobs/WritePhotoRenditions.php`; `Actions/{UploadPhotos,UploadPhoto,UpdatePhoto,ReorderPhotos,SetCoverPhoto,DeletePhoto}.php`.
- Test: `tests/Platform/Files/PublicImagesTest.php`, `tests/Modules/Website/PublicPhotosTest.php`, an `ArchitectureTest` rule.

**Interfaces:**
- Consumes: `FileStore::putUpload`, `FileStore::contents`, `FileStore::temporaryUrl`, `ImageReencoder`.
- Produces:
  - `ImageReencoder::resize(string $bytes, string $mime, int $maxWidth): string`: same format, at most `$maxWidth` wide, never upscaled, same pixel guard as `reencode`.
  - `PublicImages::WIDTHS = [480, 960, 1600]` (phone, laptop, lightbox). `PublicImages::put(StoredFile $source, string $photoId): void` writes `schools/{school_id}/website/{photo_id}/{width}.{ext}` on `config('files.public_disk')` with `CacheControl: public, max-age=31536000, immutable`; refuses (`LogicException`) a source that is not `image/jpeg`, `image/png` or `image/webp`, is not the current school's, or whose path is not under `schools/{school_id}/website/`. `PublicImages::url(string $schoolId, string $photoId, int $width, string $extension): string`. `PublicImages::delete(string $schoolId, string $photoId): void` (the whole folder).
  - `PublicPhotos::publish(WebsitePhoto $photo): void` sets `public = true` and dispatches `WritePhotoRenditions` after commit; `withdraw(WebsitePhoto $photo): void` sets `public = false`, `public_at = null` and deletes the copies after commit. `WritePhotoRenditions` (SchoolJob, default queue) locks the photo row, writes only while `public` is still true, then sets `public_at`; safe to run twice.
  - `PhotoUrls::public(WebsitePhoto $photo, int $width): ?string` (null until `public_at`), `PhotoUrls::preview(WebsitePhoto $photo): string` (`FileStore::temporaryUrl(..., inline: true)`). `SiteUrls::photo(?WebsitePhoto $photo, int $width): ?string` uses the first in public mode, the second in preview.
  - `EventType` (`school`, `parents`, `academic`, `holiday`) and `PublishStatus` (`draft`, `published`) string enums, with `label(): string` keys `website.event_type.*` and `website.status.*`.
  - ARCH §3.4 amendment (text, after "No delete button for anything"): "Exception, the school website (owner, 2026-12-10, website design): the website's own content (posts, events, albums, photos, people, page list items) is Config class and its screens may delete it, each delete confirmed and audited as `.deleted`. Website messages are not deleted. Nothing else gains a delete."
  - `UploadPhotos::handle(list<UploadedFile> $files, ?WebsiteAlbum $album, ?WebsiteEvent $event, string $defaultAlt): list<WebsitePhoto>` (at most 30 a time, `photos|website.photos.too_many`); `UploadPhoto::handle(UploadedFile $file, string $alt): WebsitePhoto` (a single box's photo, owned by nothing); `UpdatePhoto::handle(WebsitePhoto $photo, string $alt, ?string $caption)`; `ReorderPhotos::handle(list<string> $photoIds)` (one album's or event's); `SetCoverPhoto::handle(WebsitePhoto $photo)`; `DeletePhoto::handle(WebsitePhoto $photo)` (withdraws, deletes the row; refused while a post or person points at it, `photo|website.photos.in_use`). Every Action requires `website.manage`; alt defaults to the item's title.
  - ARCH §8.1 amendment (text): "Website photos (owner's ruling, 2026-12-10). Photos a website editor uploads for the school's public site are also copied, resized, to a separate public disk (`files.public_disk`) at permanent, cacheable addresses `schools/{school_id}/website/{photo_id}/{width}.{ext}`. Only `Platform\Files\PublicImages` writes there, only re-encoded images of a website photo, and only while the item showing it is published; unpublishing or deleting the item removes the copies. The original stays private in `files` like every other file. Every other file stays private and is served as before."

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
it('removes the copies from the public disk when the item is unpublished or deleted');   // Review Focus 5: Storage::disk(public_disk)->assertMissing on every width
it('writes nothing when the job runs after a withdraw');
it('caps an upload at 30 photos and refuses a file that is not a picture, in words');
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
  - `SendEmailDelivery` (SchoolJob, `ShouldBeEncrypted`, `Queues::NOTIFICATIONS`, `$tries = 1`, `failed()` marks the delivery lost): `EmailChannel::deliver(string $deliveryId, string $subject, string $text): void` sends `NoticeMail` (a Mailable, not queued itself) and sets `sent` and `sent_at`, or `failed` with the error class.

**Tests:**
```php
it('queues an email notice after the caller commits, and sends nothing when it rolls back');
it('writes one delivery row on the email channel and marks it sent');       // Mail::fake
it('marks the delivery failed when the mailer throws');
it('refuses a type whose channels do not include email');
it('refuses a recipient email that is not normalised');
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
- Modify: `Routes/web.php`, `Routes/public.php`, `Queries/PublicSite.php`, `module.php` (nav entry News & Updates), `lang/en.json`, `tests/GuardRails/ScreenPermissionsTest.php`.
- Test: `tests/Modules/Website/PostsTest.php`, `tests/Modules/Website/PublicNewsTest.php`.

**Interfaces:**
- Consumes: `SafeText`, `UploadPhoto`, `PublicPhotos`, `SiteUrls`.
- Produces:
  - `SavePost::handle(?WebsitePost $post, array{kind: string, title: string, shown_on: string, summary: string, body: string, job_type: ?string, apply_by: ?string, cover: ?UploadedFile, cover_alt: ?string, remove_cover: bool} $input): WebsitePost`. Title 1 to 150 characters, summary up to 300, body through `SafeText::fromSource`; slug from the title (`Str::slug`), suffixed `-2`, `-3` when taken, kept once published; job type and apply-by only for a vacancy. Saving a published post keeps it published (live at once).
  - `PublishPost::handle(WebsitePost $post)`, `UnpublishPost::handle(WebsitePost $post)`, `DeletePost::handle(WebsitePost $post)` (confirmed in the screen; withdraws and deletes its cover).
  - `PublicSite::posts(?PostKind $kind, int $page): LengthAwarePaginator` (published, `shown_on` desc then `published_at` desc, 10 a page), `PublicSite::post(string $slug): ?WebsitePost`, `PublicSite::latestPosts(int $count): Collection`.
  - Public routes: `GET /news` (`news`, `?kind=` one of `PostKind`, else all), `GET /news/{slug}` (`news.show`). Staff: `/website/posts` (`website.posts`), `/website/posts/new`, `/website/posts/{post}/edit`, `/website/preview/posts/{post}` (`website.preview.post`).
  - `components/og.blade.php`: `og:title`, `og:description`, `og:type` (`article` for a post), `og:url` (absolute), `og:image` (the cover's 1600 copy, absolute; else the home hero's), `twitter:card summary_large_image`.

**Tests:**
```php
// PostsTest
it('saves a draft post, publishes it, unpublishes and deletes it, each audited');
it('keeps the job type and apply-by date to vacancies');
it('gives two posts with the same title different slugs, and keeps a published slug when the title changes');
it('stores the article through the safe text format');
it('refuses every Action and screen to a role without website.manage');
// PublicNewsTest
it('lists published posts newest first, 10 a page, and never a draft');
it('filters by kind with the tabs as links, and marks the current tab');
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
- Modify: `public/website-assets/js/main.js` (calendar reads `data-end`), `Routes/*.php`, `Queries/PublicSite.php`, `module.php` (nav entry Events), `lang/en.json`, `ScreenPermissionsTest.php`.
- Test: `tests/Modules/Website/EventsTest.php`, `tests/Modules/Website/PublicEventsTest.php`.

**Interfaces:**
- Consumes: `UploadPhotos`, `ReorderPhotos`, `SetCoverPhoto`, `UpdatePhoto`, `DeletePhoto`, `PublicPhotos`, `SafeText`, `SchoolClock::today()`.
- Produces:
  - `SaveEvent::handle(?WebsiteEvent $event, array{title: string, starts_on: string, ends_on: ?string, starts_at: ?string, place: ?string, type: string, note: ?string} $input): WebsiteEvent` (end not before start; time `HH:MM` or empty for all day).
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
it('publishes an event\'s photos with it and withdraws them when it is unpublished');
// PublicEventsTest
it('lists an event under upcoming until its last day has passed in the school\'s time zone');   // Review Focus 4: travelTo 23:30 and 00:30 Asia/Thimphu
it('shows a past event with its write-up and photos in the demo\'s album markup, cover first');
it('never shows a draft event or its photos');
it('gives each event a page with Open Graph tags and its cover photo');
it('renders the event list and the past events with JavaScript off');   // the list is in the HTML; the calendar is [hidden]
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
- Produces: `SaveAlbum::handle(?WebsiteAlbum $album, string $name): WebsiteAlbum` (unique name in the school, `name|website.album.name_taken`); `ReorderAlbums::handle(list<string> $albumIds)`; `DeleteAlbum::handle(WebsiteAlbum $album)` (withdraws and deletes its photos). `PublicSite::albums(): Collection` (by position, each with its public photos and count), `PublicSite::albumCovers(int $count): Collection` (for the home mosaic). Public `GET /gallery` (`gallery`); staff `/website/gallery`, `/website/gallery/{album}`.

**Tests:**
```php
it('adds, renames, orders and deletes albums; deleting withdraws its photos');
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
  - `PageSchema::for(PageKey $key): array<string, Box>`, where `Box` is one of `text(max)`, `line(max)`, `safe(max)` (SafeText source), `photo()`, `url(schemes: ['https'] or ['https', 'http'])`, `internal()` (a site page name from a fixed list, for button targets), `place()` (a map place name, at most 200 characters, letters, digits, spaces and `,.-'&`), `email()`, `phone()` (`Phone::normalizeWithLandline`), `list(Box[] fields, min, max)`. Every page has `seo.title` (line 70) and `seo.description` (line 160). Boxes per page (design §6):
    - `home`: `hero.photo`, `hero.eyebrow`, `hero.headline`, `hero.subline`, `hero.primary` and `hero.secondary` (each `label` + `internal` target), `stats` (list of 4: `value`, `label`), `quotes` (list 1 to 6: `text`, `name`, `title`, `portrait`), `why.photo`, `why.eyebrow`, `why.heading`, `why.text`, `why.points` (list 1 to 6: `label`, `text`), `academies.heading`, `academies.line`, `academies.cards` (list of 3: `photo`, `title`, `line`), `cta.line`, `cta.button`.
    - `about`: `head` (eyebrow, title, sub), `story.photo`, `story.eyebrow`, `story.heading`, `story.text` (safe), `welcome.photo`, `welcome.quote`, `welcome.message` (safe), `welcome.name`, `welcome.title`, `people.heading`, `people.line`.
    - `academics`: `head`, `pbe.heading`, `pbe.line`, `pbe.steps` (list of 4: `title`, `text`), `curriculum.heading`, `curriculum.line`, `curriculum.clusters` (list 1 to 8: `title`, `subjects`, `accent` bool), `academies.heading`, `academies.line`, `academies.cards` (list of 3: `photo`, `title`, `text`), `cta.line`, `cta.button`.
    - `admissions`: `head`, `steps` (list of 4: `title`, `text`), `documents.heading`, `documents` (list 1 to 12: `label`, `text`), `faq.heading`, `faq` (list 0 to 20: `question`, `answer` safe), `enquiry.heading`, `enquiry.line`.
    - `events`, `news`, `gallery`: `head` and `seo` only (and `past.heading`, `past.line` for events).
    - `contact`: `head`, `heading`, `place` (map), `address`, `message.heading`.
    - `site` (Contact and footer): `logo`, `name.line1`, `name.line2`, `email`, `phone` (optional), `facebook` (url https), `footer.line`, `footer.address`, `footer.copyright`.
  - `PageContent::validated(PageKey $key, array $input): array` (throws `FieldError` on the box's dotted path; every `photo` id must be a `website_photos` row of this school; unknown keys refused) and typed readers `text(string $path): string`, `html(string $path): string`, `photo(string $path): ?WebsitePhoto`, `items(string $path): list<PageContent>`.
  - `SavePageDraft::handle(WebsitePage $page, array $input): WebsitePage` (stores `draft`); `PublishPage::handle(WebsitePage $page)` (draft becomes published; photos newly referenced are published, photos no longer referenced are withdrawn); `DiscardPageDraft::handle(WebsitePage $page)` (withdraws nothing; deletes photos uploaded only for the draft).
  - `PublicSite::page(PageKey $key): PageContent` (published content; a missing page row reads as empty content, so a school switched on from the Settings modules screen, or by the route walkers' `RouteWalker::switchModulesOn`, still renders every page and preview with empty sections, never a 404).
  - `EnsurePages::handle(): void` (Actions): creates any missing `website_pages` row with empty content; run by the Pages index and by `LoadStartingContent`.
  - `WebsiteContent::isEmpty(): bool` (Queries): no page row has `published_at` and the school has no post, event, album or person. This one definition decides "the school has no website content" everywhere (W12's load, its start-page offer and `SwitchWebsiteOn`); empty rows made by `EnsurePages` do not count as content.
  - Staff: `/website/pages` (`website.pages`), `/website/pages/{page}` (`website.pages.edit`; Save draft, Preview, Publish, Discard), `/website/preview/pages/{page}`.

**Tests:**
```php
// PageContentTest
it('refuses a javascript:, data: or other non-https link in the Facebook box, in words');           // Review Focus 1
it('takes a button target only from the site\'s own pages');
it('builds the map embed from the place name and refuses a URL or markup typed as the place');
it('refuses another school\'s photo id and an unknown box');
it('keeps list lengths to the schema (four stats, three cards, at most twenty FAQ items)');
// PageDraftTest
it('saves a draft that the public never sees, and shows it in preview to website.manage only');
it('publishes the draft at once; a photo replaced in the draft keeps its copies on the public disk until then, then they are removed');   // Review Focus 5: assert on the disk
it('discards a draft and deletes the photos uploaded only for it');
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
- Produces: `SavePeopleGroup::handle(?WebsitePeopleGroup $group, string $name): WebsitePeopleGroup`; `SavePerson::handle(?WebsitePerson $person, WebsitePeopleGroup $group, array{name: ?string, role: string, photo: ?UploadedFile, remove_photo: bool} $input): WebsitePerson` (the photo is published at once); `DeletePerson`; the two reorders. `PublicSite::peopleGroups(): Collection` (groups in order, each with its people that have a name, in order; a group with none is left out). Staff `/website/people` (`website.people`).

**Tests:**
```php
it('adds, renames and orders the three groups, and people within them');
it('hides a person without a name from the public, and shows them once named');
it('renders About, Academics and Admissions from their published content in the demo\'s markup');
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
- Create in `app/Modules/Website/`: `MessageKind.php`, migration `website_messages`, `Models/WebsiteMessage.php` + factory, `Actions/{ReceiveMessage,MarkMessageHandled}.php`, `Http/Public/SiteForms.php`, `Livewire/Messages/Index.php` + view, `components/enquiry-form.blade.php`.
- Modify: `app/Platform/Identity/Phone.php`, `WebsiteServiceProvider.php` (rate limiter), `Routes/*.php`, `public/website-assets/js/main.js` (demo-form block), `components/contact-form.blade.php`, `module.php` (nav entry Messages), `lang/en.json`, `tests/GuardRails/ScreenPermissionsTest.php` (the Messages list and its "Mark handled" row action: one permission covers seeing and acting, so check how its row-action walk picks a view-only role and add the screen the way it expects).
- Test: `tests/Modules/Website/FormsTest.php`, `tests/Modules/Website/MessagesTest.php`, `tests/Platform/Identity/PhoneAnyTest.php`.

**Interfaces:**
- Consumes: `Notifier::email` (W5), `PageContent` (`site.email`), `Identifier::normalizeEmail`.
- Produces:
  - `Phone::STORED_ANY_PATTERN = '^\+[1-9][0-9]{6,14}$'`; `Phone::normalizeAny(string|int|float|null $raw): ?string`: a Bhutan mobile or landline as `normalizeWithLandline`, else a number written with `+` or `00` and 7 to 15 digits as E.164; spaces, dots, dashes and brackets ignored; anything else null.
  - Public `POST /admissions/enquiry` (`forms.enquiry`) and `POST /contact` (`forms.contact`), each `throttle:website.forms`. The limiter (`RateLimiter::for('website.forms')`, keyed by the request's `websiteHost` or `site` route parameter and the IP: `ThrottleRequests` sorts before `SubstituteBindings` in the framework's priority list, so it runs before `SetPublicSchool` sets the school): 3 a minute and 20 a day. A request body over 16 KB is refused (413). Fields: name (1 to 120), `reach` (email or phone, one field), child's name and grade (enquiry, 1 to 120 and 1 to 40), message (1 to 2,000). The honeypot is a visually hidden field named `website` with `tabindex="-1"` and `autocomplete="off"`: filled, the answer looks like success and nothing is stored. Errors return to the form (`#inquiry` or the contact form) with old input; success redirects back with the demo's thank-you line in `.form-success` (not hidden), the em dash replaced.
  - `ReceiveMessage::handle(MessageKind $kind, array{name: string, reach: string, child_name: ?string, grade: ?string, message: string} $input): WebsiteMessage`: `reach` with `@` is an email, else a phone (`reach|website.form.reach_invalid`); then queues `Notifier::email('website.new_message', new Recipient('school', $schoolId, email: $siteEmail), ...)` unless more than 30 notices went out in the last hour for the school (the message is kept, `noticed = false`, and the Messages list shows how many were not emailed). The notice text names the kind, the sender, how to reach them, child and grade, the message, and links to the Messages list.
  - `MarkMessageHandled::handle(WebsiteMessage $message, string $note): WebsiteMessage` (`website.manage`; note up to 500).
  - Staff `/website/messages` (`website.messages`): a kit table, newest first: kind, who, how to reach them, child and grade, message, date, handled; row action "Mark handled" with a note.
  - `main.js`: the form block marks empty required fields and prevents submit only while one is empty; a valid form submits normally.

**Tests:**
```php
// FormsTest
it('keeps an enquiry and queues one email notice to the site\'s contact email');
it('works with JavaScript off: a plain POST stores the message and shows the thank-you line');
it('accepts a landline, a mobile and a number from abroad, and stores each E.164');
it('stores nothing and sends nothing when the honeypot is filled, yet answers as success');
it('refuses the fourth message in a minute from one address with 429');
it('refuses a body over 16 KB and a message over 2,000 characters');
it('stops emailing after 30 notices in an hour but keeps every message');
it('keeps the message and sends nothing, without an error, while the site has no contact email');
it('stores the message in the host\'s school only, and the other school cannot read it as sms_app');
// MessagesTest
it('lists messages newest first and marks one handled with a note, audited');
it('refuses the Messages list and Mark handled to a role without website.manage');
// PhoneAnyTest
it('normalises Bhutan mobiles and landlines, +44 and 0044 numbers, and refuses letters and too few digits');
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
- Create in `app/Modules/Website/`: `StartingContent/StartingContent.php` (every page's content, the posts, events, albums, people groups and rows, as plain arrays with photo paths), `StartingContent/photos/**` (copied from `website-demo/assets/` with the same relative paths, including `logo.jpg`), `Actions/LoadStartingContent.php`, `Http/Public/Sitemap.php`.
- Modify: `Actions/SwitchWebsiteOn.php` (loads the starting content while `WebsiteContent::isEmpty()`), `Livewire/Start.php` + view (while the website is on and `WebsiteContent::isEmpty()`, for example after the school admin switched it on from the Settings modules screen, the start page offers "Load the starting content"), `Routes/public.php` (`GET /sitemap.xml`, `GET /robots.txt`), `docs/ROADMAP.md` (Stage 1A line), `docs/HANDOFF.md`.
- Test: `tests/Modules/Website/StartingContentTest.php`, `tests/Modules/Website/SitemapTest.php`.

**Interfaces:**
- Produces:
  - `StartingContent::pages(): array<string, array>` (keyed by `PageKey` value, valid for `PageContent::validated`), `posts(): list<array>` (the demo's eight posts; the sample article's text as the "Sports Academy wins inter-school meet" body; the others with their title and a one-line summary), `events(): list<array>` (the demo's upcoming and past events with their write-ups and photo paths, all published), `albums(): list<array>`, `people(): list<array{group: string, rows: list<array{name: ?string, role: string, photo: ?string}>}>` (the demo's placeholder names become null; the principal and the founder keep their real names where the demo has them).
  - `LoadStartingContent::handle(): void` (`website.manage`): in one transaction, every row through the module's own Actions (so photos go through `FileStore` and `PublicPhotos`); a photo path that is missing leaves its box empty (Plan note N12); runs only while `WebsiteContent::isEmpty()` (refused otherwise, `form|website.start.has_content`).
  - Text rules: the four rewordings verbatim; every em dash rewritten (N10); no "Name Surname", no "Demo note", no `REPLACE` or `CONFIRM` comment, no "(Demo mode" text.
  - `/sitemap.xml`: absolute URLs of the nine pages, every published post and every published event, with `lastmod`; `/robots.txt` names the sitemap. Both only for the host or slug the request came on.
  - ROADMAP Stage 1A gains one line: "The school website: collect the Our People names (board, management, facilitators) and the Academies fine-arts photo from the school for staff to fill in; point nazhoenpelri.com and www at the server and set it with Website domain in the owner area."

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
it('serves the home page after loading with the demo\'s text and photos');
// SitemapTest
it('lists the pages, published posts and published events, and no draft');
it('uses the school\'s domain on the host and /site/{slug} otherwise');
```

- [ ] **Step 1: Write the failing tests** listed above.
- [ ] **Step 2: Run** `cd backend && composer test -- tests/Modules/Website/StartingContentTest.php tests/Modules/Website/SitemapTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement**; copy the photos from `website-demo/assets/` (never from the demo folder).
- [ ] **Step 4: Light gates.** `cd backend && composer test -- --parallel && composer analyse && vendor/bin/pint --test && npm run build`. Expected: PASS.
- [ ] **Step 5: Commit** `feat(website): the demo's content as the starting content, and the sitemap`.

---

### Task W13: look and behaviour against the demo

**Per-task review:** no (whole-phase review). A checking task: fixes found here are made in place.

**Files:**
- Modify: whichever public view or `public/website-assets/*` a difference points to.
- Evidence: `.superpowers/sdd/2026-12-10-school-website/w13-evidence/` (screenshots).

- [ ] **Step 1: Seed a scratch school.** Switch the website on in a dev school (start page), so the starting content loads.
- [ ] **Step 2: Compare each page** with the frozen demo opened from `website-demo/` at 390, 1024 and 1280 px wide, with Playwright screenshots side by side: Home, About, Academics, Admissions, Events, News, an article, Gallery, Contact, the 404 page. Expected: the same sections, order, colours and type; differences only where content changed (rewordings, hidden placeholder people).
- [ ] **Step 3: JavaScript off** (Playwright `javaScriptEnabled: false`): every page shows all content; FAQ opens; tabs filter by link; a gallery photo opens large; both forms submit and show the thank-you line. Then with `main.js` blocked: nothing stays hidden after 2 seconds.
- [ ] **Step 4: Contrast.** Check that `--blue-ink` and `--ink-on-blue` are unchanged in `public/website-assets/css/styles.css` and that every staff-edited text sits on white or uses `--ink-on-blue` on cyan.
- [ ] **Step 5: Light gates** `cd backend && composer test -- --parallel && composer analyse && vendor/bin/pint --test && npm run build`, then commit fixes, if any, as `fix(website): look and behaviour matched to the demo`.

**Phase W2 end** (after W13): `/simplify` on the phase diff; minors fixed together; full gates (serial and parallel tests, analyse, pint, build); the seed sweeps; mutation testing; the whole-phase review by Fable over both phases' security points (public reads, tenancy by host, the photo area, the forms, the safe text), and one fix wave. Then the owner confirms the ledger's rulings (N1 to N20).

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
| W9 | Page content model and editor; Home, Contact, footer | no |
| W10 | Our People; About, Academics, Admissions | no |
| W11 | Enquiry and contact forms, Messages, email notice | **yes** |
| W12 | Starting content, sitemap, go-live line | no |
| W13 | Look and behaviour check against the demo | no |
