# Stage 3: timetable, class diary, homework and announcements (design)

**Date:** 2026-12-22. **Status:** approved by the owner 2026-12-22, defaults included; question 2 still to be checked with the school. Nothing is built.

## 1. Questions for the owner

Each has a default. Say only which ones are wrong; the rest are built as written.

| # | Question | Default | If the default is wrong |
|---|---|---|---|
| 1 | Do all classes follow the same period times? | Yes: one list of period times for the whole school. A class may have fewer periods, so ELC and PP can finish early. The times may differ by weekday | Medium: each group of classes needs its own times |
| 2 | Is there ever more than one subject or facilitator for one class in one period (a class split into two groups, or two facilitators together)? | No: one subject and one facilitator. Two classes taught together by one facilitator is allowed | High: changes the main table. Please check with the school |
| 3 | Who arranges substitutes? | The principal and the school admin, on the website | Low |
| 4 | When a class facilitator is away, who takes the morning roll call? | The person the office picks on the substitutes screen. If nobody is picked, the principal, as today | Low |
| 5 | A facilitator opens period attendance for a class that is not theirs that period. Refuse? | No. The app offers the right class first, but another facilitator may still take it, and the record shows who did. Refusing could lose marks taken offline after a last-minute swap | Low |
| 6 | The signed feature list says families are told about work "at once". On 2026-12-22 you decided homework goes out with the diary at 15:30 | Your later decision: 15:30, in one message. Homework added after 15:30 goes out within about 15 minutes | Low. Worth telling the school |
| 7 | When both parents use the app, must both sign the diary? | No. One signature per child per day is enough | Low |
| 8 | Can a facilitator write the diary for a day they forgot? | Yes, for today and the last school day only. A late one goes out as an update | Low |
| 9 | Do facilitators need to write the diary on the website too, from the start? | No. The app first. The principal can read every diary on the website and in the app | Medium: adds about two web screens |
| 10 | Do announcements also go by email? | No. In the app and by push, as the PRD says | Low |

**Needed from the school:** its current timetable (Excel or a photo), the period and break times, who teaches what and how many periods a week, and a few pages of the paper diary. The upload template in this design is provisional until the real timetable arrives.

## 2. Intent

Facilitators and parents use this from the first day of the school year. The paper diary goes. The office stops working out substitutes on paper, and every family sees who is teaching their child today.

**Binding sources:** `docs/PRD.md` §6.3, §7.3, §7.4, §7.5, §7.9, §8d; `docs/ROADMAP.md` Stage 3; `docs/ARCHITECTURE.md`. Where this document is silent, the screens in `prototype/mobile_app` decide.

### Goals

- The school can start the year with a timetable it uploads, before the generator exists.
- Today's timetable is right for everyone, substitutes included.
- A facilitator writes up a period once: what was taught, homework, and a note.
- One message per child per day carries the whole diary.
- The principal sees which diaries are written and signed.

### Non-goals

- Results, exams and class tests (Stage 4). Homework marks are stored so Stage 4 can use them, but nothing is counted yet.
- Split classes, two facilitators in one period, rooms, and rotating weeks (week A and B).
- Writing the diary or homework offline. Only attendance works offline (PRD §7.3).
- Reminders before homework is due, chat, and calling a facilitator (Stage 2, a later app update).
- Automatic choice of a substitute. The office always picks.

### Anti-goals (a failure even if it works)

- A private note reaches another family.
- Families see a diary line or homework before it is released, or get a burst of messages for one day.
- Changing the timetable changes what past days show.
- An attendance mark is refused or lost because the timetable changed.
- The generator says "impossible" when it only ran out of time.
- The diary stops working because the school has no timetable yet.

## 3. Approaches

1. **One long build in roadmap order:** timetable, then assignments, then diary. Simple, but the diary waits for the generator. Rejected.
2. **A small shared base, then parts side by side (recommended).** The base fixes the tables and the questions other modules may ask. Then the timetable screens, the diary with homework, and the generator are built at the same time.
3. **Diary first, with no timetable.** Fastest to show parents, but period lines would be reworked once the timetable arrives. Rejected.

