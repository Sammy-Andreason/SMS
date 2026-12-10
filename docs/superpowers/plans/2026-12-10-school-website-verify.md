# School website plan: verification before the build

**Date:** 2026-12-10. **Plan checked:** `2026-12-10-school-website.md` at HEAD `7ac5ab80`. **Against:** the design (`specs/2026-12-10-school-website-design.md`), the code in `backend/`, the demo at `/Users/sam/Desktop/Sam/web/nazhoen`, the school roles plan, `CLAUDE.md`, `backend/CLAUDE.md`, `docs/ARCHITECTURE.md`. Read only: nothing was run, edited or committed, and the demo folder was not touched.

## Verdict

**Ready after the listed changes.** No Blocker. 15 Important, 16 Minor.

The shape is sound: the module boundary, the host and `/site/{site}` routing, RLS through a Platform middleware, published-only reads through one query class, the public photo area behind one Platform class, and the fit with the roles plan all hold against the code. The Important findings are places where a builder would have to guess, where the tests listed would pass on a wrong build, or where the plan misses a part of the design or the demo.

## What was checked and found real

- Names and paths the plan consumes exist as written: `ModuleList::routeFiles()`, `ModuleManifest` keys (`notifications`, `switch.setupPermission`, `switch.startRoute`), `SwitchModule::switchOnAtSetup()`, `RequireModule` (`module:`), `SetSchoolTenant` (the pattern `SetPublicSchool` copies), `CurrentSchool`, `SchoolClock`, `FileStore::putUpload/contents/temporaryUrl`, `ImageReencoder`, `Notifier`, `Recipient`, `Channel::Email` (already an enum case), `NotificationDelivery` and its columns, `SendSmsDelivery` (the pattern for `SendEmailDelivery`), `Queues::NOTIFICATIONS`, `Phone::normalizeWithLandline`, `Identifier::normalizeEmail`, `EnsurePlatformOwner::authorize()`, `SetSmsCap` (the pattern for `SetWebsiteDomain`), `NavItem::GROUPS`, `AccessContext::require()`, `ActsInSchool::userWithRole()`, `PermissionRegistry::allows()`, the `uniqueWhere`, `tenant`, `tenantForeign`, `enum_check` macros, `tests/Support/MutationScope.php`, the Payables canary at `ArchitectureTest:843`, the pinned forms list in `ScreenPermissionsTest` (line 289 on).
- The framework claims hold: `ThrottleRequests` sorts before `SubstituteBindings` in the priority list (so before a middleware prepended to `SubstituteBindings`); `ControllerDispatcher` passes route parameters by position (`parametersWithoutNulls`), so forgetting `websiteHost` and `site` is needed.
- N2 holds: `RouteWalker::schoolRoutes()` keys on a parameter named `school`, and `webRoutesOutsideTheSchoolChecks()` on URIs starting `s/`; `site/{site}` trips neither.
- N7 holds: the banned-word scan reads `app, routes, lang, database, resources, config, bootstrap, tests` under `backend/` and `../mobile/lib`; `website-demo/` at the repo root is outside it. The demo holds the word five times in the four phrasings the design rewords.
- N12 holds: `assets/img/academies/fine-arts.jpg` is not in the demo.
- Roles plan: `platform.files.download` stays on every staff role (`EVERY_STAFF_ROLE`), so a custom "Website editor" can open the signed preview photos; `SyncRolesAfterMigrating` also fires when no migration is pending; `PermissionRegistry::allows()` and `ActsInSchool::userWithRole()` survive that plan.

## Findings

### Important

