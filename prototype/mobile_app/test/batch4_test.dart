import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:nps_app_prototype/core/models.dart';
import 'package:nps_app_prototype/core/sample_data.dart';
import 'package:nps_app_prototype/core/store.dart';
import 'package:nps_app_prototype/core/theme.dart';
import 'package:nps_app_prototype/core/widgets.dart';
import 'package:nps_app_prototype/features/facilitator/attendance_tab.dart';
import 'package:nps_app_prototype/features/facilitator/diary_tab.dart';
import 'package:nps_app_prototype/features/facilitator/facilitator_store.dart';
import 'package:nps_app_prototype/features/parent/family_store.dart';
import 'package:nps_app_prototype/features/parent/results_screens.dart';
import 'package:nps_app_prototype/features/parent/work_screens.dart';
import 'package:nps_app_prototype/features/principal/principal_data.dart';
import 'package:nps_app_prototype/features/shell/inbox_screen.dart';
import 'package:nps_app_prototype/main.dart';

import 'nav.dart';

/// Batch 4 (A1 to A6): child switcher, child tags in the inbox, the
/// facilitator's Today timeline, student work in three views with a hand-in
/// receipt, New on report cards, and rubric marking with "Next student".
Future<ProtoStore> start(WidgetTester tester, [String? personId]) async {
  tester.view.physicalSize = const Size(390 * 3, 844 * 3);
  tester.view.devicePixelRatio = 3;
  addTearDown(tester.view.reset);
  final store = ProtoStore();
  await tester.pumpWidget(PrototypeApp(store: store));
  if (personId != null) store.signIn(personId);
  await tester.pumpAndSettle();
  return store;
}

Future<void> switchTo(WidgetTester tester, ProtoStore s, String personId) async {
  tester.state<NavigatorState>(find.byType(Navigator).first).popUntil((r) => r.isFirst);
  s.signIn(personId);
  await tester.pumpAndSettle();
}

Finder get pageList => find.byWidgetPredicate((w) => w is Scrollable && w.axisDirection == AxisDirection.down).last;

Future<void> reveal(WidgetTester tester, Finder f) async {
  if (f.evaluate().isEmpty) {
    try {
      await tester.scrollUntilVisible(f, 200, scrollable: pageList);
    } on StateError {
      await tester.scrollUntilVisible(f, -200, scrollable: pageList);
    }
  }
  await tester.ensureVisible(f);
  await tester.pumpAndSettle();
}

Future<void> tapShown(WidgetTester tester, Finder f) async {
  await reveal(tester, f);
  await tester.tap(f);
  await tester.pumpAndSettle();
}

Future<void> openInbox(WidgetTester tester) async {
  await tapShellTab(tester, 'Notifications');
  expect(find.byType(InboxTab), findsOneWidget);
}

Future<void> openPage(WidgetTester tester, Widget page) async {
  push(shellContext(tester), page);
  await tester.pumpAndSettle();
  expect(tester.takeException(), isNull);
}

Finder inKey(String key, Finder f) => find.descendant(of: find.byKey(ValueKey(key)), matching: f);