**For the generator**, three ways were weighed:

| Way | For | Against |
|---|---|---|
| Our own search in PHP, in a background job (recommended) | Nothing new to host; the size is small, a few hundred lessons a week | Cannot always prove that no timetable exists |
| Google OR-Tools, a ready-made solver | Stronger, and can often prove there is no answer | Adds Python to a server you run by hand |
| Upload only | No work | The generator is in the signed feature list |

If our own search cannot fill the pilot's real timetable, OR-Tools is the fallback. The rest of the design does not change.

## 4. Rules

### 4.1 Period times and the timetable

- **Period times:** up to 12 periods a day (attendance already has this limit), each with a start and end, and named breaks between them. They may differ by weekday. The days are the school's own weekdays.
- **A slot** is one class section, weekday and period, with one subject and one facilitator. The facilitator may be blank in a draft, not in a published timetable. An empty period is allowed.
- **Versions.** A timetable is a draft or published. Publishing sets the day it starts, today or later. A published version is never edited: "Change the timetable" copies it into a new draft with its own start day. Past days always read the version that was in force. Period times belong to the version too.
- **Fixing a mistake.** A version that has not started can be withdrawn. One that has started is replaced by a corrected version starting today; the wrong one is kept as replaced. Diary lines and attendance already written that day stay as they are.
- **Covers already arranged** for days in the new version: kept when the same facilitator still has that period, otherwise removed, and the substitute is told. The publish screen lists them first.
- A version belongs to one academic year. Next year's can be prepared early.
- **Clashes.** A class section cannot hold two subjects in one period; the database refuses it. A facilitator in two sections at once is a warning in a draft. To publish, the office either fixes it or ticks "taught together".
- **Publishing also warns** about empty periods, a subject the class does not have, and an archived facilitator. An archived facilitator blocks publishing; the others do not.
- **Who teaches a section** comes from the published timetable, not a second list. Facilitators then see every section they teach, as well as their own class section.
- **When staff leave the school,** their future periods show as needing a facilitator until a new version is published.
- **Without a published timetable** the app works as in Stage 2: the class and period are picked by hand, and the diary asks for the class and subject. Any facilitator may then write for any class, as with period attendance today. They read their own lines; the class facilitator reads the whole section's.

### 4.2 Upload

- An Excel template with one row per period: class, section, day, period, subject, facilitator's name. **Provisional** until the school's file is seen.
- Unknown or repeated names, a class booked twice and bad days or periods are errors, listed by row. A facilitator booked twice and empty periods are warnings.
- Nothing is saved while there is an error. A clean file becomes a draft, which the office checks and publishes.

### 4.3 Generator

- **What the office enters:** for each section, each subject's facilitator and periods a week; the most periods of one subject in a day (default 2); and when a facilitator is not available.
- **Fixed periods:** the office can lock slots before generating, and the generator works around them.
- **First, simple checks** that can prove a problem, in plain words: "Karma is given 38 periods but only 35 exist", "Class V A needs 36 periods but has 35".
- **Then the search,** in a background job with a time limit. It ends in one of three ways: a complete draft; a proven problem; or "No complete timetable was found in the time allowed", with the best partial draft and the lessons it could not place.
- It never publishes. The result is a draft like any other, and the same input gives the same result.

### 4.4 Substitutes

- **The substitutes screen** (website) shows a day, today by default, and lists every period that needs cover, with the facilitator's name and why:

| Situation | What the screen shows |
|---|---|
| Approved full-day leave, or marked on leave by the office | Needs cover. Future days are listed too, so cover can be arranged early |
| Marked absent by the office, with no leave request | Needs cover |
| Approved half-day leave | "Half day: check which periods". Leave does not record morning or afternoon, so the office chooses |
| Not checked in yet | A hint only, not "needs cover" |
| Anything else, such as a school trip | The office can add cover for any period by hand |