**I1. Content still stays hidden when `main.js` fails, and the failsafe changes the look (N8, W2 failsafe, Review Focus 2, W13 step 3).**
The demo hides more than `.reveal` under `.js`: `styles.css:270` sets every testimonial `.quote` to `visibility: hidden` until the carousel script marks one `.current`. With `main.js` blocked or throwing, all quotes stay hidden; the CSS failsafe covers only `.reveal`. All of `main.js` is one script, so an error in an early block also stops the later ones. Separately, `animation: reveal-failsafe 0s 1.5s forwards` shows every `.reveal` 1.5 s after load, so nothing below the fold fades in on scroll any more: a visible change from the demo.
*Change:* replace the CSS animation with a script guard in `public/layout.blade.php`: the script tag carries `onerror="document.documentElement.classList.remove('js')"`; the inline head script that adds `js` also sets a 3 second timer that removes `js` unless `window.__siteReady` is true; `main.js` sets `window.__siteReady = true` as its last line (a named change in N8). Keep only the `prefers-reduced-motion` rule in the stylesheet. Reword the W2 test to "the layout removes the js class when main.js fails or never finishes", and add to W13 step 3: "with main.js blocked, both quotes and every `.reveal` block are visible after 4 seconds; with it loaded, a block below the fold is still hidden until scrolled to".

**I2. The forms' CSRF token and session are not specified, and no test can catch a missing token (W11, W2).**
Public routes load inside the `web` group, so `PreventRequestForgery` applies to both POSTs. It is skipped while tests run (`runningUnitTests()`), so a form without `@csrf` passes every test in the plan and answers 419 to every real visitor. The plan never mentions the token.
*Change:* W11 Interfaces: "both forms carry `@csrf`; the public pages keep the `web` group (session, flashed errors and old input)". Add tests: `it('puts a CSRF token field in both forms')` (asserts `name="_token"` in the rendered HTML) and `it('answers a POST without a token with the refusal page, with CSRF checking switched on for the test')`. Record as a ruling that anonymous visitors get a session row (database driver) and the cost: session rows from crawlers, cleared by the session lottery.

**I3. Refusals a visitor can meet are the framework's bare pages, not the site's (W2, W11).**
419 (form left open past the session), 429 (rate limit), 413 (size limit) come from middleware before any controller, and with JavaScript off the visitor sees a default error page with no way back. The plan gives the site design only to the unknown-path 404.
*Change:* W2 adds `public/refused.blade.php` (page head, one line, link back) and a renderer registered in `bootstrap/app.php` for requests whose route runs `school.public`: 404, 419, 429 and 413 render it in the site design with the same status; lines `website.public.refused.expired`, `.too_many`, `.too_large`. Tests in W11: each of the three statuses renders the site layout. State that a draft or unknown slug inside a controller renders `not-found` (not a bare `abort(404)`).

**I4. The sanitizer cuts long articles without saying so (W3).**
`symfony/html-sanitizer` truncates its input at 20,000 characters by default (`withMaxInputLength`). `SafeText::MAX_SOURCE` is 20,000 characters of source, and the HTML made from it is longer (tags, escaped characters), so the end of a long article is silently dropped, on save and again on every `clean()`.
*Change:* W3 config: `->withMaxInputLength(200_000)` (check the method name at build). Add `it('keeps the last word of a 20,000 character source')`.

**I5. Pasted plain text survives as words but not as paragraphs and lists (W3, Review Focus 3).**
The plan lets CommonMark make `pre`, `code`, `ol`, headings, then blocks those elements keeping children. The result is bare text outside any `p` and `li` elements with no list around them, which is the "break the page layout" the design forbids; the listed test checks words only. Single line breaks inside a paragraph (an address, a list typed without marks) also collapse into one line.
*Change:* `SafeText::fromSource` pre-processes the source before parsing: trims leading spaces and tabs from every line; escapes a leading `#`, `>`, backtick runs and a leading number followed by `.` or `)`; turns a leading bullet glyph (`•`, `·`, `*`, `–`) and space into `- `. Render soft line breaks as `<br>`. Tests: `it('makes only p and ul at the top level, and li only inside ul, from pasted text')`, `it('keeps a single line break inside a paragraph as br')`. Keep the block and drop lists in `clean()` as the second line of defence.