void main() {
  useGoogleFonts = false;

  group('A1. child switcher', () {
    testWidgets('a parent of two sees a pill on Fees, Work, Results and the child pages; the sheet counts what needs attention', (tester) async {
      final s = await start(tester, pPema);
      for (final x in HomeSection.values.where((x) => x.role == Role.parent && x != HomeSection.parentOverview && x != HomeSection.parentAdmissions)) {
        s.goSection(x);
        await tester.pumpAndSettle();
        expect(find.byKey(const ValueKey('child-switcher')), findsOneWidget, reason: x.name);
        expect(find.widgetWithText(ChoiceChip, 'Tashi Dema · ELC A'), findsNothing, reason: 'the old chips are gone on ${x.name}');
      }
      s.goSection(HomeSection.parentFees);
      await tester.pumpAndSettle();
      expect(inKey('child-switcher', find.text('Karma Yeshi')), findsOneWidget);

      // Karma: overdue fee, late work, two unsigned diary days, and unread notices about him.
      final k = s.attentionFor('st-karmay');
      expect(k.fees, greaterThan(0));
      expect(k.diary, s.unsignedDiaryDays('st-karmay').length);
      expect(k.diary, greaterThan(1));
      expect(k.unread, greaterThan(0));
      expect(k.reports, s.newReportCards('st-karmay'));
      expect(s.attentionCount('st-karmay'), k.fees + k.work + k.diary + k.reports + k.unread);
      // Tashi: March school fee is overdue.
      expect(s.attentionFor('st-tashi').fees, 1);

      await tester.tap(find.byKey(const ValueKey('child-switcher')));
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('child-sheet')), findsOneWidget);
      for (final id in ['st-karmay', 'st-tashi']) {
        expect(inKey('pick-$id', find.text('${s.attentionCount(id)}')), findsOneWidget, reason: id);
      }
      await tester.tap(find.byKey(const ValueKey('pick-st-tashi')));
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('child-sheet')), findsNothing);
      expect(pickedChild(s)!.id, 'st-tashi');
      expect(inKey('child-switcher', find.text('Tashi Dema')), findsOneWidget);

      // The pick is shared across tabs.
      s.goSection(HomeSection.parentResults);
      await tester.pumpAndSettle();
      expect(inKey('child-switcher', find.text('Tashi Dema')), findsOneWidget);
      expect(find.textContaining('ELC has no marks'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });

    testWidgets('a parent of one child sees the name and no pill', (tester) async {
      final s = await start(tester, pDechen);
      s.goSection(HomeSection.parentFees);
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('child-switcher')), findsNothing);
      final only = s.myChildren.single;
      expect(inKey('child-name', find.text(only.name)), findsOneWidget);
    });

    testWidgets('signing a diary day and reading a notice lower the count', (tester) async {
      final s = await start(tester, pPema);
      final before = s.attentionCount('st-karmay');
      s.signDiary('st-karmay', '2027-03-05');
      expect(s.attentionCount('st-karmay'), before - 1);
      final n = s.myNotifications().firstWhere((n) => n.studentId == 'st-karmay' && !n.read);
      s.markRead(n.id);
      expect(s.attentionCount('st-karmay'), before - 2);
    });
  });

  group('A2. one notification list with a child tag', () {
    testWidgets('notices about one child carry a chip with the first name; filter chips per child', (tester) async {
      final s = await start(tester, pPema);
      await openInbox(tester);
      final karma = s.myNotifications().where((n) => n.studentId == 'st-karmay').toList();
      final tashi = s.myNotifications().where((n) => n.studentId == 'st-tashi').toList();
      expect(karma, isNotEmpty);
      expect(tashi, isNotEmpty);
      // Notices naming both children carry no tag.
      expect(s.myNotifications().firstWhere((n) => n.title == 'Fees overdue').studentId, isNull);
      await reveal(tester, find.byKey(ValueKey('notif-child-${karma.first.id}')));
      expect(inKey('notif-child-${karma.first.id}', find.text('Karma')), findsOneWidget);

      await tapShown(tester, find.byKey(const ValueKey('inbox-filter-st-tashi')));
      expect(find.byKey(ValueKey('notif-${tashi.first.id}')), findsOneWidget);
      expect(find.byKey(ValueKey('notif-${karma.first.id}')), findsNothing);
      await tapShown(tester, find.byKey(const ValueKey('inbox-filter-all')));
      await reveal(tester, find.byKey(ValueKey('notif-${karma.first.id}')));
      expect(find.byKey(ValueKey('notif-${karma.first.id}')), findsOneWidget);
    });

    testWidgets('Karma Tenzin (one child) sees no filter, and no chip on notices about other children', (tester) async {
      final s = await start(tester, pKarma);
      await openInbox(tester);
      expect(find.byKey(const ValueKey('inbox-filter-all')), findsNothing);
      final chimi = s.myNotifications().firstWhere((n) => n.title.startsWith('Leave asked for Chimi'));
      expect(chimi.studentId, 'st-chimi');
      expect(find.byKey(ValueKey('notif-child-${chimi.id}')), findsNothing);
    });

    testWidgets('the seeded Tashi notice opens Fees with Tashi picked', (tester) async {
      final s = await start(tester, pPema);
      expect(pickedChild(s)!.id, 'st-karmay');
      await openInbox(tester);
      final n = s.myNotifications().firstWhere((n) => n.title == 'March school fee due');
      expect((n.studentId, n.target!.section), ('st-tashi', HomeSection.parentFees));
      await tapShown(tester, find.byKey(ValueKey('notif-${n.id}')));
      expect(find.byType(InboxTab), findsNothing);
      expect(sectionShown(HomeSection.parentFees), findsOneWidget);
      expect(pickedChild(s)!.id, 'st-tashi');
      expect(inKey('child-switcher', find.text('Tashi Dema')), findsOneWidget);
    });

    testWidgets('a mark notice about Karma opens Work with Karma picked, even when Tashi was showing', (tester) async {
      final s = await start(tester, pPema);
      pickChild(s, 'st-tashi');
      await openInbox(tester);
      final n = s.myNotifications().firstWhere((n) => n.title == 'Marked: Fractions worksheet');
      expect(n.studentId, 'st-karmay');
      await tapShown(tester, find.byKey(ValueKey('notif-${n.id}')));
      expect(sectionShown(HomeSection.parentWork), findsOneWidget);
      expect(pickedChild(s)!.id, 'st-karmay');
      expect(inKey('child-switcher', find.text('Karma Yeshi')), findsOneWidget);
    });

    testWidgets('senders that know the child tag every notice they send', (tester) async {
      final s = await start(tester, pKarma);
      List<AppNotification> since(int n) => s.notifications.take(s.notifications.length - n).toList();

      var n0 = s.notifications.length;
      s.saveRollCall('sec-III', {'st-karmay': RollMark(Mark.absent)});
      expect(since(n0).where((n) => n.kind == 'absence').map((n) => n.studentId).toSet(), {'st-karmay'});

      n0 = s.notifications.length;
      s.createAssignment(
        Assignment(
          id: 'a-b4',
          sectionId: 'sec-III',
          subject: 'Mathematics',
          facilitatorId: pKarma,
          title: 'Tag test',
          instructions: 'x',
          due: DateTime(2027, 3, 10, 9),
          handIn: HandIn.tick,
          setAt: s.now,
        ),
      );
      expect(since(n0), isEmpty, reason: 'homework waits for the diary');
      s.setAfternoon(true);
      final work = since(n0).where((n) => n.body.contains('Tag test')).toList();
      expect(work.where((n) => n.personId == pPema).single.studentId, 'st-karmay');
      expect(work.every((n) => n.studentId != null && s.familyOf(n.studentId!).contains(n.personId)), isTrue);

      n0 = s.notifications.length;
      s.markWork('a-b4', 'st-karmay', comment: 'Good');
      expect(since(n0).map((n) => n.studentId).toSet(), {'st-karmay'});

      n0 = s.notifications.length;
      s.setAfternoon(true);
      s.addDiaryEntry(sectionId: 'sec-III', subject: 'Mathematics', kind: DiaryKind.homework, text: 'Late line');
      final diary = since(n0);
      expect(diary.where((n) => n.personId == pPema).single.studentId, 'st-karmay');
      expect(diary.every((n) => n.studentId != null), isTrue);

      n0 = s.notifications.length;
      s.remindUnsigned('sec-III', '2027-03-05');
      expect(since(n0).where((n) => n.personId == pPema).single.studentId, 'st-karmay');

      n0 = s.notifications.length;
      s.recordDiscipline(studentId: 'st-karmay', date: s.today, category: 'Uniform', description: 'x', action: 'Spoken to', severity: Severity.minor);
      expect(since(n0).where((n) => n.personId == pPema).single.studentId, 'st-karmay');

      expect(s.sendPaymentProof(studentId: 'st-karmay', amount: 800, journalNo: '55501234', paidOn: s.today), isNull);
      n0 = s.notifications.length;
      s.officeConfirmClaim(s.claims.last.id);
      expect(since(n0).map((n) => n.studentId).toSet(), {'st-karmay'});

      n0 = s.notifications.length;
      s.answerChildLeave('cl-1', accept: true);
      expect(since(n0).every((n) => n.studentId == 'st-chimi'), isTrue);

      s.signIn(pTshewang);
      final ra = s.resultsApprovals.firstWhere((r) => !r.approved);
      n0 = s.notifications.length;
      s.approveResults(ra.id);
      expect(since(n0).where((n) => n.title == 'Report card ready').every((n) => n.studentId != null), isTrue);
    });
  });

  group('A3. Today timeline', () {
    testWidgets('periods in time order, the current one highlighted and past ones muted', (tester) async {
      final s = await start(tester, pRinzin);
      await goSection(tester, s, HomeSection.facilitatorToday);
      s.now = DateTime(2027, 3, 8, 9, 40); // P2 runs 09:30 to 10:15
      s.commit();
      await tester.pumpAndSettle();
      final slots = s.timetableForFacilitator(pRinzin, s.today);
      expect(find.byKey(const ValueKey('today-timeline')), findsOneWidget);
      // Time order on screen.
      final ys = [for (final t in slots) tester.getTopLeft(find.byKey(ValueKey('period-${t.sectionId}-${t.period}'), skipOffstage: false)).dy];
      expect(ys, orderedEquals([...ys]..sort()));
      final now = slots.firstWhere((t) => t.period == 2);
      expect(s.periodState(now.period), PeriodState.now);
      expect(inKey('period-${now.sectionId}-2', find.text('Now')), findsOneWidget);
      final past = slots.where((t) => t.period < 2);
      for (final t in past) {
        expect(s.periodState(t.period), PeriodState.past);
      }
      expect(s.periodState(5), PeriodState.later);
      // Covers are marked, and the covering summary stays.
      expect(inKey('period-${now.sectionId}-2', find.text('Cover')), findsOneWidget);
      expect(find.byKey(const ValueKey('covering-today')), findsOneWidget);
    });

    testWidgets('before the first period the next one is marked Next', (tester) async {
      final s = await start(tester, pRinzin);
      await goSection(tester, s, HomeSection.facilitatorToday);
      final first = s.timetableForFacilitator(pRinzin, s.today).first;
      expect(inKey('period-${first.sectionId}-${first.period}', find.text('Next')), findsOneWidget);
    });

    testWidgets('a period opens its period attendance; the diary button opens the diary for that class and subject', (tester) async {
      final s = await start(tester, pRinzin);
      await goSection(tester, s, HomeSection.facilitatorToday);
      final first = s.timetableForFacilitator(pRinzin, s.today).first;
      await tapShown(tester, find.byKey(ValueKey('period-diary-${first.sectionId}-${first.period}')));
      expect(find.byType(PeriodDiaryScreen), findsOneWidget);
      expect(find.textContaining(FacilitatorStore.plainSubject(first.subject)), findsWidgets);
      await tester.enterText(find.descendant(of: find.byKey(const ValueKey('period-taught')), matching: find.byType(TextField)), 'Read page 12 aloud.');
      await tester.tap(find.byKey(const ValueKey('save-period-diary')));
      await tester.pumpAndSettle();
      final e = s.diary.last;
      expect((e.sectionId, e.subject, e.facilitatorId, e.period), (first.sectionId, 'Dzongkha', pRinzin, first.period));
      await tapShown(tester, find.byKey(ValueKey('period-${first.sectionId}-${first.period}')));
      expect(find.byType(PeriodAttendanceScreen), findsOneWidget);
    });

    testWidgets('a class facilitator\'s day starts with the morning roll call, until it is taken', (tester) async {
      final s = await start(tester, pKarma);
      s.goSection(HomeSection.facilitatorToday);
      await tester.pumpAndSettle();
      final row = find.byKey(const ValueKey('rollcall-sec-III'));
      expect(row, findsOneWidget);
      expect(inKey('rollcall-sec-III', find.text('Not taken yet')), findsOneWidget);
      // It comes before the first period.
      final first = s.timetableForFacilitator(pKarma, s.today).first;
      expect(tester.getTopLeft(row).dy, lessThan(tester.getTopLeft(find.byKey(ValueKey('period-${first.sectionId}-${first.period}'))).dy));
      await tapShown(tester, row);
      expect(sectionShown(HomeSection.facilitatorAttendance), findsOneWidget);
      expect(find.byType(AttendanceTab), findsOneWidget);
      s.saveRollCall('sec-III', {});
      s.goSection(HomeSection.facilitatorToday);
      await tester.pumpAndSettle();
      expect(inKey('rollcall-sec-III', find.textContaining('Taken at')), findsOneWidget);
      // Rinzin has no class of his own: no roll call row.
      await switchTo(tester, s, pRinzin);
      expect(find.byKey(const ValueKey('rollcall-sec-III')), findsNothing);
    });
  });

  group('A4. student work in three views, and a hand-in receipt', () {
    testWidgets('every piece of work sits in exactly one of Upcoming, Overdue and Done', (tester) async {
      final s = await start(tester, pTandin);
      s.goSection(HomeSection.studentWork);
      await tester.pumpAndSettle();
      final st = s.meAsStudent!;
      // Checked again after each change below.
      void oneView(String when) {
        final v = s.workViews(st.id);
        final all = s.assignmentsFor(st.sectionId);
        expect(v.upcoming.length + v.overdue.length + v.done.length, all.length, reason: when);
        expect({...v.upcoming, ...v.overdue, ...v.done}, all.toSet(), reason: when);
      }

      oneView('seeded');
      s.handIn('a-water', st.id, status: SubStatus.submitted, photos: 1);
      oneView('after a hand-in');
      expect(s.workViews(st.id).done.map((a) => a.id), contains('a-water'));
      s.undoHandIn('a-water', st.id);
      oneView('after an undo');
      expect(s.workViews(st.id).upcoming.map((a) => a.id), contains('a-water'));
      final late = s.workViews(st.id).overdue.firstOrNull ?? s.workViews(st.id).upcoming.first;
      s.markWork(late.id, st.id, mark: 5);
      oneView('after a mark');
      expect(s.workViews(st.id).done, contains(late));
      s.setAfternoon(true);
      oneView('in the afternoon');
      s.setAfternoon(false);
      s.reset();
      s.signIn(pTandin);
      s.goSection(HomeSection.studentWork);
      await tester.pumpAndSettle();
      final v = s.workViews(st.id);
      expect(v.upcoming.map((a) => a.id), contains('a-water'));
      for (final k in ['upcoming', 'overdue', 'done']) {
        expect(find.byKey(ValueKey('work-view-$k')), findsOneWidget);
      }
      expect(find.text('Water cycle poster'), findsWidgets);
      await tester.tap(find.byKey(const ValueKey('work-view-done')));
      await tester.pumpAndSettle();
      expect(find.text('Water cycle poster'), findsNothing);
      for (final a in v.done) {
        await reveal(tester, find.text(a.title).first);
      }
      // The view is kept when the tab is rebuilt.
      s.goSection(HomeSection.studentToday);
      await tester.pumpAndSettle();
      s.goSection(HomeSection.studentWork);
      await tester.pumpAndSettle();
      expect(find.text('Water cycle poster'), findsNothing);
      expect(tester.takeException(), isNull);
    });

    testWidgets('late work shows under Overdue for the parent too', (tester) async {
      final s = await start(tester, pPema);
      pickChild(s, 'st-karmay');
      s.goSection(HomeSection.parentWork);
      await tester.pumpAndSettle();
      final v = s.workViews('st-karmay');
      expect(v.overdue.map((a) => a.id), contains('a-hand'));
      await tapShown(tester, find.byKey(const ValueKey('work-view-overdue')));
      await reveal(tester, find.text('Handwriting practice'));
      expect(find.text('Handwriting practice'), findsOneWidget);
    });

    testWidgets('handing in shows a receipt with the time and what was attached', (tester) async {
      final s = await start(tester, pTandin);
      await openPage(tester, const AssignmentScreen(assignmentId: 'a-water', studentId: 'st-tandin'));
      await tester.tap(find.text('Take photo'));
      await tester.tap(find.text('Choose file'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Hand in 2 items'));
      await tester.pumpAndSettle();
      final sheet = find.byKey(const ValueKey('handed-in-receipt'));
      expect(sheet, findsOneWidget);
      expect(find.descendant(of: sheet, matching: find.text('Handed in')), findsOneWidget);
      expect(find.descendant(of: sheet, matching: find.textContaining('Mon 8 Mar, 08:20')), findsOneWidget);
      expect(find.descendant(of: sheet, matching: find.textContaining('1 photo')), findsOneWidget);
      expect(find.descendant(of: sheet, matching: find.textContaining('scan_1.pdf')), findsOneWidget);
      expect(find.descendant(of: sheet, matching: find.text('On time')), findsOneWidget);
      await tester.tap(find.byKey(const ValueKey('receipt-done')));
      await tester.pumpAndSettle();
      expect(sheet, findsNothing);
      expect(s.submission('a-water', 'st-tandin').status, SubStatus.submitted);
    });

    testWidgets('ticking done and bringing it on paper get their own receipt', (tester) async {
      final s = await start(tester, pPema);
      await openPage(tester, const AssignmentScreen(assignmentId: 'a-read', studentId: 'st-karmay'));
      await tester.tap(find.byKey(const Key('tick-done')));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Mark as done'));
      await tester.pumpAndSettle();
      expect(find.descendant(of: find.byKey(const ValueKey('handed-in-receipt')), matching: find.text('Marked as done')), findsOneWidget);
      expect(find.descendant(of: find.byKey(const ValueKey('handed-in-receipt')), matching: find.textContaining('Pema Choki')), findsOneWidget);
      await tester.tap(find.byKey(const ValueKey('receipt-done')));
      await tester.pumpAndSettle();
      expect(s.submission('a-read', 'st-karmay').status, SubStatus.ticked);
    });
  });

  group('A5. New on report cards', () {
    testWidgets('a report card not opened shows New; opening it clears New for that person only', (tester) async {
      final s = await start(tester, pPema);
      pickChild(s, 'st-karmay');
      s.goSection(HomeSection.parentResults);
      await tester.pumpAndSettle();
      expect(s.reportCardIsNew('st-karmay', 't-2026-2'), isTrue);
      expect(s.reportCardIsNew('st-karmay', 't-2026-1'), isFalse);
      await reveal(tester, find.byKey(const ValueKey('report-card-t-2026-2')));
      expect(inKey('report-card-t-2026-2', find.text('New')), findsOneWidget);
      expect(inKey('report-card-t-2026-1', find.text('New')), findsNothing);
      await tester.tap(find.byKey(const ValueKey('report-card-t-2026-2')));
      await tester.pumpAndSettle();
      expect(find.byType(ReportCardScreen), findsOneWidget);
      expect(s.reportCardIsNew('st-karmay', 't-2026-2'), isFalse);
      Navigator.of(tester.element(find.byType(ReportCardScreen))).pop();
      await tester.pumpAndSettle();
      expect(inKey('report-card-t-2026-2', find.text('New')), findsNothing);
      // Opened is per person: another reader of the same card still sees New.
      s.meId = 'p-other';
      expect(s.reportCardIsNew('st-karmay', 't-2026-2'), isTrue);
    });

    testWidgets('Tandin sees New after the principal approves VII A, and the Results tab counts it', (tester) async {
      final s = await start(tester, pTshewang);
      final ra = s.resultsApprovals.firstWhere((r) => r.sectionId == 'sec-VII' && !r.approved);
      s.approveResults(ra.id);
      await switchTo(tester, s, pTandin);
      expect(s.reportCardIsNew('st-tandin', ra.termId), isTrue);
      expect(s.newReportCards('st-tandin'), 1);
      s.goSection(HomeSection.studentResults);
      await tester.pumpAndSettle();
      await tapShown(tester, find.byKey(ValueKey('report-card-${ra.termId}')));
      expect(s.newReportCards('st-tandin'), 0);
    });
  });

  group('A6. rubric marking with Next student', () {
    testWidgets('pick levels, comment, Save and next moves to the next unmarked student', (tester) async {
      final s = await start(tester, pKarma);
      s.goSection(HomeSection.facilitatorMarks);
      await tester.pumpAndSettle();
      await tester.tap(find.text(s.rubric.name));
      await tester.pumpAndSettle();
      final students = s.studentsIn('sec-III');
      final term = s.currentTerm.id;
      // The second student is already fully graded: Next skips them.
      for (final c in s.rubric.criteria) {
        s.markBook.setLevel(students[1].id, 'Mathematics', term, c, 3);
      }
      s.commit();
      await tester.pumpAndSettle();
      final first = students.first;
      await tapShown(tester, find.byKey(ValueKey('rb-${first.id}')));
      final sheet = find.byKey(const ValueKey('rubric-sheet'));
      expect(sheet, findsOneWidget);
      expect(find.descendant(of: sheet, matching: find.text(first.name)), findsOneWidget);
      expect(find.descendant(of: sheet, matching: find.text('1 of ${students.length} marked')), findsOneWidget);
      for (var i = 0; i < s.rubric.criteria.length; i++) {
        await tester.tap(find.byKey(ValueKey('rb-level-$i-2')));
        await tester.pumpAndSettle();
        // Saved per criterion straight away, as before.
        expect(s.markBook.level(first.id, 'Mathematics', term, s.rubric.criteria[i]), 2);
      }
      expect(find.descendant(of: sheet, matching: find.text('2 of ${students.length} marked')), findsOneWidget);
      await tester.enterText(find.descendant(of: find.byKey(const ValueKey('rubric-comment')), matching: find.byType(TextField)), 'Explains her thinking clearly.');
      await tester.ensureVisible(find.byKey(const ValueKey('rubric-save-next')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const ValueKey('rubric-save-next')));
      await tester.pumpAndSettle();
      expect(s.markBook.rubricComment(first.id, 'Mathematics', term), 'Explains her thinking clearly.');
      expect(find.descendant(of: sheet, matching: find.text(students[2].name)), findsOneWidget);
      expect(tester.widget<TextField>(find.descendant(of: find.byKey(const ValueKey('rubric-comment')), matching: find.byType(TextField))).controller!.text, isEmpty);
      expect(tester.takeException(), isNull);
    });

    testWidgets('when everyone is marked, Save closes the sheet', (tester) async {
      final s = await start(tester, pKarma);
      s.goSection(HomeSection.facilitatorMarks);
      await tester.pumpAndSettle();
      await tester.tap(find.text(s.rubric.name));
      await tester.pumpAndSettle();
      final students = s.studentsIn('sec-III');
      final term = s.currentTerm.id;
      for (final st in students.skip(1)) {
        for (final c in s.rubric.criteria) {
          s.markBook.setLevel(st.id, 'Mathematics', term, c, 1);
        }
      }
      s.commit();
      await tester.pumpAndSettle();
      await tapShown(tester, find.byKey(ValueKey('rb-${students.first.id}')));
      for (var i = 0; i < s.rubric.criteria.length; i++) {
        await tester.tap(find.byKey(ValueKey('rb-level-$i-3')));
        await tester.pumpAndSettle();
      }
      expect(find.text('${students.length} of ${students.length} marked'), findsOneWidget);
      expect(find.text('Save and close'), findsOneWidget);
      await tester.ensureVisible(find.byKey(const ValueKey('rubric-save-next')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const ValueKey('rubric-save-next')));
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('rubric-sheet')), findsNothing);
    });
  });
}
