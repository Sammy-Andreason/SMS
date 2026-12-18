# Staff working calendar: design

Date: 2026-12-18. Owner approved the proposal on 2026-12-18 ("proposal looks good").

## Why

Staff days follow the student calendar. After the last day of the academic year, and inside any closure, the office cannot be marked present, staff cannot check in, and nobody can ask for leave for those days. The browser test of Stage 2 found this (finding I3). The office works through the winter break, so staff need their own working days.

## Goals

- The office can be marked, can check in, and can ask for leave on days when students are away but staff work.
- Leave is counted over the person's own working days.
- A school that changes nothing sees no change.

## Not in scope

- Different weekdays per person (Saturday half days and the like). Everyone still uses the school's weekdays.
- Shifts, hours, or part-time patterns.
- Student attendance, roll call, the timetable, and fees. They keep using the student calendar.
- Payroll.

## Approaches considered

1. **Closures say who they are for, plus a switch per staff member (chosen).** Small, matches how a school thinks ("holiday" against "break"), and leaves the student calendar alone.
2. **A second, separate calendar of staff closures.** More flexible, but the office would enter every public holiday twice.
3. **A working pattern per position or employment type.** Closer to an HR system, and far more than the pilot needs.

## The design

### Closures

- A closure gains a kind: **Everyone is off** (a public holiday) or **Students only** (a break, exam marking days).
- Existing closures become "Everyone is off".
- The closure form shows the choice with a one-line hint for each. The calendar screen and the app's calendar feed show the kind.

### Staff working days

A day is a **staff working day** when it is one of the school's weekdays and it is not inside an "Everyone is off" closure. The academic year does not limit it: the gap between two academic years is working time for staff.

A day is a **working day for one staff member** when:

- the person works during student breaks, and it is a staff working day; or
- the person does not, and it is a school day (today's rule, unchanged).

### The switch per staff member

- The staff record gains **Works during student breaks** (yes or no), on the add and edit forms and shown on the record.
- Default for existing and new staff: **yes** for staff who hold no facilitator role, **no** for staff who do. (Ruling: the owner did not pick between the three defaults offered; this was the recommended one. Cost if wrong: the office flips the switch per person.)
- Changing it is audited like other staff record changes. It applies from the day it is changed for marking and check-in; days already recorded stay as they are.

### What uses the person's working days

- Staff attendance board and marking (`MarkStaffDay`, `StaffDayStatuses`).
- Check-in (`CheckIn`).
- Asking for leave, the half-day rule, and counting a "school days" leave type (`AskLeave`, `LeaveDays::count`). The type's wording becomes "working days" on screens.
- Approval effects for today (`ApproveLeave`).
- The "Staff today" home card and the principal's app feed (`StaffToday`).

### The board on a students-away day

- The board lists only the staff for whom the day is a working day. A line says, for example, "Students are away. 6 staff work today."
- On a day nobody works, the present message stays ("18 Dec is not a school day, so there is nothing to mark").

### Where it lives

- The School module owns closures and the rule for a staff working day, and offers it through a contract (`StaffCalendar`: is it a staff working day, the staff working days between two dates). Leave combines that with the person's switch.
- The switch is a column on the staff record (People).
- Leave reaches both through contracts, as it does today.

## Left to the builder

- Names of columns, enum cases and lang keys.
- How `StaffDayStatuses` batches the two calendars.
- Whether leave already approved over a break is recounted. Default: no recount; days already granted stay as counted (record a ruling if a case forces otherwise).

## Tests that must exist

- A students-only closure: an office member can be marked, can check in, and can ask for leave; a facilitator with the switch off cannot.
- An "Everyone is off" closure: nobody can.
- A day after the academic year's last day: same as a students-only closure.
- A leave request across a break counts the break's weekdays for a break worker and none for others.
- A school with untouched closures behaves exactly as before, inside the academic year.
- Another school's closures and switches are never read.
