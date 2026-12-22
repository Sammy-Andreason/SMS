# School app prototype (Flutter)

A clickable prototype of the mobile app for Nazhoen Pelri School. It uses sample data only: there is no server, and nothing leaves the phone. Every person in the prototype shares one set of data, so what a facilitator does shows up when you sign in as the parent.

This is **not** the real app. The real app is built in Stage 2 in `mobile/` (foundation plan Tasks 17 to 20), against the real API.

## Run it

```bash
cd prototype/mobile_app
flutter run                  # on the iPhone simulator or a connected Android phone
flutter test                 # opens every screen for every person and runs the cross-role flows
```

To open already signed in, on Home or with one section open (for screenshots):

```bash
flutter run --dart-define=AS=p-pema                                  # Pema's Home
flutter run --dart-define=AS=p-pema --dart-define=SECTION=parentFees  # Pema's Fees
flutter run --dart-define=AS=p-karma --dart-define=SECTION=facilitatorAttendance
flutter run --dart-define=AS=p-pema --dart-define=OPEN=diary          # or OPEN=discipline
flutter run --dart-define=AS=p-pema --dart-define=OPEN=children       # or OPEN=inbox
flutter run --dart-define=AS=p-tandin --dart-define=OPEN=receipt
flutter run --dart-define=AS=p-karma --dart-define=OPEN=rubric
flutter run --dart-define=AS=p-rinzin --dart-define=SECTION=facilitatorToday --dart-define=CLOCK=09:40   # sets the prototype clock
flutter run --dart-define=OPEN=timeline   # an OPEN value alone signs in as its person (see below)
```

`SECTION` is the key of a Home button (the names in `HomeSection`, `lib/core/models.dart`): `parentOverview`, `parentFees`, `parentWork`, `parentResults`, `parentAttendance`, `parentTimetable`, `parentLibrary`, `parentPrograms`, `parentGuardians`, `parentDiscipline`, `parentAdmissions`, `studentToday`, `studentWork`, `studentTimetable`, `studentResults`, `studentLibrary`, `studentDiscipline`, `facilitatorToday`, `facilitatorAttendance`, `facilitatorDiary`, `facilitatorWork`, `facilitatorMarks`, `principalToday`, `principalApprovals`, `principalReports`, `librarianScan`, `librarianOverdue`, `librarianBooks`, `staffCheckIn`, `staffLeave`, `staffPayslips`, `staffAppraisal`, `staffLibrary`. A section of a role the person does not hold is ignored. There is no `ROLE` or `TAB` any more: every person has one Home.

`OPEN` values (each signs in as its person, with its section open, unless `AS` is given; the list is `screenshotOpens` in `lib/main.dart`):

| OPEN | Opens |
|---|---|
| `diary`, `discipline` | Pema: a diary day, or the discipline record, for Karma Yeshi |
| `inbox` | Pema's Notifications tab |
| `settings` | Karma's Settings tab |
| `children` | Pema's child sheet |
| `receipt` | Tandin hands in her poster and sees the receipt |
| `rubric` | Karma's rubric sheet for his first class |
| `code` | Signed out: the code screen for Pema's phone, with her email masked |
| `no-email` | Signed out: Kinley's phone, 77 30 22 45, with no email on file |
| `controls-office` | Signed out: prototype controls at the admissions and programs cards |
| `controls-guardian` | Signed out: prototype controls at Pema's request that uses Kinley's phone (the match warning) |
| `library` | Karma's library books |
| `ask-leave` | Pema asks leave for Karma Yeshi |
| `leave-asked` | Karma's roll call with "Leave asked by parents" |
| `guardians` | Tashi's parents and guardians |
| `cover-diary` | Rinzin's Diary, with a line for a class he covers |
| `timeline` | Rinzin's Today at 09:40: P1 attendance taken, P2 to take |

## How it is laid out

