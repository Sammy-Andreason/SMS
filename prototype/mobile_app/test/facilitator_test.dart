import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:nps_app_prototype/core/models.dart';
import 'package:nps_app_prototype/core/sample_data.dart';
import 'package:nps_app_prototype/core/store.dart';
import 'package:nps_app_prototype/core/theme.dart';
import 'package:nps_app_prototype/core/widgets.dart';
import 'package:nps_app_prototype/features/facilitator/attendance_tab.dart';
import 'package:nps_app_prototype/features/facilitator/facilitator_store.dart';
import 'package:nps_app_prototype/features/facilitator/marks_tab.dart';
import 'package:nps_app_prototype/features/facilitator/program_register.dart';
import 'package:nps_app_prototype/features/facilitator/student_sheet.dart';
import 'package:nps_app_prototype/features/facilitator/today_tab.dart';
import 'package:nps_app_prototype/features/facilitator/work_tab.dart';
import 'package:nps_app_prototype/main.dart';

import 'nav.dart';

/// Opens the app as [personId] on a facilitator section.
Future<ProtoStore> openAs(WidgetTester tester, String personId, HomeSection section) async {
  tester.view.physicalSize = const Size(390 * 3, 844 * 3);
  tester.view.devicePixelRatio = 3;
  addTearDown(tester.view.reset);
  final store = ProtoStore();
  await tester.pumpWidget(PrototypeApp(store: store));
  store.signIn(personId);
  store.goSection(section);
  await tester.pumpAndSettle();
  return store;
}

Future<void> pushPage(WidgetTester tester, Widget page) async {
  push(shellContext(tester), page);
  await tester.pumpAndSettle();
}

/// The vertical list of the current page (a tab body or a pushed page).
Finder mainList() => find.byWidgetPredicate((w) => w is Scrollable && w.axisDirection == AxisDirection.down).last;

/// Brings [f] on screen, whether it is above or below the current scroll.
Future<void> reveal(WidgetTester tester, Finder f) async {
  if (f.evaluate().isEmpty) {
    await tester.drag(mainList(), const Offset(0, 4000));
    await tester.pumpAndSettle();
    if (f.evaluate().isEmpty) await tester.scrollUntilVisible(f, 200, scrollable: mainList());
  }
  await tester.ensureVisible(f);
  await tester.pumpAndSettle();
}

Future<void> tapVisible(WidgetTester tester, Finder f) async {
  await reveal(tester, f);
  await tester.tap(f);
  await tester.pumpAndSettle();
}

Future<void> enterVisible(WidgetTester tester, Finder f, String text) async {
  await reveal(tester, f);
  await tester.enterText(f, text);
  await tester.pumpAndSettle();
}

Finder fieldIn(String key) => find.descendant(of: find.byKey(ValueKey(key)), matching: find.byType(TextField));