- **Picking someone:** free facilitators are listed first, with how many periods they already have that day. Picking someone who is teaching then, or is away, gives a warning and can still be saved.
- **Roll call** appears as its own line when the class facilitator is away (question 4).
- Saving tells the substitute by push and inbox. Changing or removing a cover tells the person who no longer has it. Several periods saved together make one message.
- **The cover is for that day only.** That day's timetable shows "Rinzin Dorji, covering" to facilitators, students and parents. Families never see the reason.
- **If the facilitator comes in after all,** the cover stays until the office removes it, and the screen flags it. Nothing changes by itself in the middle of a school day.
- **If leave is approved late,** periods already over are not listed.
- A cover that has started cannot be changed. The office can still correct who actually covered, and the change is kept in the audit trail.
- A substitute can take period attendance and write the diary for the covered period, that day and in the allowed late window.

### 4.5 Period attendance and roll call (changes to Stage 2)

- The phone receives the facilitator's periods for today and the next 7 days, covers included, so the right class is offered with no signal.
- The subject is filled in from the timetable.
- The server **never refuses** a period mark because of the timetable (question 5). Every Stage 2 rule on dates, finalised months and conflicts stays as it is.
- **Who takes roll call,** in this order: the person the office picked for that day, even if the class facilitator comes in after all; else the class facilitator; else, when they are on full-day leave or marked absent, the principal. An absent mark is new here: today only leave hands roll call over. This extends the one existing rule, `RollCallTaker`.
- **Offline roll call after a change:** the server accepts a roll call from anyone who was the assigned taker at any time that day, and always from the section's own class facilitator, so a substitute who is replaced before their phone connects loses nothing. The existing "later mark wins" rule settles two of them. Past picks are therefore kept, not deleted.
- The person who takes the roll call that day also answers parents' leave requests for the class, as now.

### 4.6 Class diary

- **For a period:** what was taught (required), homework (optional), a note to parents (optional). Saving again replaces it, so a period never shows two "Taught" lines.
- **Other lines:** a facilitator can add a line for a subject without a period. The class facilitator can write for any subject in their own section.
- **Private note:** to one family. Seen by that child's parents, the writer, the class facilitator and the principal. The child's own login does not show it.
- **Who may write:** the facilitator of that period, the substitute, and the class facilitator. Today or the last school day (question 8).
- **Release:** at the time the school sets, 15:30 by default, on school days. Until then only staff can see it. Changing the time applies from the next day.
- **The day's message:** one per child, naming the classes written up and the homework. A day with nothing written sends nothing.
- **After release:** new lines and changed homework are collected for 10 minutes and go out as one "Diary update" per child. A corrected spelling in "Taught" is shown but sends nothing.
- **Signing:** one tap by any linked parent, with an optional reply. Only after release. The parent who signed can undo it the same day. Earlier days can be signed late.
- **Lines added after signing** show as "added after you signed". The signature stays.
- **Replies** are seen by the class facilitator and the principal.
- **Sign-off list:** the class facilitator sees who has signed, the replies, and who has not, and can remind the rest once per day.
- **The principal** reads every section's diary as it is written, and sees signing rates by class and day.
- **Counting:** a day counts for a child when there was something for them to sign. A child who joins later is not counted for earlier days.

### 4.7 Homework