Everyone gets the same three tabs at the bottom: **Home**, **Notifications** (with the unread count) and **Settings**. Home is a greeting and a grid of buttons, one group per role the person holds, so a facilitator who is also a parent sees "My classes", "My child" and "Me" on one page; there is no switching between roles. A button opens its part of the app as a full screen with a back button and its stage. Where two groups have a button with the same name (Karma's two "Work" buttons), the screen title says which: "Work: my classes" or "Work: Sonam Tenzin" (a facilitator with one or two classes sees them named, "Work: III A"). A parent of two sees the child pill at the top of every screen about one child; the pick is shared. Tapping a notice opens its screen, on the child it is about.

| Group | Buttons |
|---|---|
| School (principal) | Today, Approvals, Reports |
| My classes (facilitator) | Today, Attendance, Class diary (homework included), Marks, Discipline |
| Library (librarian) | Scan, Overdue, Books |
| My children (parent) | Overview, Fees, Class diary, Results, Attendance, Timetable, Library books, Programs, Parents and guardians, Discipline, Admissions |
| My school day (student) | Today, Class diary, Timetable, Results, Library books, Discipline |
| Me (staff) | Check in, Leave, Payslips, Appraisal, My library books |

Settings has the person's details, their children or classes, which notices they get (switches for show only), My library books for staff, the prototype controls and Sign out.

## Who you can be

On the sign-in screen, tap a person under "Prototype: sign in as". Any 6-digit code works (000000 shows the wrong-code message). The school sends no SMS: you can sign in with a phone number, but the code goes to the email the school has for that number (shown masked, for example p•••@gmail.com). Try 17 00 00 00 to see a number no school has linked, or 77 30 22 45 (Kinley Wangchuk, phone only) to see "Ask the school office to add your email."

| Person | What they show |
|---|---|
| Pema Choki | Parent of Tashi (ELC A) and Karma (III A) |
| Karma Tenzin | Facilitator, class facilitator of III A (roll call not taken yet today), and a parent |
| Tshewang Rinzin | Principal: who is in today (with the roll-call board), approvals, reports; and staff |
| Tandin Wangmo | Student in VII A with her own login |
| Ugyen Dorji | Facilitator, librarian and staff |
| Namgay Om | Accountant: in the app only as staff (attendance, leave, payslips, appraisal) |
| Dechen Wangmo | Facilitator, class facilitator of ELC A |
| Rinzin Dorji | Facilitator with no fixed classes, covering Kinley Wangchuk's 7 periods today and standing in for him as V A's class facilitator (roll call and leave asked by parents) |

A parent the office adds in the prototype controls (see below) joins this list as well, and can also sign in by typing their email.

## Prototype controls

On the sign-in screen (Controls) and at the bottom of Settings:
- **Afternoon (16:10):** the class diary reaches parents at 15:30, with all the day's homework, in one message per child. Homework set in the morning is not shown to families before that.
- **Phone is online:** turn off to take attendance offline, then on to send it.
- **Accounts office:** confirm or reject payment proof, as accounts would on the website.
- **Admissions office:** move an application on (ask for a document, offer a place, waiting list, not offered). The parent is told, and the notice opens the application.
- **Enrichment programs:** answer a request for a place (give a place, waiting list, decline). A place adds the monthly fee. The notice opens the child's programs.
- **Parents and guardians:** add or decline a parent a family asked for. Added, the person is linked to the child, can sign in with that email, and appears on the sign-in list. The asking parent is told either way. If the email or phone belongs to someone the school already has, the card says who ("This phone belongs to Kinley Wangchuk, staff, facilitator"). A full match is linked as they are. Add is off when the phone matches someone whose email on file is different or missing, when the email and phone belong to two people, or when either belongs to a student: a parent's request never changes anyone's email.
- **Reset sample data.**

## Things to try across people

1. Karma opens Attendance (under My classes), takes roll call for III A and marks someone absent. Their parent gets an absence alert that opens the child's Attendance.
2. Karma opens Class diary, taps a class under Today, writes the homework and picks how it is handed in. Pema opens Class diary and hands it in, and Karma marks it.
3. Pema signs Friday's diary with a reply (Class diary, then the day). Karma sees it in the sign-off list.
4. Pema sends payment proof from Fees. Accept it in Settings, Prototype controls (or Controls on the sign-in screen), and Pema gets the receipt.
5. Karma opens Leave (under Me) and asks for leave. Tshewang approves it in Approvals, and Karma's balance changes.
6. Tshewang approves VII A's Term 2 results in Approvals. Tandin's report card appears under Results.
7. Pema opens Class diary, then a day: every class in timetable order, who taught it, what was taught, the homework and notes. Today's classes show before 15:30; what was taught comes with the diary.
8. Karma opens a student (long press in roll call) and adds a discipline note. Pema opens Discipline, and marks it read with a reply. Serious notes also go to the principal (Reports, Discipline).
9. In the prototype controls, offer Pelden Tenzin a place (Karma's application) and give Sonam Tenzin a place in Art club. Karma opens each notice in Notifications and lands on the application and on Programs.
10. Rinzin opens "You are covering today" in Notifications: Today lists the 7 periods he covers for Kinley. He taps one and takes period attendance. His Class diary lists the classes he covers today, with the lines he wrote. He also stands in for Kinley as V A's class facilitator: V A's roll call (taken by him today) and leave V A's parents ask for are his. With nobody covering, the principal answers that leave on Today.
11. Ugyen marks Tandin absent in VII A's roll call. Tandin gets her own absence notice, as well as her parent. New work and marks for her open her own Class diary.
12. Karma opens My library books (under Me, or in Settings): one book is overdue. Ugyen sends overdue reminders from Overdue, and Karma's notice opens the same screen.
13. Tshewang opens Today: the roll-call board lists every class, who took roll call and when. III A has none yet. He taps "Remind 1 facilitator"; the card shows "Reminded at 08:20" and the button stays off until another class is missing. Karma's notice opens his roll call.
14. Pema opens Attendance for Karma Yeshi, "Ask for leave" (today, Sick). Karma gets a notice that opens his roll call, where "Leave asked by parents" lists it (Chimi's family asked too). He accepts: Karma Yeshi is pre-marked On leave, and saving sends no absence alert. Pema's notice opens Attendance with the chip Accepted. Tandin sees leave her parent asked for on her Today.
15. Pema opens Parents and guardians, picks Tashi with the pill, and taps "Ask the school to add a parent": only Father and Guardian are offered. She sends it and sees "Asked on Mon 8 Mar, waiting for the school". In the prototype controls, add him. Pema's notice opens the list with him on it, and he signs in with his email. Asked again with Kinley's phone (77 30 22 45) and her own email, the office card says the phone is Kinley's and Add is off, so nobody can take over his sign-in.
16. Pema opens Fees: a pill at the top shows Karma Yeshi. She taps it: the sheet lists both children with a count of what needs her (overdue fees, work due, diary days to sign, new report cards, unread notices). She picks Tashi, goes back, and Class diary, Results and the other child screens show Tashi too. The Home buttons count across both children (Fees 2, Work 6, Results 1).
17. Pema opens Notifications: notices about one child carry the child's name, and the chips at the top show only Karma's or only Tashi's. "March school fee due" opens Fees with Tashi picked.
18. Rinzin (prototype clock at 09:40, see Run it) opens Today: his periods run down a timeline, P2 is marked Now, P1 is muted. Each period says "Take attendance" (blue) until period attendance is saved, then "Attendance taken" (green). Tapping a period opens period attendance; the pencil opens the diary for that class and subject. Karma's timeline starts with "Morning roll call, III A", which opens his roll call.
19. Tandin opens Class diary: Upcoming, Overdue and Done. She hands in the Water cycle poster and gets a "Handed in" receipt with the time and what she attached.
20. Pema opens Results for Karma: the Annual report card 2026 says New until she opens it. Tshewang approves VII A Term 2, and Tandin sees New under Results (the button counts it).
21. Karma opens Marks, Learning skills, and taps a student: he picks a level for each criterion, adds a comment and taps "Save and next". The sheet moves to the next student not yet marked and shows "3 of 18 marked".
22. Dechen's Home has two Class diary buttons and two Attendance buttons, one under My classes and one under My child; each screen's title says which. Settings lists his child, his classes and My library books.

Each screen shows its roadmap stage (S2 to S5) in the top right corner.
23. Pema opens Fees: one amount to pay now, what is coming next, and Past payments and receipts. She taps "I have paid" and sends proof; Fees then says the school is checking it.
24. Karma opens Marks: each term has one unit test and one exam (mid-term, then annual; Class VI has a trial exam in place of the annual). "+ Class test" adds as many of his own tests as he likes. Families see unit and class tests as he saves them; class tests stay off the report card.
