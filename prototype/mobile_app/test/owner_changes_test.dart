import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:nps_app_prototype/core/models.dart';
import 'package:nps_app_prototype/core/sample_data.dart';
import 'package:nps_app_prototype/core/store.dart';
import 'package:nps_app_prototype/core/theme.dart';
import 'package:nps_app_prototype/core/widgets.dart';
import 'package:nps_app_prototype/features/facilitator/facilitator_store.dart';
import 'package:nps_app_prototype/features/parent/fees_screens.dart';
import 'package:nps_app_prototype/features/parent/results_screens.dart';
import 'package:nps_app_prototype/features/parent/family_store.dart';
import 'package:nps_app_prototype/main.dart';

import 'nav.dart';

/// The owner's changes of 2026-12-22: simpler fees, homework written once in
/// the class diary, and the school's real exam pattern.
Future<ProtoStore> openAs(WidgetTester tester, String who, HomeSection x) async {
  tester.view.physicalSize = const Size(390 * 3, 844 * 3);
  tester.view.devicePixelRatio = 3;
  addTearDown(tester.view.reset);
  final s = ProtoStore()..signIn(who);
  await tester.pumpWidget(PrototypeApp(store: s));
  await tester.pumpAndSettle();
  await goSection(tester, s, x);
  return s;
}

Finder fieldIn(String key) => find.descendant(of: find.byKey(ValueKey(key)), matching: find.byType(TextField));

Future<void> tapShown(WidgetTester tester, Finder f) async {
  await tester.ensureVisible(f);
  await tester.pumpAndSettle();
  await tester.tap(f);
  await tester.pumpAndSettle();
}

