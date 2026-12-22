import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:nps_app_prototype/core/models.dart';
import 'package:nps_app_prototype/core/sample_data.dart';
import 'package:nps_app_prototype/core/store.dart';
import 'package:nps_app_prototype/core/theme.dart';
import 'package:nps_app_prototype/core/widgets.dart';
import 'package:nps_app_prototype/features/facilitator/facilitator_store.dart';
import 'package:nps_app_prototype/features/parent/family_store.dart';
import 'package:nps_app_prototype/features/principal/principal_data.dart';
import 'package:nps_app_prototype/features/staff/staff_data.dart';
import 'package:nps_app_prototype/main.dart';
import 'package:nps_app_prototype/features/discipline/discipline_screens.dart';
import 'package:nps_app_prototype/features/parent/work_screens.dart';

import 'nav.dart';

/// The README's six flows, in one store, switching person between steps, as
/// someone clicking through the prototype would. Each step uses the same
/// store action its screen calls, then opens the other person's tab.
void main() {
  useGoogleFonts = false;

  late ProtoStore s;

  Future<void> as(WidgetTester tester, String person, HomeSection section) async {
    popToShell(tester);
    s.signIn(person);
    s.goSection(section);
    await tester.pumpAndSettle();
    expect(tester.takeException(), isNull);
  }

  Future<void> start(WidgetTester tester) async {
    tester.view.physicalSize = const Size(390 * 3, 844 * 3);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);
    s = ProtoStore();
    await tester.pumpWidget(PrototypeApp(store: s));
  }

  testWidgets('1. roll call absence reaches the parent', (tester) async {
    await start(tester);
    await as(tester, pKarma, HomeSection.facilitatorAttendance);
    s.saveRollCall('sec-III', {'st-karmay': RollMark(Mark.absent)});
    await as(tester, pPema, HomeSection.parentOverview);
    expect(s.myNotifications().first.title, 'Karma is absent today');
    expect(find.textContaining('Absent'), findsWidgets);
  });

  testWidgets('2. work set by the facilitator is handed in by the parent and marked', (tester) async {
    await start(tester);
    await as(tester, pKarma, HomeSection.facilitatorWork);
    s.createAssignment(
      Assignment(
        id: 'a-new',
        sectionId: 'sec-III',
        subject: 'Mathematics',
        facilitatorId: pKarma,
        title: 'Shapes hunt',
        instructions: 'Find five shapes.',
        due: DateTime(2027, 3, 10, 9),
        handIn: HandIn.tick,
        setAt: s.now,
        maxMark: 5,
      ),
    );
    s.setAfternoon(true); // homework goes out with the diary
    await as(tester, pPema, HomeSection.parentWork);
    pickChild(s, 'st-karmay');
    await tester.pumpAndSettle();
    await tester.scrollUntilVisible(
      find.text('Shapes hunt'),
      300,
      scrollable: find.descendant(of: find.byType(TabBody), matching: find.byType(Scrollable)).first,
    );
    expect(find.text('Shapes hunt'), findsWidgets);
    s.handIn('a-new', 'st-karmay', status: SubStatus.ticked, note: 'Done together');
    await as(tester, pKarma, HomeSection.facilitatorWork);
    s.markWork('a-new', 'st-karmay', mark: 5, comment: 'Well done');
    await as(tester, pPema, HomeSection.parentWork);
    expect(s.submission('a-new', 'st-karmay').mark, 5);
    expect(s.myNotifications().first.title, 'Marked: Shapes hunt');
  });

  testWidgets('3. a diary signature with a reply shows in the sign-off list', (tester) async {
    await start(tester);
    await as(tester, pPema, HomeSection.parentWork);
    s.signDiary('st-karmay', '2027-03-05', reply: 'Thank you');
    await as(tester, pKarma, HomeSection.facilitatorDiary);
    expect(s.signature('st-karmay', '2027-03-05')!.reply, 'Thank you');
  });

  testWidgets('4. payment proof, confirmed by accounts, gives a receipt', (tester) async {
    await start(tester);
    await as(tester, pPema, HomeSection.parentFees);
    final owed = s.owedBy('st-tashi');
    expect(s.sendPaymentProof(studentId: 'st-tashi', amount: 2500, journalNo: '555111', paidOn: s.today), isNull);
    s.officeConfirmClaim(s.claims.last.id);
    await tester.pumpAndSettle();
    expect(s.owedBy('st-tashi'), owed - 2500);
    expect(s.claims.last.receiptNo, isNotNull);
    expect(s.myNotifications().first.title, 'Payment confirmed');
  });

  testWidgets('5. leave asked by a facilitator is approved by the principal', (tester) async {
    await start(tester);
    await as(tester, pKarma, HomeSection.staffLeave);
    final r = s.requestLeave(typeId: 'lt-casual', from: DateTime(2027, 3, 18), to: DateTime(2027, 3, 19), reason: 'Family puja');
    await as(tester, pTshewang, HomeSection.principalApprovals);
    expect(s.pendingLeave().map((x) => x.id), contains(r.id));
    s.decideLeave(r.id, approve: true);
    await as(tester, pKarma, HomeSection.staffLeave);
    expect(s.leaveBalance(pKarma, 'lt-casual').used, 2);
    expect(s.myNotifications().first.kind, 'leave');
  });

  testWidgets('6. results approved by the principal reach the family', (tester) async {
    await start(tester);
    // Late Term 2 2026 results for VII A.
    await as(tester, pTandin, HomeSection.studentResults);
    expect(s.resultsOut('sec-VII', 't-2026-2'), isFalse);
    await as(tester, pTshewang, HomeSection.principalApprovals);
    s.approveResults('ra-2');
    await as(tester, pTandin, HomeSection.studentResults);
    expect(s.resultsOut('sec-VII', 't-2026-2'), isTrue);

    // Term 1 2027 (still open) results for III A, sent by the class facilitator.
    await as(tester, pKarma, HomeSection.facilitatorMarks);
    s.submitResults('sec-III', 't-2027-1');
    await as(tester, pTshewang, HomeSection.principalApprovals);
    final ra = s.pendingResults().firstWhere((r) => r.sectionId == 'sec-III');
    s.approveResults(ra.id);
    await as(tester, pPema, HomeSection.parentResults);
    expect(s.resultsOut('sec-III', 't-2027-1'), isTrue);
    expect(s.termsOut('sec-III').map((t) => t.id), contains('t-2027-1'));
  });

  testWidgets('7. a discipline note reaches the parent, who reads it and replies', (tester) async {
    await start(tester);
    await as(tester, pKarma, HomeSection.facilitatorAttendance);
    Navigator.of(tester.element(find.byType(Scaffold).first)).push(MaterialPageRoute(builder: (_) => const NewDisciplineScreen(studentId: 'st-karmay')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('discipline-save')));
    await tester.pumpAndSettle();
    expect(find.text('Pick what kind of note this is.'), findsOneWidget);
    final before = s.disciplineFor('st-karmay').length;
    s.recordDiscipline(studentId: 'st-karmay', date: s.today, category: 'Uniform', description: 'Came without the school gho.', action: 'Parents informed', severity: Severity.minor);
    pickChild(s, 'st-karmay');
    await as(tester, pPema, HomeSection.parentDiscipline);
    expect(s.disciplineFor('st-karmay').length, before + 1);
    expect(s.myNotifications().first.kind, 'discipline');
    expect(find.byType(DisciplineScreen), findsOneWidget);
    Navigator.of(tester.element(find.byType(Scaffold).first)).push(MaterialPageRoute(builder: (_) => const DisciplineScreen(studentId: 'st-karmay')));
    await tester.pumpAndSettle();
    expect(find.text('Uniform'), findsWidgets);
    final d = s.disciplineFor('st-karmay').first;
    Navigator.of(tester.element(find.byType(DisciplineScreen))).push(MaterialPageRoute(builder: (_) => DisciplineDetailScreen(recordId: d.id)));
    await tester.pumpAndSettle();
    await tester.enterText(find.descendant(of: find.byKey(const Key('discipline-reply')), matching: find.byType(TextField)), 'We talked about it.');
    await tester.tap(find.byKey(const Key('discipline-ack')));
    await tester.pumpAndSettle();
    expect(d.acknowledgedById, pPema);
    expect(d.parentReply, 'We talked about it.');
    expect(tester.takeException(), isNull);
  });

  testWidgets('8. the parent sees each class of the day with what was taught', (tester) async {
    await start(tester);
    await as(tester, pPema, HomeSection.parentWork);
    final day = s.diaryByClass('st-karmay', '2027-03-05');
    expect(day.where((c) => c.slot != null).length, 7);
    expect(day.where((c) => c.slot != null).every((c) => c.entries.any((e) => e.kind == DiaryKind.classwork)), isTrue);
    Navigator.of(tester.element(find.byType(Scaffold).first)).push(
      MaterialPageRoute(
        builder: (_) => const DiaryDayScreen(studentId: 'st-karmay', day: '2027-03-05'),
      ),
    );
    await tester.pumpAndSettle();
    expect(find.text('P1'), findsOneWidget);
    expect(find.text('Taught'), findsWidgets);
    expect(tester.takeException(), isNull);

    // Today, before 15:30: the classes show, what was taught comes later. Covers show.
    s.setAfternoon(false);
    final today = s.diaryByClass('st-karmay', s.todayKey);
    expect(today.where((c) => c.slot != null).length, 7);
    expect(today.expand((c) => c.entries), isEmpty);
    expect(s.classesOn('sec-III', s.today).any((t) => t.coverFor == 'p-kinley' && t.facilitatorId == 'p-rinzin'), isTrue);

    // A line a facilitator adds goes under their period with that class.
    await as(tester, pKarma, HomeSection.facilitatorDiary);
    final first = s.classesOn('sec-III', s.today).first;
    s.addDiaryEntry(sectionId: 'sec-III', subject: first.subject, kind: DiaryKind.homework, text: 'Page 40.');
    expect(s.diary.last.period, first.period);
  });
}