void main() {
  useGoogleFonts = false;

  testWidgets('roll call: marking one absent saves and tells the parents', (tester) async {
    final s = await openAs(tester, pKarma, HomeSection.facilitatorAttendance);
    final st = s.studentsIn('sec-III').firstWhere((x) => x.guardianIds.isNotEmpty);
    final before = s.notifications.length;
    expect(s.rollCall('sec-III', s.todayKey), isNull);

    await tapVisible(tester, find.byKey(ValueKey('roll-${st.id}')));
    expect(find.descendant(of: find.byKey(ValueKey('roll-${st.id}')), matching: find.text('Absent')), findsOneWidget);
    await tapVisible(tester, find.byKey(const ValueKey('save-roll-call')));

    final rc = s.rollCall('sec-III', s.todayKey)!;
    expect(rc.marks[st.id]!.mark, Mark.absent);
    expect(rc.byId, pKarma);
    final alerts = s.notifications.where((n) => n.kind == 'absence' && n.at == s.now && st.guardianIds.contains(n.personId));
    expect(alerts, isNotEmpty);
    expect(s.notifications.length, greaterThan(before));
    expect(tester.takeException(), isNull);
  });

  testWidgets('roll call offline goes to the queue and syncs when online', (tester) async {
    final s = await openAs(tester, pKarma, HomeSection.facilitatorAttendance);
    final st = s.studentsIn('sec-III').firstWhere((x) => x.guardianIds.isNotEmpty);
    s.setOnline(false);
    await tester.pumpAndSettle();

    await tapVisible(tester, find.byKey(ValueKey('roll-${st.id}')));
    await tapVisible(tester, find.byKey(const ValueKey('save-roll-call')));
    expect(s.pending, hasLength(1));
    expect(s.rollCall('sec-III', s.todayKey)!.synced, isFalse);
    expect(s.notifications.where((n) => n.kind == 'absence' && n.at == s.now), isEmpty);
    await reveal(tester, find.text('Waiting to send (1)'));
    expect(find.text('Waiting to send (1)'), findsOneWidget);

    s.setOnline(true);
    await tester.pumpAndSettle();
    expect(s.pending, isEmpty);
    expect(s.rollCall('sec-III', s.todayKey)!.synced, isTrue);
    expect(s.notifications.where((n) => n.kind == 'absence' && n.at == s.now && st.guardianIds.contains(n.personId)), isNotEmpty);
    expect(tester.takeException(), isNull);
  });

  testWidgets('period attendance records a student who left early', (tester) async {
    final s = await openAs(tester, pKarma, HomeSection.facilitatorToday);
    s.saveRollCall('sec-III', {});
    await pushPage(tester, const PeriodAttendanceScreen(sectionId: 'sec-III', period: 3));
    final st = s.studentsIn('sec-III')[1];
    final row = find.byKey(ValueKey('pa-${st.id}'));
    await tapVisible(tester, row); // absent
    await tapVisible(tester, row); // left early
    expect(find.descendant(of: row, matching: find.text('Left, period 3')), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('confirm-head-count')));
    await tester.pumpAndSettle();

    final rec = s.periodRecord('sec-III', 3)!;
    expect(rec.leftIds, {st.id});
    expect(rec.absentIds, isEmpty);
    expect(s.rollMark(st.id, s.todayKey)!.leftAtPeriod, 3);
    expect(s.dayMark(st.id, s.todayKey), Mark.present);
    expect(tester.takeException(), isNull);
  });

  testWidgets('create an assignment, with inline errors first', (tester) async {
    final s = await openAs(tester, pKarma, HomeSection.facilitatorWork);
    await tester.tap(find.byKey(const ValueKey('new-assignment')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('send-assignment')));
    await tester.pumpAndSettle();
    expect(find.text('Give the homework a title.'), findsOneWidget);

    await enterVisible(tester, fieldIn('na-title'), 'Fractions worksheet 2');
    await enterVisible(tester, fieldIn('na-text'), 'Questions 1 to 8 on page 40.');
    await tapVisible(tester, find.byKey(const ValueKey('na-handin-photo')));
    await enterVisible(tester, fieldIn('na-max'), '10');
    final before = s.notifications.length;
    await tester.tap(find.byKey(const ValueKey('send-assignment')));
    await tester.pumpAndSettle();

    final a = s.assignmentsFor('sec-III').where((x) => x.title == 'Fractions worksheet 2').single;
    expect(a.subject, 'Mathematics');
    expect(a.maxMark, 10);
    expect(a.facilitatorId, pKarma);
    expect(s.notifications.length, before, reason: 'families hear at 15:30');
    s.setAfternoon(true);
    await tester.pumpAndSettle();
    expect(s.notifications.where((n) => n.personId == pPema && n.body.contains('Fractions worksheet 2')), hasLength(1));
    expect(find.text('Fractions worksheet 2'), findsWidgets);
    expect(tester.takeException(), isNull);
  });

  testWidgets('mark a submission', (tester) async {
    final s = await openAs(tester, pKarma, HomeSection.facilitatorWork);
    final a = s.assignment('a-frac');
    final sub = s.submissionsFor(a).firstWhere(s.needsMarking);
    await pushPage(tester, SubmissionScreen(assignmentId: a.id, studentId: sub.studentId));

    await enterVisible(tester, fieldIn('submission-mark'), '12');
    await tester.tap(find.byKey(const ValueKey('save-submission-mark')));
    await tester.pumpAndSettle();
    expect(find.text('Between 0 and 10.'), findsOneWidget);
    expect(sub.mark, isNull);

    await enterVisible(tester, fieldIn('submission-mark'), '8');
    await enterVisible(tester, fieldIn('submission-comment'), 'Good work.');
    await tester.tap(find.byKey(const ValueKey('save-submission-mark')));
    await tester.pumpAndSettle();
    expect(sub.mark, 8);
    expect(sub.comment, 'Good work.');
    expect(sub.markedAt, s.now);
    expect(s.notifications.first.kind, 'mark');
    expect(tester.takeException(), isNull);
  });

  testWidgets('the diary lists my periods today; a period takes what was taught, homework and a note', (tester) async {
    final s = await openAs(tester, pKarma, HomeSection.facilitatorDiary);
    final slots = s.timetableForFacilitator(pKarma, s.today);
    final t = slots.first;
    expect(find.text('0 of ${slots.length} written'), findsOneWidget);
    await tapVisible(tester, find.byKey(ValueKey('diary-period-${t.sectionId}-${t.period}')));
    await tester.tap(find.byKey(const ValueKey('save-period-diary')));
    await tester.pumpAndSettle();
    expect(find.text('Write what you taught in this class.'), findsOneWidget);
    await enterVisible(tester, fieldIn('period-taught'), 'Adding fractions.');
    await tapVisible(tester, find.byKey(const ValueKey('period-homework')));
    await enterVisible(tester, fieldIn('na-title'), 'Exercise 3B.');
    await tester.tap(find.byKey(const ValueKey('send-assignment')));
    await tester.pumpAndSettle();
    expect(find.text('Adding fractions.'), findsOneWidget, reason: 'the rest of the diary is kept');
    await tester.tap(find.byKey(const ValueKey('save-period-diary')));
    await tester.pumpAndSettle();
    expect(find.text('1 of ${slots.length} written'), findsOneWidget);
    var d = s.periodDiary(t.sectionId, t.period);
    expect((d.taught, d.homework, d.note), ('Adding fractions.', 'Exercise 3B.', ''));

    // Saving again replaces the lines, also once the afternoon comes.
    await tapVisible(tester, find.byKey(ValueKey('diary-period-${t.sectionId}-${t.period}')));
    await enterVisible(tester, fieldIn('period-taught'), 'Adding and subtracting fractions.');
    await tapVisible(tester, find.byKey(const ValueKey('period-homework-remove')));
    await enterVisible(tester, fieldIn('period-note'), 'Please send a ruler.');
    // Let the first save's toast go; it sits over the button.
    await tester.pump(const Duration(seconds: 5));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('save-period-diary')));
    await tester.pumpAndSettle();
    s.setAfternoon(true);
    await tester.pumpAndSettle();
    d = s.periodDiary(t.sectionId, t.period);
    expect((d.taught, d.homework, d.note), ('Adding and subtracting fractions.', '', 'Please send a ruler.'));
    expect(tester.takeException(), isNull);
  });

  testWidgets('a facilitator adds a discipline note from the Discipline section, for a student of a class they teach', (tester) async {
    final s = await openAs(tester, pKarma, HomeSection.facilitatorDiscipline);
    final n0 = s.myDisciplineNotes.length;
    await tester.tap(find.byKey(const Key('fac-discipline-add')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('discipline-save')));
    await tester.pumpAndSettle();
    expect(find.text('Pick the student.'), findsOneWidget);
    final st = s.studentsIn('sec-III').first;
    await tester.tap(find.descendant(of: find.byKey(const ValueKey('discipline-student-sec-III')), matching: find.byType(DropdownButtonFormField<String>)));
    await tester.pumpAndSettle();
    await tester.tap(find.text(st.name).last);
    await tester.pumpAndSettle();
    await tester.tap(find.descendant(of: find.byKey(const Key('discipline-category')), matching: find.byType(DropdownButtonFormField<String>)));
    await tester.pumpAndSettle();
    await tester.tap(find.text(ProtoStore.disciplineCategories.first).last);
    await tester.pumpAndSettle();
    await enterVisible(tester, fieldIn('discipline-text'), 'Came late to class after the break.');
    await tester.tap(find.byKey(const Key('discipline-save')));
    await tester.pumpAndSettle();
    expect(s.myDisciplineNotes.length, n0 + 1);
    expect(s.discipline.last.studentId, st.id);
    expect(tester.takeException(), isNull);
  });

  testWidgets('add a private diary note for one family', (tester) async {
    final s = await openAs(tester, pKarma, HomeSection.facilitatorDiary);
    final st = s.studentsIn('sec-III').firstWhere((x) => x.guardianIds.isNotEmpty);
    await tester.tap(find.byKey(const ValueKey('diary-view-day')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('add-private-note')));
    await tester.pumpAndSettle();

    await tester.tap(find.byKey(const ValueKey('save-diary-line')));
    await tester.pumpAndSettle();
    expect(find.text('Pick the student whose family should see this.'), findsOneWidget);

    await tester.tap(find.descendant(of: find.byKey(const ValueKey('diary-student')), matching: find.byType(DropdownButtonFormField<String>)));
    await tester.pumpAndSettle();
    await tester.tap(find.text(st.name).last);
    await tester.pumpAndSettle();
    await enterVisible(tester, fieldIn('diary-text'), 'Left the maths book in class.');
    await tester.tap(find.byKey(const ValueKey('save-diary-line')));
    await tester.pumpAndSettle();

    final e = s.diaryForSection('sec-III', s.todayKey).where((x) => x.forStudentId != null).single;
    expect(e.forStudentId, st.id);
    expect(e.subject, 'Mathematics');
    expect(e.kind, DiaryKind.note);
    expect(s.diaryFor(st.id, s.todayKey).contains(e), isTrue);
    final other = s.studentsIn('sec-III').firstWhere((x) => x.id != st.id);
    expect(s.diaryFor(other.id, s.todayKey).contains(e), isFalse);
    expect(tester.takeException(), isNull);
  });

  testWidgets('marks entry shows an out-of-range error and saves valid marks', (tester) async {
    final s = await openAs(tester, pKarma, HomeSection.facilitatorMarks);
    final st = s.studentsIn('sec-III').first;
    final ca = s.assessmentsFor(s.currentTerm.id).firstWhere((a) => a.outOf == 25).id;
    final old = s.markBook.mark(st.id, 'Mathematics', ca);

    await enterVisible(tester, find.byKey(ValueKey('mark-${st.id}')), '45');
    await tapVisible(tester, find.byKey(const ValueKey('save-marks')));
    await reveal(tester, find.text('Between 0 and 25.'));
    expect(find.text('Between 0 and 25.'), findsOneWidget);
    expect(s.markBook.mark(st.id, 'Mathematics', ca), old);

    await enterVisible(tester, find.byKey(ValueKey('mark-${st.id}')), '21');
    await tapVisible(tester, find.byKey(const ValueKey('save-marks')));
    expect(s.markBook.mark(st.id, 'Mathematics', ca), 21);
    expect(find.text('Between 0 and 25.'), findsNothing);
    expect(tester.takeException(), isNull);
  });

  testWidgets('results go to the principal once my marks are complete', (tester) async {
    final s = await openAs(tester, pKarma, HomeSection.facilitatorMarks);
    final t = s.currentTerm;
    for (final st in s.studentsIn('sec-III')) {
      for (final a in s.assessmentsFor(t.id)) {
        s.markBook.setMark(st.id, 'Mathematics', a.id, a.outOf ~/ 2);
      }
    }
    s.commit();
    await tester.pumpAndSettle();
    await tapVisible(tester, find.byKey(const ValueKey('submit-results')));
    await tester.tap(find.text('Send for approval').last);
    await tester.pumpAndSettle();
    final ra = s.resultsApprovalFor('sec-III', t.id)!;
    expect(ra.submittedById, pKarma);
    expect(ra.approved, isFalse);
    expect(s.notifications.first.personId, pTshewang);
    expect(find.textContaining('Waiting for the principal'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('pushed screens render for Karma', (tester) async {
    final s = await openAs(tester, pKarma, HomeSection.facilitatorToday);
    for (final page in <Widget>[
      const AttendanceReportScreen(),
      const PeriodAttendanceScreen(),
      const TimetableScreen(),
      const PerformanceScreen(),
      const HomeworkFormScreen(),
      AssignmentScreen('a-frac'),
      AssignmentScreen('a-tables'),
      SubmissionScreen(assignmentId: 'a-alg', studentId: 'st-tandin'),
    ]) {
      await pushPage(tester, page);
      expect(tester.takeException(), isNull, reason: '$page');
      Navigator.of(tester.element(find.byWidget(page))).pop();
      await tester.pumpAndSettle();
    }
    expect(s.myClassSections.single.id, 'sec-III');
  });

  testWidgets('the cover facilitator sees Kinley\'s periods today', (tester) async {
    await openAs(tester, 'p-rinzin', HomeSection.facilitatorToday);
    expect(find.textContaining('Cover for Kinley Wangchuk'), findsWidgets);
    expect(tester.takeException(), isNull);
  });

  testWidgets('an instructor takes a program register', (tester) async {
    final s = await openAs(tester, 'p-sonamc', HomeSection.facilitatorToday);
    final p = s.myPrograms.single;
    await tapVisible(tester, find.byKey(ValueKey('program-${p.id}')));
    final first = p.enrolledIds.first;
    await tapVisible(tester, find.byKey(ValueKey('reg-$first')));
    await tester.tap(find.byKey(const ValueKey('save-register')));
    await tester.pumpAndSettle();
    expect(p.sessions[s.todayKey]![first], isFalse);
    expect(p.sessions[s.todayKey]!.values.where((v) => v).length, p.enrolledIds.length - 1);
    expect(tester.takeException(), isNull);
  });

  testWidgets('afternoon: diary remind the rest once per day', (tester) async {
    final s = await openAs(tester, pKarma, HomeSection.facilitatorDiary);
    s.setAfternoon(true);
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('diary-view-day')));
    await tester.pumpAndSettle();
    // Friday's diary has unsigned families.
    await tester.tap(find.text('Fri 5 Mar'));
    await tester.pumpAndSettle();
    await tapVisible(tester, find.byKey(const ValueKey('remind-unsigned')));
    expect(s.remindedToday('sec-III', '2027-03-05'), isTrue);
    expect(find.text('Reminded today'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  for (final width in [360.0, 420.0]) {
    for (final id in [pKarma, pDechen, pUgyen, 'p-sonamc']) {
      testWidgets('facilitator tabs and screens fit at $width px for $id', (tester) async {
        final s = await openAs(tester, id, HomeSection.facilitatorToday);
        tester.view.physicalSize = Size(width * 3, 780 * 3);
        await tester.pumpAndSettle();
        for (final afternoon in [false, true]) {
          s.setAfternoon(afternoon);
          for (final x in HomeSection.values.where((x) => x.role == Role.facilitator)) {
            s.goSection(x);
            await tester.pumpAndSettle();
            expect(tester.takeException(), isNull, reason: x.name);
          }
          popToShell(tester);
          await tester.pumpAndSettle();
          expect(tester.takeException(), isNull, reason: 'Home at $width');
        }
        final a = s.myAssignments.firstOrNull;
        for (final page in <Widget>[
          const AttendanceReportScreen(),
          const PeriodAttendanceScreen(),
          const TimetableScreen(),
          const PerformanceScreen(),
          const HomeworkFormScreen(),
          if (a != null) AssignmentScreen(a.id),
          for (final p in s.myPrograms) ProgramRegisterScreen(p.id),
        ]) {
          await pushPage(tester, page);
          expect(tester.takeException(), isNull, reason: '$page');
          Navigator.of(tester.element(find.byWidget(page))).pop();
          await tester.pumpAndSettle();
        }
      });
    }
  }

  testWidgets('a roll call edit keeps a departure saved from period attendance', (tester) async {
    final s = await openAs(tester, pKarma, HomeSection.facilitatorAttendance);
    final students = s.studentsIn('sec-III');
    final leaver = students[2];
    final other = students.firstWhere((x) => x.guardianIds.isNotEmpty && x.id != leaver.id);
    await tapVisible(tester, find.byKey(const ValueKey('save-roll-call')));
    await tapVisible(tester, find.text('Period attendance'));
    // The screen preselects my current period from the timetable; pick III A by hand.
    await tester.tap(find.byWidgetPredicate((w) => w is DropdownButtonFormField<String>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('III A').last);
    await tester.pumpAndSettle();
    final row = find.byKey(ValueKey('pa-${leaver.id}'));
    await tapVisible(tester, row);
    await tapVisible(tester, row);
    await tester.tap(find.byKey(const ValueKey('confirm-head-count')));
    await tester.pumpAndSettle();
    final period = s.periodRecords.last.period;
    expect(s.rollMark(leaver.id, s.todayKey)!.leftAtPeriod, period);

    await tapVisible(tester, find.byKey(ValueKey('roll-${other.id}')));
    await tapVisible(tester, find.byKey(const ValueKey('save-roll-call')));
    expect(s.dayMark(other.id, s.todayKey), Mark.absent);
    expect(s.rollMark(leaver.id, s.todayKey)!.leftAtPeriod, period);
    expect(tester.takeException(), isNull);
  });

  testWidgets('health details only for the class facilitator', (tester) async {
    final s = await openAs(tester, pKarma, HomeSection.facilitatorAttendance);
    final chimi = s.student('st-chimi');
    showStudentSheet(shellContext(tester), chimi);
    await tester.pumpAndSettle();
    expect(find.textContaining('Peanuts'), findsWidgets);
    expect(find.textContaining('Mild asthma'), findsOneWidget);
    await tester.tap(find.byIcon(Icons.call_outlined).first);
    await tester.pumpAndSettle();
    expect(find.textContaining('Calling'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('another facilitator sees the allergy flag but not the details', (tester) async {
    final s = await openAs(tester, pDechen, HomeSection.facilitatorToday);
    final chimi = s.student('st-chimi');
    expect(s.canSeeHealth(pDechen, chimi), isFalse);
    showStudentSheet(shellContext(tester), chimi);
    await tester.pumpAndSettle();
    expect(find.text('Allergy'), findsWidgets);
    expect(find.textContaining('Peanuts'), findsNothing);
    expect(find.textContaining('Mild asthma'), findsNothing);
    expect(tester.takeException(), isNull);
  });

  testWidgets('rubric levels are saved per criterion', (tester) async {
    final s = await openAs(tester, pKarma, HomeSection.facilitatorMarks);
    await tester.tap(find.text(s.rubric.name));
    await tester.pumpAndSettle();
    final st = s.studentsIn('sec-III').first;
    await tapVisible(tester, find.byKey(ValueKey('rb-${st.id}')));
    final crit = s.rubric.criteria.first;
    await tester.tap(find.text(s.rubric.levels[2]).first);
    await tester.pumpAndSettle();
    expect(s.markBook.level(st.id, 'Mathematics', s.currentTerm.id, crit), 2);
    expect(tester.takeException(), isNull);
  });
}
