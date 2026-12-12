# School website, built into the system (design)

**Date:** 2026-12-10. **Status:** builder check done; draft for the owner's approval.

## Intent

The pilot school (Nazhoen Pelri School, Thimphu) gets its public website from this system instead of WordPress, so school staff keep it up to date themselves from the staff side they already sign in to: news, events, event photos, the gallery, the people and the page text. The look is the static redesign demo at `/Users/sam/Desktop/Sam/web/nazhoen`, which the principal is being pitched with; the live site must look the same.

## What the owner decided

- The website is built into this system, not WordPress, so staff update it themselves.
- Only this school for now. Other schools are not considered yet.
- What staff publish goes live at once; no approval step.
- Everything on the site is editable by staff in this build; there is no "first version" with a smaller scope.
- Who may edit: a permission on the website, held by default by the principal and the school admin, and given to anyone else through a role (the school roles feature, `2026-12-10-school-roles-design.md`, built first).
- Approach A: the system serves the public pages itself, from the demo's own markup and styles.

## Goals

- Every page of the demo, served by the system at the school's address, looking the same at phone and laptop width (the demo's 640 px and 1024 px breakpoints).
- Staff edit everything on it from a "Website" area on the staff side.
- The admission enquiry and contact forms work: each message is kept in the system and the school is emailed.
- Pages are fast and shareable: resized photos, page titles and descriptions, and link previews (Open Graph) for posts and events.

## Non-goals

- Websites for other schools, themes, or a choice of layouts.
- A free page builder or raw HTML editing.
- Online applications, payments, a parent portal or sign-in on the public site. The admission enquiry is a message, not an application (online admissions is Stage 5).
- Comments, newsletters, search, a Dzongkha version.
- Moving the web address. Pointing nazhoenpelri.com at the system happens at go-live (Stage 1A).

## Anti-goals (a failure even if it works)

- Anything from inside the system (students, fees, staff records, documents) is reachable from the public site.
- Text a staff member types can run script or break the page layout.
- A visitor can read drafts, or another school's content.
- The public site slows the staff side, or a burst of form spam floods the school's inbox.
- The live site looks worse than the demo the principal approved.

## Constraints

- Laravel 13, Livewire 4 for the staff screens with the in-house UI kit, Postgres with per-school RLS (every new table school-scoped), PHPStan max, Pest, tests first. No Filament.
- Copy rules: no em dashes in new staff-side text; the product says "facilitator". The demo's own public text is the school's content and is kept as written, except that em dashes in it are replaced as the owner's no-em-dash rule applies to client-facing text.
- Design rules from the demo: brand cyan `#03C6F6`, white everywhere else, no dark background blocks; Plus Jakarta Sans and Inter; the contrast tokens `--blue-ink` and `--ink-on-blue` must not regress. The public site keeps the demo's `css/styles.css` and `js/main.js` as its own assets, separate from the staff UI kit.
- The demo works with JavaScript off (accordion open, filters on "All", lightbox falls back to the image); keep that. Scroll-reveal must never leave content hidden.
- Uploads go through the existing file store and image re-encoding (`App\Platform\Files`), with size and type limits. Public photos are served in resized versions.
- Mail: the school's enquiry notices go through the app's mailer (the dev mailer logs).

## Approaches

1. **The system serves the public pages (chosen by the owner).** One system to host and back up, instant publishing, real pages for search and link previews. The public site and the staff side share a server, which is fine at one school.
2. Keep the static demo hosted separately and load news and events from the system with a script. Rejected: two things to host, link previews and search miss script-loaded content, and the news is blank when the system is down.
3. The system writes static pages on each publish and copies them to a separate host. Rejected: the most moving parts and slower publishing, to guard against downtime that one school does not need protecting from.

## Design

### Where the site lives

- A new `Website` module. Public routes with no sign-in, resolved to the school by the request's host name (a setting per school, `website.domain`, e.g. `nazhoenpelri.com`), so the school's own address shows its site. For local work and before the domain is pointed, the same pages are also served under `/site/{school:slug}`.
- Public requests set the school context the same way staff requests do, so RLS applies; they read only published content.
- Pages: Home, About, Academics, Admissions, Events, News & Updates (list and one article), Gallery, Contact, as in the demo, plus a 404 page in the same design.

### What staff edit (all under "Website" in the staff menu, permission `website.manage`)