- Written once, from the diary. **How it is handed in:** nothing to hand in, photo or file, tick when done, or checked in class.
- **Fields:** title, optional instructions, one optional attachment, due day and time (default 09:00 on the next school day), and an optional "marks out of".
- **With nothing to hand in,** it is only a diary line with those details (PRD §7.9): no hand-in list, no marks, and not in the family's list of work to do.
- **Who can see hand-ins and mark them:** the person who set it, while they work at the school, and whoever teaches that subject to that section now. So work set by a substitute, or by a facilitator who has left, always has someone to mark it. The class facilitator and the principal can read it. With no timetable published, the class facilitator can also mark.
- It belongs to one section. Setting it for several sections makes a separate copy for each, so each can be changed alone.
- **Visible to families** from the diary's release, never before.
- **Handing in:** by a parent or the student's own login. Up to 5 pictures or PDFs of 10 MB each; Word files are not accepted. The phone shrinks photos first. "It is on paper" is also a choice, and the facilitator confirms it.
- **Late** work is accepted and marked late. The time is the server's, not the phone's.
- **Undo** is allowed until the facilitator has marked it.
- **Marking:** a mark (halves allowed, never above the total), a comment, or both. The family is told once; a later correction is shown and tells them again only when the mark changed.
- **After someone has handed in or been marked,** the way of handing in and the total cannot change, and the homework cannot be removed. The due time can only move later.
- **A child who joins the section** sees homework that is still open. A child who leaves keeps their record but drops off the list.

### 4.8 Announcements

- The principal or school admin sends to the whole school: all parents, and students who have a login. A class facilitator sends to their own section.
- A title and text, no attachment. Sent at once, by inbox and push.
- A parent with several children gets one copy of a whole-school announcement.
- It cannot be edited after sending. The sender or the principal can withdraw it, and it then shows as withdrawn.
- It is separate from the public website's news.

## 5. Who sees and does what

| | Parent, student | Facilitator | Principal | School admin |
|---|---|---|---|---|
| Timetable | Own class, with covers | Own periods, and their sections | All | Build, upload, publish |
| Substitutes | The name only | Own covers | Arrange | Arrange |
| Diary | Released lines for their child | Write and read their sections | Read all | None by default |
| Signatures | Parents sign | Class facilitator's own section | Rates and lists for all | None by default |
| Homework | See and hand in | Set and mark for their subjects (4.7) | Read all | None by default |
| Announcements | Read | Own class section | Whole school | Whole school |

Every rule is a permission in the role grants, so a school can change it. A section's facilitators are always checked for the day in question, and a parent's access is always through a current link to the child.

## 6. How it fits the code

Design against branch `mobile-app` (which holds the accounting work and the Stage 2 changes for the app), not `main`.

### Modules

| Module | Holds | Depends on |
|---|---|---|
| `Timetable` | period times, versions, slots, teaching loads, availability, generator runs, covers | School, People, Leave |
| `Diary` | diary lines, releases, signatures, homework, hand-ins, marks | School, People, Timetable |
| `Announcements` | announcements | School, People |

- **Homework lives inside `Diary`.** ARCHITECTURE lists `Assignments` and `Diary` separately, but homework is written once and released with the diary, so two modules would need each other. Stage 4 will read marks through a contract, `Diary\Contracts\AssignmentMarks`, when it needs them. ARCHITECTURE is amended when the base lands: §1.2 and §1.4 for this, §1.4 for `StaffCoverNeeds` (used here instead of the unbuilt `LeaveCalendar`), and §8.2 for the generator's queue.
- `Attendance` gains a dependency on `Timetable`. `Timetable` must never depend on `Attendance`.
- All three are switched on for every school at first.

### Contracts the base must fix first

| Contract | Answers |
|---|---|
| `Timetable\Contracts\DayPlan` | A section's or a staff member's periods on a date, covers applied; the sections a person teaches on a date; whether any timetable is in force |
| `Timetable\Contracts\RollCallCover` | Who is picked to take a section's roll call on a date, or nobody; and everyone who was picked at any time that day |
| `Leave\Contracts\StaffCoverNeeds` (new) | Who is away over a range of days and why: full leave, half day, or absent. `StaffAway` is not enough: it leaves out absent marks and half days. Its behaviour does not change |

### Data

All tables are school-scoped, with keys that keep a row inside its school. Main rules held by the database:

- one slot per version, section, weekday and period;
- one published version in force per year and start day (withdrawn and replaced ones are kept); published versions and their slots cannot be changed;
- one active cover per date, section and period, and one active roll-call cover per date and section;
- one "Taught" line per date, section and period;
- one release per section and day, so a job that runs twice sends once;
- one signature per child and day;
- one hand-in per homework and child; a mark between 0 and the total.