**I6. A link typed in safe text works in one address mode only (W3, W12, Global Constraint "Both addresses").**
`allowRelativeLinks()` lets `[gallery](gallery)` or `(/gallery)` through. Under `/site/{slug}` the first resolves against `/site/{slug}/news/...` and the second against the staff host's root; the demo's sample article has exactly such a link (`article.html`, "gallery").
*Change:* W3: only root-relative links (`/gallery`, `/news/x`) pass as relative; other relative forms lose the link and keep the words. `components/safe-text.blade.php` prefixes a root-relative `href` with `SiteUrls::base()` (empty on the host, `/site/{slug}` otherwise; add `base()` to W2's `SiteUrls`). W12 starting content writes the article's link as `/gallery`. Test in both modes: the article's gallery link opens the gallery.

**I7. A photo upload can store a PDF for ever (W4).**
`FileStore::putUpload()` accepts every type in `files.allowed`, which includes `application/pdf`, and `files` rows are insert-only with `Keep` retention. `UploadPhotos` has no way to sniff the type before storing (`FileStore` exposes that only for sheets), so "refuses a file that is not a picture" can only be done after the PDF is already stored, or by trusting the browser's claim.
*Change:* W4 Files: modify `app/Platform/Files/FileStore.php`: `putImage(UploadedFile $file, string $module): StoredFile`, as `putUpload` but refusing any sniffed type `ImageReencoder::handles()` does not take (`files.not_an_image`). `UploadPhotos` and `UploadPhoto` call `putImage`. Global Constraint "Uploads" names `putImage`. Test in `PublicPhotosTest`: a PDF named `photo.jpg` is refused and no `files` row or object is written.

**I8. Review Focus 5 is pinned where it cannot be, and two places have no test (W4, W6, W10).**
W4 lists "removes the copies when the item is unpublished or deleted", but no item with a status has Actions in W4 (events get theirs in W7, posts in W6). W7 and W8 test their own withdraw; W6 (post cover) and W10 (person photo) do not, and neither says what happens to the old photo when a cover or portrait is replaced or removed.
*Change:* W4's test becomes "withdraw removes every width; delete removes every width" on `PublicPhotos` and `DeletePhoto`. W6 Interfaces: "`PublishPost` publishes the cover; `UnpublishPost` withdraws it; replacing or removing a cover withdraws and deletes the old photo row; `DeletePost` withdraws and deletes it". W6 test: `it('copies the cover to the public disk on publish and removes every width on unpublish, on delete and when the cover is replaced')`. W10: the same sentence and test for a person's photo (replace, remove, `DeletePerson`), and "a person without a name has no public copies".

**I9. The row-action and form walks will refuse the website screens as planned (W6, W7, W8, W10, W11).**
`ScreenPermissionsTest` (line 107) reports any row action whose permission equals its screen's route permission unless that permission is in `ScreenPermissions::SETUP_SCREEN_PERMISSIONS`. Every website list (posts, events, albums, people, messages) has row actions under `website.manage`, the same permission as its route, so the gates fail from W6, not W11 where the plan first mentions it. Separately, the form walk only covers a public `save()` or the methods in a `SUBMITS` constant; the page form (save draft, publish, discard), the photo panel (upload, reorder, cover, delete) and the People screen write through other names.
*Change:* W6 Files: modify `tests/Support/ScreenPermissions.php`, adding `'website.manage'` to `SETUP_SCREEN_PERMISSIONS` with a docblock clause "the website screens, which only their editors open"; record it as a ruling (it fits the list's stated rule, it does not loosen it). Global Constraint "Staff screens": "a screen that writes through methods other than `save()` lists them in `SUBMITS`". Remove the "check how its row-action walk picks a view-only role" wording from W11.

**I10. The pinned permission map is not in W1's file list, and the roles screen needs a group label (W1, N20).**
`tests/Platform/Authorization/PermissionRegistryTest.php` pins every role's permissions and the key list; adding `website.manage` fails it. If the roles plan has landed, its Roles screen shows one group per module with legend `settings.roles.group.<key>` and its screen test requires every label in `lang/en.json`.
*Change:* W1 Modify list gains `tests/Platform/Authorization/PermissionRegistryTest.php` (`school_admin` and `principal` gain `website.manage`; the key list gains it). W1 lang: `permission.website.manage`, `ui.nav.group.website`, and, when the roles plan has landed, `settings.roles.group.website` ("School website"). Amend N20's "calls nothing of the roles feature" to name that one label. W1 Step 4 adds: "if the roles plan has landed, run `php artisan migrate --database=pgsql_owner` on the dev database so the sync grants `website.manage`".

**I11. `WebsitePage` cannot be walked by the route guard rails as specified (W9).**
`website_pages` is unique on `(school_id, key)` with nine keys. `RouteWalker::pathFor()` makes one factory record per model parameter per route, and W9 has at least two routes with `{page}` (`website.pages.edit`, `website.preview.pages`) walked in the same school, plus the 404 probe in a second school. A factory that picks a key at random collides. The plan also never says `{page}` binds to the model (a `PageKey` in the URL would be reported as an untyped parameter).
*Change:* W9 Interfaces: "`{page}` is the `WebsitePage` id (typed model binding). `WebsitePageFactory` picks the first `PageKey` the current school has no row for, with valid empty content; `EnsurePages` and `LoadStartingContent` fill an existing row instead of inserting." Test: `it('makes nine factory pages in one school without a clash')`.

**I12. The page schema misses parts of the demo, so those parts would be hard-coded or dropped (W9, W10; design "Everything on the site is editable").**
- About ends with a closing band ("Come and see the school for yourself", button "Arrange a visit" to Contact) that the `about` boxes lack.
- The hero headline is two lines (`Locally rooted.<br>Globally competent.`); `hero.headline` is a single `line`.
- The hero's first button and Home's closing band point at `admissions.html#inquiry`; `internal()` is "a site page name", with no anchor.
*Change:* `about` gains `cta.line`, `cta.button`. `hero.headline` becomes `text(120)` rendered escaped with line breaks as `<br>`. `internal()`'s fixed list is written out: `home, about, academics, academies (academics#academies), admissions, enquiry (admissions#inquiry), events, news, gallery, contact`. State that each page's closing band button target is fixed in its view (Home: enquiry; About: contact; Academics: gallery) and that the section headings "Upcoming events", "News & updates", "Life at NPS" and the nav and footer link labels are fixed text through `__()`. W10's test asserts About's closing band.

**I13. A phone number from abroad typed without `+` or `00` is turned away, against the design (N11, W11).**
The design: "the forms accept any phone number a visitor types ... so no enquiry is turned away". `normalizeAny` returns null for, say, a ten digit Indian mobile typed as `9812345678`, and the form refuses it.
*Change:* `Phone::STORED_ANY_PATTERN = '^\+?[0-9]{7,15}$'`; `normalizeAny`: a Bhutan mobile or landline as today; else `+` or `00` and 7 to 15 digits stored with `+`; else 7 to 15 digits stored as typed, without `+`. Test list gains "a foreign number typed without a country code is kept as typed". If the owner prefers refusing, record it as a ruling against the design sentence.

**I14. The honeypot is named `website`, which browsers fill in, and a caught message is thrown away (W11).**
Autofill treats a text field named `website` as the visitor's web address and often ignores `autocomplete="off"`. A parent whose browser fills it gets the thank-you line and the school never hears of the enquiry.
*Change:* name the field `nps_office_note` (no autofill meaning). A filled honeypot stores the message with a new column `suspected_spam` bool (default false), queues no email, and the Messages list hides such rows behind a "Possible spam" filter. Data model, the W11 test ("stores it as possible spam, emails nothing, answers as success") and the design's "hidden honeypot field" all still hold. Hide the field with an inline off-screen style, not `hidden` or `display:none`.

**I15. `public/robots.txt` exists and wins over the route; the `/site/{slug}` copy is indexable (W12).**
The web server serves the static `backend/public/robots.txt` before PHP, so `GET /robots.txt` in `Routes/public.php` is never reached on a school's domain, and no PHP test can see that. Once the domain is pointed, the same pages also answer under `/site/{slug}` on the staff host with nothing telling search engines which is the real one.
*Change:* W12 Files: delete `backend/public/robots.txt`; add a staff-host `GET /robots.txt` in `routes/web.php` answering `Disallow: /`; the host-mode route names the sitemap. Layout: in `slug` mode every page carries `<meta name="robots" content="noindex">`; in `host` mode a `<link rel="canonical">` to `SiteUrls::absolute()`. Drop `/site/{slug}/robots.txt` and `/site/{slug}/sitemap.xml`. Tests: no file `public/robots.txt`; slug-mode pages are noindex; host-mode pages carry the canonical link.

### Minor

**M1. N8 says "four changes" and lists three; the calendar change is underspecified.** List them: form block, news-filter block removed, calendar, and (from I1) the ready flag. For the calendar say: `is-past` uses `data-end` when present; the starting month is the first event whose last day is today or later.

**M2. The photo component needs two rules the demo leaves to JavaScript (Demo to views, W2).** `.photo::after` draws the label pill and `.has-img` (added by `main.js`) hides it; with JavaScript off an empty pill shows on every photo. Write: "a real photo renders with class `has-img` and no `data-label`; the preview placeholder renders `data-label` and no background". Also say the hero is a `background-image` on `section.hero` with the demo's gradient (gradient alone when the photo is empty), and that the two `<noscript>` "This demo form needs JavaScript" notes are removed.

**M3. `routes/web.php` names the module (W2).** Use the loop key: `foreach (routeFiles('public.php') as $module => $file)` with `"module:{$module}"`, so Platform names no module. N3's "a school's domain serves only its site" is not quite true: `/api/*`, `/up` and Livewire's routes are registered outside `routes/web.php` and still answer there. Either add a test and a sentence accepting it, or have `SetPublicSchool`'s host pattern guard those too.

**M4. Staff hosts (N3, W2).** Read the list from an env value (`STAFF_HOSTS`, comma separated) merged with the `APP_URL` host, `localhost`, `127.0.0.1`; treat any IP-literal host as a staff host (a phone on the LAN); add to the go-live line in ROADMAP: "list every staff address in STAFF_HOSTS before pointing the school's domain".

**M5. The public disk (W4).** Make it switchable as `files.disk` is (`WEBSITE_DISK`, default `website`), and say in the §8.1 amendment that production uses a public bucket, since §8.1 allows no local disk there. Build the local URL from the request root, not `APP_URL` (on the school's domain the photos would otherwise load from the staff host and show its address). Add `/public/website-media` to `backend/.gitignore`. Add to N5's cost: a browser or proxy that already fetched a photo keeps it for up to a year (`immutable`), and the address shows the school's id.

**M6. Rate limit key (W11).** Keyed by host or slug plus IP, a sender doubles the allowance by using both addresses. Key by IP alone. Record the cost of 20 a day per IP: visitors behind one mobile-carrier address share it; a failed validation counts as a try.

**M7. Thirty photos in one upload (W4).** PHP's `max_file_uploads` defaults to 20 and the whole batch is one request under `post_max_size`. Cap at 20 a time and add to the go-live line: "`upload_max_filesize` 12M, `post_max_size` 256M, `max_file_uploads` 20 on the server". Tests use tiny fakes and cannot see this.

**M8. Slugs (W6, W7).** `Str::slug()` of a title in Dzongkha is empty (checked). Fall back to `post-` or `event-` plus the first 8 characters of the id. W7 does not say how an event's slug is made: "as W6's rule".

**M9. Page photos (N14, W4, W9).** `DeletePhoto`'s in-use check does not see ids inside page `jsonb`; `PublishPage` withdraws a photo no longer referenced but leaves its row for ever. Say: "`PublishPage` and `DiscardPageDraft` delete the rows of photos neither the published nor the draft content references; `DeletePhoto` is never offered for a box photo". Say where a page photo's alt text is typed (a line under each photo box, default the section's heading).

**M10. Review bookkeeping.** W9's header says per-task review yes; the Task summary table says no, and N13 lists only W2, W3, W4, W11. Make both say W9.

**M11. "styles.css gains one rule" cannot hold (N8, N19, W11).** Tabs as links, the pager, a server-side field error line and the honeypot need styling the demo lacks. Say: tabs reuse `.tab`; the pager uses two `.more-link` links ("Newer", "Older"); a field error is a `.form-note` under the field with `.invalid` and `aria-invalid="true"` on the input; any further rule goes in a marked block at the end of `styles.css`, listed in the ledger and checked in W13.

**M12. Starting photos under `app/` (W12).** The banned-word scan reads every file under `app/` as text, so about 8 MB of JPEG bytes are scanned on every run and a word in a photo's metadata could fail the gate; the photos are also stored twice in git. Read them from `website-demo/assets/` at load (a path in `config/sites.php`), and let `LoadStartingContent` take a photo root so `StartingContentTest` uses three small fixture images; one test loads the real set.

**M13. Housekeeping (W1, W2).** Migration names dated `2027_01_20` sit after the roles plan's `2026_12_10` whichever lands first; harmless, but date them on the build day. `app/Platform/Tenancy/Http/` is a new directory (existing tenant middleware lives in `Authorization/Http`); fine, since only `Platform\Tenancy` may touch the school setting.

**M14. Small test gaps.** W4 or W7: "a photo uploaded to an already published event is copied at once". W8: "an album with no public photo is left off the public page". W11: the 20 a day limit. W12 or W13: fetch every public page after loading and assert no em dash and no banned word in the rendered HTML (the grade field's placeholder in `admissions.html` line 120, the `aria-label`s and page titles live in views and lang, not in the starting content the W12 test reads). W13 step 1: "run the queue worker (`composer dev`), or no photo gets its public copies".

**M15. The email notice (W5, W11).** Say the subject is fixed text plus the kind ("New admission enquiry from the website"); nothing a visitor typed goes into a header, and no Reply-To is set from the form.

**M16. "View on site" (design, Left to the builder).** W6 names the link for posts only. Add it to the event form, the album screen and the page form.

## The plan's notes and rulings

| Note | Judgment |
|------|----------|
| N1 | Sound. `school_settings` is under RLS; a global `schools.website_domain` set by the owner follows the `sms_monthly_cap` precedent and adds no cross-school function. |
| N2 | Sound, verified against `RouteWalker`. |
| N3 | Sound with M3 and M4. The failure direction is the cost stated: a staff address missing from the list shows a 404. |
| N4 | Sound. `Channel::Email` and `to_value` already exist; the delivery row needs no schema change. |
| N5 | Sound. `files` is insert-only (`2026_12_01_000011`). Add M5's cache sentence to the cost. |
| N6 | Sound under the controller's ruling (content deletable and audited; messages and stored originals never). `Auditable` already records `.deleted`. The §3.4 amendment text matches the ruling; keep it pending the owner. |
| N7 | Sound, verified. See M12 for the photos. |
| N8 | Needs I1, M1, M11. |
| N9 | Sound. Cost as stated. |
| N10 | Sound. Extend the check to rendered pages (M14). |
| N11 | Two columns with one set is sound; the phone rule needs I13. |
| N12 | Sound, verified. |
| N13 | Sound; add W9 (M10). |
| N14 | Sound; RLS makes a foreign id unreadable. Needs M9. |
| N15, N16, N17, N18 | Sound. |
| N19 | Sound; see M11 for the pager. |
| N20 | Sound against the roles plan, with I10's label, pinned map and dev database step. No conflict found in files: the two plans share only `lang/en.json`, `ScreenPermissionsTest.php`, `AppServiceProvider` is untouched here. |

## Coverage of the design

Every section of the design has a task: where the site lives (W2), News (W6), Events and event photos (W7), Gallery (W8), Our People (W10), page text (W9, W10), Messages and forms (W11), text and photos (W3, W4), preview (W2, W6, W7, W9), starting content (W1, W12), sharing and search (W6, W7, W12), the roles start (W1). Gaps are I12 (About's closing band, headline, button targets), I13 (phone), M16 (View on site).

## Security points asked about

- Public reads of published content only, for the host's school: holds by design (`PublicSite`, the architecture rule and canary, RLS as `sms_app`). No change needed beyond I3's wording on draft slugs.
- Drafts only through staff preview: holds (`can:website.manage`, `module:website`, noindex).
- Safe text: holds against script and attributes; needs I4, I5, I6.
- Public photo area: holds (one writer, path and type guard, job re-checks `public`); needs I7 and I8.
- Form spam limits: hold; needs I2, I14, M6.
- No data from other modules: holds (`dependsOn: []` and the import canary).
- Host routing and `/site/{site}`: holds; M3, M4, I15.
- RLS: holds; every table is `tenant()`, and the public middleware sets the school the way `SetSchoolTenant` does.