1. **News & Updates.** Title, kind (News, Notice, Circular, Vacancy), date shown, cover photo (optional), short summary, article text. A vacancy adds job type (e.g. Full-time) and an "apply by" date. Draft or published; published shows at once; can be unpublished, edited and deleted. The News page filters by kind with the demo's tabs, newest first, paged.
2. **Events.** Title, start date, optional end date (several days), optional time or all day, place or short line (e.g. "By appointment"), type (School event, Parents, Academic, Holiday), short note. Draft or published. Upcoming events show on the calendar and list; once an event's last day has passed it shows under "Past events" with its write-up and photos, if staff added any.
3. **Event photos.** On a past or current event: upload several photos at once, reorder, pick the cover, add a short write-up. Shown as the demo's past-event album with the lightbox.
4. **Gallery.** Albums (name, order), each with photos uploaded several at once, reordered, with a cover and an optional caption per photo.
5. **Our People.** Three groups (Board members, Management team, Facilitators), each person with photo, name, role, in the order shown. Groups' names editable.
6. **Page text, as filled-in boxes per section** (no free layout):
   - Home: hero photo, eyebrow line, headline, sub-line and its two buttons' text; the four numbers with labels; the quotes (text, name, title, portrait, order); the "Why NPS" photo, heading, text and points; the three Academies cards (photo, title, line); the "Life at NPS" strip uses the gallery's covers; the closing band's line and button text.
   - About: story photo, heading and paragraphs; the principal's welcome (photo, quote line, message, name and title).
   - Academics: the four Place-Based Education steps; the curriculum clusters; the Academies section text and three cards.
   - Admissions: the four steps, the documents list, the FAQ (question and answer, order, add and remove).
   - Contact and footer: email, phone, address, Facebook link, map location, footer line.
   - Each page's title and description for search and link previews.
7. **Messages.** A list of admission enquiries and contact messages (newest first, with who, how to reach them, child and grade for enquiries, message, date), marked as handled with a note. Each new message also emails the school's website contact email.

### Text and photos

- Article text and other long text use a small, safe format: paragraphs, bold, italic, links and bulleted lists, nothing else, stored and shown so no script or layout can come through.
- Photos: JPEG, PNG or WebP up to a set size, re-encoded on upload, and saved in a few widths (for phone, laptop and the large lightbox view). Each photo has alt text, defaulting to the item's title.
- **Owner's ruling (2026-12-10): website photos live in a separate public area, with permanent, cacheable addresses.** This is an exception to ARCHITECTURE §8.1 (private bucket, signed short-lived links) for website photos only; every other file stays private and served as today. The public area holds only photos a website editor uploaded for the site; a guard test proves no other file kind can be written there, and the architecture document is amended to say so. Unpublishing or deleting an item removes its photos from the public area.
- When a photo slot is empty, the public page leaves the slot out or uses the section's fallback; the demo's striped placeholder shows only in the staff preview.
- **Preview (controller's call):** a draft post or event, and a page whose text is being edited, has a Preview that renders the public page with the draft, visible only to signed-in staff with `website.manage`. Visitors never see drafts.

### Forms on the public site

- Admission enquiry: parent or guardian name, email or phone, child's name, grade, message. Contact: name, email or phone, message.
- **Phone numbers (controller's call, narrowed by the owner 2026-12-12):** the forms accept a Bhutan mobile or landline and a number from abroad, written with its country code or typed as 9 to 15 digits without one. A number that looks like a Bhutan number mistyped is refused with "Check the number or add the country code.": 7 or 8 digits without a country code that are not a Bhutan number (WR104), or a number written with +975 or 00975 that is not one (WR107). Stored under its own pattern and CHECK, as suppliers' landlines are (`Phone::STORED_WITH_LANDLINE_PATTERN` is the precedent), not the +975 mobile-only rule.
- Protected against spam with a hidden honeypot field, a per-address rate limit, and a size limit. A sent form shows the demo's thank-you line.
- The emailed notice goes out through the queue like other notices.

### Starting content

The module ships the demo's content as the school's starting content, so the live site starts identical to the demo and staff then edit it.
- **Frozen copy (controller's call):** the demo folder is copied once, as it stands when the build starts (including its uncommitted changes and photos, excluding `assets/img/_originals/`). Later changes are made by staff in the system, not in the demo folder.
- **"Teacher" (controller's call, the owner's facilitator rule):** the four places the demo says "teacher" are reworded, and the guard rail stays as it is: "Parent–facilitator conferences"; "facilitators guide the learning, so children feel in control of their education"; "Community organisations and businesses join as real-world guides"; "expert facilitators from around the world".
- Placeholder names ("Name Surname") and the demo notes ("Demo note: ...") are not carried into public text. A person row without a real name is kept but hidden from the public until staff fill it in; collecting the names goes on the go-live checklist.
- **The current site (controller's call):** the existing nazhoenpelri.com is a single page with an external form, so nothing is imported and no redirect map is needed.

### Sharing and search

Each page has a title and description; articles and events have Open Graph tags with their cover photo; a sitemap lists the public pages, published posts and events.

### Starting with the roles feature

`website.manage` is declared in the module manifest and granted by default to the principal and school admin roles; with the roles feature, a school can give it to a custom "Website editor" role.

## Left to the builder

- Table design, the exact route names, how the host-to-school lookup is cached, and the image widths.
- How the demo's markup becomes Blade views and components while keeping its classes and structure.
- The staff screens' layout within the UI kit, and a "View on site" link from each item.
- The rich-text editor used on the staff side for the small safe format, if any library is needed (latest version, unpinned), or a plain textarea with simple marks.