void main() {
  useGoogleFonts = false;

  group('fees', () {
    testWidgets('the screen says what to pay now, and keeps later fees apart', (tester) async {
      final s = await openAs(tester, pPema, HomeSection.parentFees);
      pickChild(s, 'st-karmay');
      await tester.pumpAndSettle();
      final now = find.byKey(const ValueKey('fees-now'));
      // The rest of the first half; Art club (10 March) and July are not due.
      expect(find.descendant(of: now, matching: find.text('Nu. 6,000')), findsWidgets);
      expect(find.descendant(of: now, matching: find.text('Art club, March')), findsNothing);
      expect(find.text('Coming next'), findsOneWidget);
      expect(find.text('Art club, March'), findsOneWidget);
    });

    testWidgets('once proof covers the amount, the parent is not asked to pay again', (tester) async {
      final s = await openAs(tester, pPema, HomeSection.parentFees);
      pickChild(s, 'st-karmay');
      for (final c in s.claims.where((c) => c.studentId == 'st-karmay' && c.status == ClaimStatus.claimed).toList()) {
        s.claims.remove(c);
      }
      s.commit();
      await tester.pumpAndSettle();
      expect(find.text('I have paid'), findsOneWidget);
      expect(s.sendPaymentProof(studentId: 'st-karmay', amount: 6000, journalNo: '44556677', paidOn: s.today), isNull);
      await tester.pumpAndSettle();
      expect(find.textContaining('You do not need to do anything'), findsOneWidget);
      expect(find.text('I have paid'), findsNothing);
      expect(tester.takeException(), isNull);
    });
  });

  testWidgets('payment proof needs the screenshot; the journal number is optional', (tester) async {
    final s = await openAs(tester, pPema, HomeSection.parentFees);
    pickChild(s, 'st-karmay');
    await tester.pumpAndSettle();
    await tapShown(tester, find.text('I have paid'));
    final n0 = s.claims.length;
    await tapShown(tester, find.byKey(const Key('proof-send')));
    expect(find.text('Attach the screenshot of the payment.'), findsOneWidget);
    expect(s.claims.length, n0);
    await tapShown(tester, find.byKey(const Key('proof-shot')));
    await tapShown(tester, find.byKey(const Key('proof-send')));
    final c = s.claims.last;
    expect((s.claims.length, c.journalNo, c.status), (n0 + 1, null, ClaimStatus.claimed));
    expect(find.textContaining('null'), findsNothing);
    // A second one without a number is not taken for a duplicate.
    expect(s.sendPaymentProof(studentId: 'st-karmay', amount: 100, journalNo: ' ', paidOn: s.today), isNull);
    s.officeConfirmClaim(c.id);
    expect(s.receipts.last.method, 'Bank transfer, journal ${c.journalNo}');
    expect(c.journalNo, isNotNull);
    await tester.pumpAndSettle();
    expect(tester.takeException(), isNull);
  });

  group('homework is written once, in the class diary', () {
    testWidgets('homework to hand in, from the period, reaches the family as one diary line and one hand-in', (tester) async {
      final s = await openAs(tester, pKarma, HomeSection.facilitatorDiary);
      final t = s.timetableForFacilitator(pKarma, s.today).first;
      final n0 = s.assignments.length;
      await tapShown(tester, find.byKey(ValueKey('diary-period-${t.sectionId}-${t.period}')));
      await tester.enterText(fieldIn('period-taught'), 'Adding fractions.');
      await tapShown(tester, find.byKey(const ValueKey('period-homework')));
      final list = find.byWidgetPredicate((w) => w is Scrollable && w.axisDirection == AxisDirection.down).last;
      await tester.enterText(fieldIn('na-title'), 'Exercise 3B.');
      await tester.scrollUntilVisible(find.byKey(const ValueKey('na-handin-photo')), 200, scrollable: list);
      await tapShown(tester, find.byKey(const ValueKey('na-handin-photo')));
      await tester.scrollUntilVisible(find.byKey(const ValueKey('na-max')), 200, scrollable: list);
      await tester.enterText(fieldIn('na-max'), '10');
      await tapShown(tester, find.byKey(const ValueKey('send-assignment')));
      expect(s.assignments.length, n0, reason: 'it goes out with the diary, not before');
      await tapShown(tester, find.byKey(const ValueKey('save-period-diary')));
      final a = s.assignments.last;
      expect((s.assignments.length, a.title, a.handIn, a.maxMark, a.sectionId), (n0 + 1, 'Exercise 3B.', HandIn.photo, 10, t.sectionId));
      expect(s.diary.where((e) => e.assignmentId == a.id).single.text, 'Exercise 3B.');
      expect(a.due.weekday, lessThanOrEqualTo(5));
      expect(tester.takeException(), isNull);
    });

    test('saving again changes the same homework; it can be dropped until a family hands in', () {
      final s = ProtoStore()..signIn(pKarma);
      final t = s.timetableForFacilitator(pKarma, s.today).first;
      final n0 = s.assignments.length;
      final due = s.today.add(const Duration(days: 2));
      void save(HomeworkDraft? hw) => s.savePeriodDiary(sectionId: t.sectionId, period: t.period, subject: FacilitatorStore.plainSubject(t.subject), taught: 'Fractions', homework: hw);
      save(HomeworkDraft(title: 'One', how: HandIn.photo, due: due, maxMark: 10));
      final id = s.periodHomework(t.sectionId, t.period)!.id;
      save(HomeworkDraft(title: 'Two', how: HandIn.tick, due: due));
      expect((s.assignments.length, s.periodHomework(t.sectionId, t.period)!.id, s.assignment(id).title, s.assignment(id).handIn), (n0 + 1, id, 'Two', HandIn.tick));
      save(HomeworkDraft(title: 'Two', instructions: 'Read it aloud.', attachment: 'two.pdf', due: due));
      expect((s.assignments.length, s.periodDiary(t.sectionId, t.period).homework), (n0, 'Two\nRead it aloud.'));
      final again = s.periodHomeworkDraft(t.sectionId, t.period)!;
      expect((again.title, again.instructions, again.attachment, again.due, again.how), ('Two', 'Read it aloud.', 'two.pdf', due, null), reason: 'opens again as it was filled in');

      save(HomeworkDraft(title: 'Three', how: HandIn.photo, due: due, maxMark: 10));
      final a = s.periodHomework(t.sectionId, t.period)!;
      final kid = s.studentsIn(t.sectionId).first.id;
      s.handIn(a.id, kid, status: SubStatus.submitted, photos: 1);
      save(null);
      expect(s.assignments, contains(a), reason: 'work already handed in is never lost');
      expect(s.submission(a.id, kid).status, SubStatus.submitted);
      expect(s.periodHomework(t.sectionId, t.period), a, reason: 'the diary keeps its line');
    });

    test('homework waits for 15:30 and comes in one message per child', () {
      final s = ProtoStore()..signIn(pKarma);
      final due = s.nextSchoolMorning;
      final n0 = s.notifications.length;
      Assignment hw(String id, String title) =>
          Assignment(id: id, sectionId: 'sec-VII', subject: 'Mathematics', facilitatorId: pKarma, title: title, instructions: title, due: due, handIn: HandIn.photo, setAt: s.now);
      List<AppNotification> about(String person, String text) => s.notifications.where((n) => n.personId == person && n.body.contains(text)).toList();
      s.createAssignment(hw('a-1', 'Ratio sheet'));
      s.createAssignment(hw('a-2', 'Graph sheet'));
      expect(s.notifications.length, n0);
      expect(s.workViews('st-tandin').upcoming.map((a) => a.id), isNot(contains('a-1')));
      expect(s.assignmentsFor('sec-VII').map((a) => a.id), containsAll(['a-1', 'a-2']), reason: 'the facilitator sees it at once');

      // Moving the prototype clock back and forth does not send it twice.
      s
        ..setAfternoon(true)
        ..setAfternoon(false);
      expect(s.notifications.length, n0);
      s
        ..setAfternoon(true)
        ..setAfternoon(true);
      for (final person in [pTandin, s.student('st-tandin').guardianIds.first]) {
        final n = about(person, 'Ratio sheet').single;
        expect(n.body, contains('Graph sheet'));
        expect((n.at.hour, n.at.minute), (15, 30));
      }
      expect(s.workViews('st-tandin').upcoming.map((a) => a.id), containsAll(['a-1', 'a-2']));

      // Written after 15:30, with the period: one update, not two.
      final n1 = s.notifications.length;
      final t = s.timetableForFacilitator(pKarma, s.today).firstWhere((t) => t.sectionId == 'sec-VII');
      s.savePeriodDiary(
        sectionId: 'sec-VII',
        period: t.period,
        subject: 'Mathematics',
        taught: 'Ratios.',
        homework: HomeworkDraft(title: 'Late sheet', how: HandIn.tick, due: due),
      );
      expect(s.notifications.take(s.notifications.length - n1).where((n) => n.personId == pTandin), hasLength(1));
      expect(about(pTandin, 'Late sheet').single.title, 'Diary update, VII A');
      expect(s.workViews('st-tandin').upcoming.map((a) => a.title), contains('Late sheet'));
    });

    testWidgets('Home has one Class diary button for a facilitator, and no Work button', (tester) async {
      final s = await openAs(tester, pKarma, HomeSection.facilitatorToday);
      popToShell(tester);
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('home-facilitatorDiary')), findsOneWidget);
      expect(find.byKey(const ValueKey('home-facilitatorWork')), findsNothing);
      // Notices still open the homework view.
      await goSection(tester, s, HomeSection.facilitatorWork);
      expect(find.byKey(const ValueKey('new-assignment')), findsOneWidget);
    });
  });

  group('exams', () {
    test('each term has one unit test and one exam; Class VI sits a trial exam', () {
      final s = ProtoStore();
      List<String> names(String term, String sec) => [for (final a in s.assessmentsFor(term)) s.assessmentName(a, sec)];
      expect(names('t-2026-1', 'sec-III'), ['Unit test 1', 'Mid-term exam']);
      expect(names('t-2026-2', 'sec-III'), ['Unit test 2', 'Annual exam']);
      expect(names('t-2026-1', 'sec-VI'), ['Unit test 1', 'Mid-term exam']);
      expect(names('t-2026-2', 'sec-VI'), ['Unit test 2', 'Trial exam']);
    });

    testWidgets('a facilitator adds class tests, which never touch the report card', (tester) async {
      final s = await openAs(tester, pKarma, HomeSection.facilitatorMarks);
      final term = s.currentTerm.id;
      final before = (s.subjectPercent('st-karmay', 'Mathematics', term), s.missingMarks('sec-III', term));
      final n0 = s.classTestsFor('sec-III', 'Mathematics', term).length;
      await tapShown(tester, find.byKey(const ValueKey('add-class-test')));
      await tester.enterText(fieldIn('ct-name'), 'times tables');
      await tester.enterText(fieldIn('ct-out-of'), '20');
      await tapShown(tester, find.byKey(const ValueKey('save-class-test')));
      final a = s.classTestsFor('sec-III', 'Mathematics', term).last;
      expect((s.classTestsFor('sec-III', 'Mathematics', term).length, a.name, a.outOf), (n0 + 1, 'Class test: times tables', 20));
      expect(find.byKey(ValueKey('mk-test-${a.id}')), findsOneWidget);
      s.markBook.setMark('st-karmay', 'Mathematics', a.id, 2);
      expect((s.subjectPercent('st-karmay', 'Mathematics', term), s.missingMarks('sec-III', term)), before);
      await tester.scrollUntilVisible(find.byKey(const ValueKey('remove-class-test')), 200, scrollable: find.byWidgetPredicate((w) => w is Scrollable && w.axisDirection == AxisDirection.down).last);
      await tapShown(tester, find.byKey(const ValueKey('remove-class-test')));
      await tester.tap(find.text('Remove').last);
      await tester.pumpAndSettle();
      expect(s.assessments, isNot(contains(a)));
      expect(s.markBook.mark('st-karmay', 'Mathematics', a.id), isNull);
    });

    testWidgets('parents see unit and class tests as they are marked, but not the exam', (tester) async {
      final s = await openAs(tester, pPema, HomeSection.parentResults);
      pickChild(s, 'st-karmay');
      s.markBook.setMark('st-karmay', 'Mathematics', 't-2027-1-ut', 20);
      s.markBook.setMark('st-karmay', 'Mathematics', 't-2027-1-exam', 71);
      s.commit();
      await tester.pumpAndSettle();
      expect(find.text('Tests this term'), findsOneWidget);
      expect(find.text('Class test: fractions'), findsOneWidget);
      expect(find.text('20 out of 25'), findsOneWidget);
      expect(find.text('71 out of 100'), findsNothing);
      expect(find.text('Mid-term exam'), findsNothing);
      push(shellContext(tester), const ReportCardScreen(studentId: 'st-karmay', termId: 't-2026-2'));
      await tester.pumpAndSettle();
      expect(find.text('Annual report card 2026'), findsWidgets);
      expect(tester.takeException(), isNull);
    });
  });

  testWidgets('past payments lists receipts', (tester) async {
    final s = await openAs(tester, pPema, HomeSection.parentFees);
    await tapShown(tester, find.byKey(const ValueKey('past-payments')));
    expect(find.byType(PastPaymentsScreen), findsOneWidget);
    expect(s.receipts, isNotEmpty);
  });
}