Diary lines and attendance store their own subject and staff member. They never look up the timetable to say what happened on a past day.

### Jobs and messages

- **Release:** a scheduled job checks every 5 minutes which schools are due, in the school's own time zone. If the server was down at 15:30, it releases late that same day. After midnight it releases without a message.
- **Updates:** the same 5-minute job sends them, 10 to 15 minutes after the first change.
- **Generator:** its own queue with its own worker on the server (a go-live setup item), one run per school at a time, so it cannot delay sign-in codes.
- **New message types,** all inbox and push, with no email: diary released, diary update, private note after release, please sign, homework marked, cover given, cover removed, announcement. A push never carries names or text, as today.

## 7. Parts and order

| Part | Contents | Starts |
|---|---|---|
| **A. Base** | `Timetable` tables, versions, the three contracts, a simple grid to enter and publish a timetable, demo data | After approval, once the app's server tasks S2 to S5 are committed, or beside them with the shared files merged by hand |
| **B. Timetable screens** | Upload, clash warnings, substitutes, then the attendance and roll-call changes | After A |
| **C. Diary and homework** | All of 4.6 and 4.7, the API and the principal's web view | After A |
| **D. Generator** | Teaching loads, availability, checks, search, screen | After A |
| **E. Announcements** | 4.8 | With C, by the same builder, last |
| **F. App screens** | Timetable, covers, diary, homework, signing, announcements | After the app's base (T1 to T7) and the API of the part it shows |

**Shared files.** B, C and D meet only in `lang/en.json`, `docs/api/openapi-v1.json`, `routes/console.php` and the demo seeder. These are merged one branch at a time, and the API file is regenerated, never merged by hand. B also changes `Attendance`, which S2 and S5 of the app plan touch, so that task waits for them. D adds its own tables and writes only drafts.

**More than two builders.** Root `CLAUDE.md` rule 5 allows two. The owner agreed on 2026-12-22 to go higher for this build, up to 6 in all. B, C and D are three; the app has one or two.

**Reviews.** No part posts money. These still get their own review, because a mistake reaches families or attendance records:

1. the attendance and roll-call changes (B);
2. who can see private notes and unreleased lines (C);
3. hand-in files and who can open them (C).

Everything else is covered by each part's whole review.

**If 31 January is at risk,** cut in this order: announcements (added later, no promised date), then the generator's polish, then photo hand-ins. The generator, substitutes, diary and homework are all in the signed list, so a late one must be agreed with the school.

## 8. My calls

Made without asking. Object to any of them.

- Teaching loads are only for the generator. A school that uploads never fills them in.
- A facilitator booked twice can be published as "taught together".
- The office picks a roll-call substitute directly. The prototype hands roll call to whoever covers any of that person's periods, which can be the wrong person when there are several.
- Families see that a facilitator is covered, never why.
- Diary updates wait 10 to 15 minutes.
- Homework stays with the subject, so a new facilitator for that subject can see and mark earlier work.
- A facilitator marked absent hands roll call to the principal when nobody is picked.
- Marks may be halves.
- The school admin does not read diaries by default, as private notes can be sensitive.
- Whole-school announcements go to families only, not staff.

## 9. Left to the builder

- Table and column names, and the exact permission names.
- The search method inside the generator, and its time limit after a test on real-sized data.
- How the grid editor looks, on the existing web components.
- Rulings on anything not settled here, recorded with their cost if wrong.

## 10. Done when

- The pilot's real timetable is uploaded, corrected and published without help from a developer.
- A facilitator is marked absent, a substitute is picked, and the substitute's phone offers that class for attendance and the diary.
- A parent gets one message at 15:30, reads the diary, hands in a photo and signs.
- Changing the timetable from Monday leaves last week's days as they were.
- The generator fills a timetable of the pilot's size, or says plainly what stops it.
