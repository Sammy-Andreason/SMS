import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:nps_app_prototype/core/models.dart';
import 'package:nps_app_prototype/core/sample_data.dart';
import 'package:nps_app_prototype/core/store.dart';
import 'package:nps_app_prototype/core/theme.dart';
import 'package:nps_app_prototype/core/widgets.dart';
import 'package:nps_app_prototype/features/auth/sign_in_screen.dart';
import 'package:nps_app_prototype/features/facilitator/attendance_tab.dart';
import 'package:nps_app_prototype/features/facilitator/diary_tab.dart';
import 'package:nps_app_prototype/features/facilitator/facilitator_store.dart';
import 'package:nps_app_prototype/features/facilitator/marks_tab.dart';
import 'package:nps_app_prototype/features/facilitator/today_tab.dart';
import 'package:nps_app_prototype/features/librarian/library_data.dart';
import 'package:nps_app_prototype/features/parent/family_store.dart';
import 'package:nps_app_prototype/features/parent/family_widgets.dart';
import 'package:nps_app_prototype/features/parent/guardian_screens.dart';
import 'package:nps_app_prototype/features/principal/principal_data.dart';
import 'package:nps_app_prototype/features/principal/today_tab.dart';
import 'package:nps_app_prototype/features/shell/inbox_screen.dart';
import 'package:nps_app_prototype/main.dart';

import 'nav.dart';

/// Fixes from the review of the four batches of 2026-12-08.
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

Future<void> tapNotice(WidgetTester tester, String title) async {
  await tapShellTab(tester, 'Notifications');
  expect(find.byType(InboxTab), findsOneWidget);
  await tapShown(tester, find.text(title).first);
  expect(tester.takeException(), isNull);
}

Finder inKey(String key, Finder f) => find.descendant(of: find.byKey(ValueKey(key)), matching: f);

bool enabled(WidgetTester tester, Finder f) => tester.widget<ButtonStyleButton>(f).onPressed != null;

/// Opens the prototype controls from the sign-in screen.
Future<void> openControls(WidgetTester tester, ProtoStore s) async {
  tester.state<NavigatorState>(find.byType(Navigator).first).popUntil((r) => r.isFirst);
  s.signOut();
  await tester.pumpAndSettle();
  await tester.tap(find.text('Controls'));
  await tester.pumpAndSettle();
}

void main() {
  useGoogleFonts = false;

  group('I1. a parent\'s request never changes an existing person\'s sign-in', () {
    testWidgets('Kinley\'s phone with another email: the office sees the match, Add is refused, his email stays empty', (tester) async {
      final s = await start(tester, pPema);
      expect(s.person('p-kinley').email, isNull);
      expect(s.askAddGuardian(studentId: 'st-tashi', relation: Relation.guardian, name: 'Kinley Wangchuk', phone: '77302245', email: 'kin@x.com'), isNull);
      final req = s.guardianRequests.last;
      final m = s.guardianMatch(req);
      expect(m.person?.id, 'p-kinley');
      expect(m.refusal, isNotNull);

      await openControls(tester, s);
      final match = find.byKey(ValueKey('office-guardian-${req.id}-match'));
      await reveal(tester, match);
      expect(inKey('office-guardian-${req.id}-match', find.textContaining('This phone belongs to Kinley Wangchuk, staff')), findsOneWidget);
      expect(enabled(tester, find.byKey(ValueKey('office-guardian-${req.id}-add'))), isFalse);

      // Called straight on the store, it is refused as well.
      expect(s.officeAnswerGuardian(req.id, add: true), isNotNull);
      expect(req.status, GuardianRequestStatus.waiting);
      expect(s.person('p-kinley').email, isNull);
      expect(s.findByContact('kin@x.com'), isNull);
      expect(s.student('st-tashi').guardianIds, isNot(contains('p-kinley')));
      // The office declines, and Pema is told.
      await tapShown(tester, find.byKey(ValueKey('office-guardian-${req.id}-decline')));
      expect(req.status, GuardianRequestStatus.declined);
    });

    testWidgets('a student login cannot be asked for as a parent', (tester) async {
      final s = await start(tester, pPema);
      expect(s.askAddGuardian(studentId: 'st-tashi', relation: Relation.father, name: 'Someone', phone: '17554433', email: 'tandin.w@nps.example'), isNotNull);
      expect(s.askAddGuardian(studentId: 'st-tashi', relation: Relation.father, name: 'Someone', phone: '77851204', email: 'someone@gmail.com'), isNotNull);
      expect(s.guardianRequests.where((r) => r.status == GuardianRequestStatus.waiting), isEmpty);
      // A request that got in another way is still refused by the office.
      final r = GuardianRequest(id: 'gr-x', studentId: 'st-tashi', byId: pPema, relation: Relation.father, name: 'X', phone: '17554433', email: 'tandin.w@nps.example', at: s.now);
      s.guardianRequests.add(r);
      expect(s.guardianMatch(r).refusal, contains('student'));
      expect(s.officeAnswerGuardian(r.id, add: true), isNotNull);
      expect(s.rolesAt(pTandin, s.schoolId!), isNot(contains(Role.parent)));
    });

    testWidgets('email of one person and phone of another: refused', (tester) async {
      final s = await start(tester, pPema);
      // Karma Tenzin's email with Kinley's phone.
      expect(s.askAddGuardian(studentId: 'st-tashi', relation: Relation.father, name: 'Karma Tenzin', phone: '77302245', email: 'karma.t@nps.example'), isNull);
      final req = s.guardianRequests.last;
      expect(s.guardianMatch(req).refusal, isNotNull);
      expect(s.officeAnswerGuardian(req.id, add: true), isNotNull);
      expect(s.student('st-tashi').guardianIds, isNot(contains(pKarma)));
    });

    testWidgets('a full match is linked as is, and the office is told who it is', (tester) async {
      final s = await start(tester, pPema);
      expect(s.askAddGuardian(studentId: 'st-tashi', relation: Relation.father, name: 'Karma Tenzin', phone: '77129034', email: 'karma.t@nps.example'), isNull);
      final req = s.guardianRequests.last;
      final m = s.guardianMatch(req);
      expect((m.person?.id, m.refusal), (pKarma, null));
      expect(m.note, contains('Karma Tenzin'));
      final email = s.person(pKarma).email;
      expect(s.officeAnswerGuardian(req.id, add: true), isNull);
      expect(s.person(pKarma).email, email);
      expect(s.student('st-tashi').guardianIds, contains(pKarma));
    });

    testWidgets('the no-email sign-in demo still works after the office acts', (tester) async {
      final s = await start(tester, pPema);
      s.askAddGuardian(studentId: 'st-tashi', relation: Relation.guardian, name: 'Kinley Wangchuk', phone: '77302245', email: 'kinley.w@gmail.com');
      s.officeAnswerGuardian(s.guardianRequests.last.id, add: true);
      s.signOut();
      await tester.pumpAndSettle();
      await tester.enterText(find.byType(TextField).first, '77302245');
      await tester.tap(find.text('Sign in').last);
      await tester.pumpAndSettle();
      expect(find.textContaining('Ask the school office to add your email'), findsOneWidget);
      expect(find.byType(SignInScreen), findsNothing);
    });
  });

  group('I2. a cover facilitator\'s Diary tab', () {
    testWidgets('lists the classes Rinzin covers today, and shows the line he wrote', (tester) async {
      final s = await start(tester, pRinzin);
      final first = s.timetableForFacilitator(pRinzin, s.today).first;
      s.addDiaryEntry(sectionId: first.sectionId, subject: 'Dzongkha', kind: DiaryKind.homework, text: 'Read page 12 aloud.', period: first.period);
      s.goSection(HomeSection.facilitatorDiary);
      await tester.pumpAndSettle();
      expect(find.byType(DiaryTab), findsOneWidget);
      await tester.tap(find.byKey(const ValueKey('diary-view-day')));
      await tester.pumpAndSettle();
      expect(find.text('You have no classes this year'), findsNothing);
      expect(find.textContaining(s.section(first.sectionId).label), findsWidgets);
      await reveal(tester, find.text('Read page 12 aloud.'));
      expect(find.text('Read page 12 aloud.'), findsOneWidget);
      // No sign-off list: that is for the class facilitator.
      expect(find.text('Signed by parents'), findsNothing);
      // Add a line opens with the covered subject.
      await tapShown(tester, find.byKey(const ValueKey('add-diary-line')));
      expect(find.byType(DiaryLineScreen), findsOneWidget);
      expect(find.text('Dzongkha'), findsWidgets);
      await tester.enterText(find.descendant(of: find.byKey(const ValueKey('diary-text')), matching: find.byType(TextField)), 'Spelling test tomorrow.');
      await tester.tap(find.byKey(const ValueKey('save-diary-line')));
      await tester.pumpAndSettle();
      expect((s.diary.last.subject, s.diary.last.facilitatorId), ('Dzongkha', pRinzin));
      expect(tester.takeException(), isNull);
    });
  });

  group('M1. the last rubric student', () {
    testWidgets('closing on a half-marked last student does not say everyone is marked', (tester) async {
      final s = await start(tester, pKarma);
      final kids = s.studentsIn('sec-III');
      final subject = s.subjectsTaught(pKarma, 'sec-III').first;
      final term = s.currentTerm.id;
      for (final st in kids.take(kids.length - 1)) {
        for (final c in s.rubric.criteria) {
          s.markBook.setLevel(st.id, subject, term, c, 2);
        }
      }
      showRubricSheet(shellContext(tester), sectionId: 'sec-III', subject: subject, termId: term, studentId: kids.last.id);
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const ValueKey('rb-level-0-1')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const ValueKey('rubric-save-next')));
      await tester.pumpAndSettle();
      expect(find.textContaining('is marked'), findsNothing);
      expect(find.textContaining('${kids.length - 1} of ${kids.length} marked'), findsOneWidget);
    });
  });

  group('M2. a class whose facilitator is on leave', () {
    testWidgets('V A\'s roll call today is taken by Rinzin, who stands in for Kinley', (tester) async {
      final s = await start(tester, pTshewang);
      await goSection(tester, s, HomeSection.principalToday);
      expect(s.rollCallTaker('sec-V'), pRinzin);
      expect(s.rollCallTaker('sec-III'), pKarma);
      expect(s.rollCall('sec-V', s.todayKey)!.byId, pRinzin);
      await reveal(tester, find.byKey(const ValueKey('board-sec-V')));
      expect(inKey('board-sec-V', find.textContaining('Rinzin Dorji')), findsOneWidget);
      expect(inKey('board-sec-V', find.textContaining('Kinley')), findsNothing);
    });

    testWidgets('a reminder for V A goes to Rinzin, and opens his V A roll call', (tester) async {
      final s = await start(tester, pTshewang);
      s.rollCalls.removeWhere((r) => r.sectionId == 'sec-V' && r.day == s.todayKey);
      expect(s.rollCallLate(), unorderedEquals([pKarma, pRinzin]));
      s.remindRollCall();
      final sent = s.notifications.where((n) => n.kind == 'attendance' && n.at == s.now).map((n) => n.personId);
      expect(sent, isNot(contains('p-kinley')));
      expect(sent, contains(pRinzin));
      await switchTo(tester, s, pRinzin);
      await tapNotice(tester, 'Roll call not taken yet');
      expect(find.byType(AttendanceTab), findsOneWidget);
      expect(find.text('Roll call, V A'), findsOneWidget);
      await tapShown(tester, find.byKey(const ValueKey('save-roll-call')));
      expect(s.rollCall('sec-V', s.todayKey)!.byId, pRinzin);
    });

    testWidgets('a V A parent\'s leave request goes to Rinzin, who answers it in his roll call', (tester) async {
      final s = await start(tester);
      final kid = s.studentsIn('sec-V').first;
      s.signIn(kid.guardianIds.first);
      expect(s.askChildLeave(studentId: kid.id, from: s.today, to: s.today, reason: ChildLeaveReason.sick), isNull);
      final n = s.notifications.firstWhere((n) => n.kind == 'leave');
      expect(n.personId, pRinzin);
      expect(n.target!.section, HomeSection.facilitatorAttendance);
      await switchTo(tester, s, pRinzin);
      await tapNotice(tester, n.title);
      expect(find.byType(AttendanceTab), findsOneWidget);
      final l = s.childLeaves.last;
      await tapShown(tester, find.byKey(ValueKey('child-leave-${l.id}-accept')));
      expect(l.status, ChildLeaveStatus.accepted);
    });

    testWidgets('with nobody covering, the principal is asked, and answers on Today', (tester) async {
      final s = await start(tester);
      s.substitutions.clear();
      expect(s.rollCallTaker('sec-V'), pTshewang);
      final kid = s.studentsIn('sec-V').first;
      s.signIn(kid.guardianIds.first);
      expect(s.askChildLeave(studentId: kid.id, from: s.today, to: s.today, reason: ChildLeaveReason.sick), isNull);
      final n = s.notifications.firstWhere((n) => n.kind == 'leave');
      expect(n.personId, pTshewang);
      expect(s.rolesAt(pTshewang, n.schoolId), contains(n.target!.role));
      await switchTo(tester, s, pTshewang);
      await tapNotice(tester, n.title);
      expect(find.byType(PrincipalTodayTab), findsOneWidget);
      final l = s.childLeaves.last;
      await tapShown(tester, find.byKey(ValueKey('child-leave-${l.id}-accept')));
      expect(l.status, ChildLeaveStatus.accepted);
      // The principal does not remind himself.
      s.rollCalls.removeWhere((r) => r.sectionId == 'sec-V' && r.day == s.todayKey);
      expect(s.rollCallLate(), [pKarma]);
    });
  });

  group('M3. absence alerts are sent once per student per day', () {
    testWidgets('an offline re-save does not send them again', (tester) async {
      final s = await start(tester, pUgyen);
      int count() => s.notifications.where((n) => n.kind == 'absence' && n.studentId == 'st-tandin').length;
      s.saveRollCall('sec-VII', {'st-tandin': RollMark(Mark.absent)});
      expect(count(), 2);
      s.setOnline(false);
      s.saveRollCall('sec-VII', {'st-tandin': RollMark(Mark.absent)});
      s.setOnline(true);
      expect(count(), 2);
      // Present, then absent again: still once a day.
      s.saveRollCall('sec-VII', {});
      s.saveRollCall('sec-VII', {'st-tandin': RollMark(Mark.absent)});
      expect(count(), 2);
    });

    testWidgets('a first save made offline sends them once it syncs', (tester) async {
      final s = await start(tester, pKarma);
      final kid = s.studentsIn('sec-III').first;
      s.setOnline(false);
      s.saveRollCall('sec-III', {kid.id: RollMark(Mark.absent)});
      expect(s.notifications.where((n) => n.kind == 'absence' && n.studentId == kid.id), isEmpty);
      s.setOnline(true);
      expect(s.notifications.where((n) => n.kind == 'absence' && n.studentId == kid.id), isNotEmpty);
    });
  });

  group('M4. period attendance and accepted leave', () {
    testWidgets('a child on accepted leave starts absent before the roll call is taken', (tester) async {
      final s = await start(tester, pPema);
      s.askChildLeave(studentId: 'st-karmay', from: s.today, to: s.today, reason: ChildLeaveReason.sick);
      s.signIn(pKarma);
      s.answerChildLeave(s.childLeaves.last.id, accept: true);
      expect(s.rollCall('sec-III', s.todayKey), isNull);
      await switchTo(tester, s, pRinzin);
      final slot = s.timetableForFacilitator(pRinzin, s.today).firstWhere((t) => t.sectionId == 'sec-III');
      push(shellContext(tester), PeriodAttendanceScreen(sectionId: 'sec-III', period: slot.period));
      await tester.pumpAndSettle();
      await reveal(tester, find.byKey(const ValueKey('pa-st-karmay')));
      expect(inKey('pa-st-karmay', find.text('Absent')), findsOneWidget);
    });
  });

  group('M5. a roll call saved offline has not reached the principal', () {
    testWidgets('the board still shows III A as not taken', (tester) async {
      final s = await start(tester, pKarma);
      s.setOnline(false);
      s.saveRollCall('sec-III', {});
      await switchTo(tester, s, pTshewang);
      await goSection(tester, s, HomeSection.principalToday);
      expect(s.rollCallMissing().map((x) => x.id), contains('sec-III'));
      expect(s.sectionDay('sec-III', s.todayKey), isNull);
      await reveal(tester, find.byKey(const ValueKey('board-sec-III')));
      expect(inKey('board-sec-III', find.text('Not taken yet')), findsOneWidget);
      s.setOnline(true);
      await tester.pumpAndSettle();
      expect(inKey('board-sec-III', find.text('Taken')), findsOneWidget);
    });
  });

  group('M6. leave is for school days', () {
    testWidgets('a weekend alone is refused; weekend ends are trimmed', (tester) async {
      final s = await start(tester, pPema);
      expect(s.askChildLeave(studentId: 'st-karmay', from: DateTime(2027, 3, 13), to: DateTime(2027, 3, 14), reason: ChildLeaveReason.sick), isNotNull);
      expect(s.childLeaves.where((l) => l.studentId == 'st-karmay' && l.byId == pPema && l.at == s.now), isEmpty);
      // Saturday to Tuesday becomes Monday to Tuesday.
      expect(s.askChildLeave(studentId: 'st-karmay', from: DateTime(2027, 3, 13), to: DateTime(2027, 3, 16), reason: ChildLeaveReason.family), isNull);
      final l = s.childLeaves.last;
      expect((l.from, l.to), (DateTime(2027, 3, 15), DateTime(2027, 3, 16)));
      // Friday to Monday keeps both school days.
      expect(s.askChildLeave(studentId: 'st-tashi', from: DateTime(2027, 3, 12), to: DateTime(2027, 3, 15), reason: ChildLeaveReason.family), isNull);
      expect((s.childLeaves.last.from, s.childLeaves.last.to), (DateTime(2027, 3, 12), DateTime(2027, 3, 15)));
    });
  });

  group('M7. the declined note', () {
    testWidgets('goes once a later request for the child is added', (tester) async {
      final s = await start(tester, pPema);
      s.askAddGuardian(studentId: 'st-karmay', relation: Relation.father, name: 'Ap Dorji', phone: '17998877', email: 'ap.dorji@gmail.com');
      s.officeAnswerGuardian(s.guardianRequests.last.id, add: false);
      push(shellContext(tester), const GuardiansScreen(studentId: 'st-karmay'));
      await tester.pumpAndSettle();
      expect(find.textContaining('did not add Ap Dorji'), findsOneWidget);
      s.askAddGuardian(studentId: 'st-karmay', relation: Relation.father, name: 'Dorji Wangdi', phone: '17112233', email: 'dorji.w@gmail.com');
      s.officeAnswerGuardian(s.guardianRequests.last.id, add: true);
      await tester.pumpAndSettle();
      expect(s.freeRelations('st-karmay'), isNotEmpty);
      expect(find.textContaining('did not add Ap Dorji'), findsNothing);
    });
  });

  group('M8. new report cards count in the child sheet', () {
    testWidgets('the sheet counts and names them', (tester) async {
      final s = await start(tester, pPema);
      final n = s.newReportCards('st-karmay');
      expect(n, greaterThan(0));
      expect(s.attentionFor('st-karmay').reports, n);
      s.goSection(HomeSection.parentFees);
      await tester.pumpAndSettle();
      showChildSheet(shellContext(tester));
      await tester.pumpAndSettle();
      expect(inKey('pick-st-karmay', find.textContaining('new report card')), findsOneWidget);
      expect(find.textContaining('new report cards'), findsWidgets);
    });
  });

  group('V1 and V2', () {
    testWidgets('V1: the picked child\'s avatar has a white ring on the tinted row', (tester) async {
      final s = await start(tester, pPema);
      s.goSection(HomeSection.parentFees);
      await tester.pumpAndSettle();
      showChildSheet(shellContext(tester));
      await tester.pumpAndSettle();
      final picked = pickedChild(s)!.id;
      final ring = tester.widget<Container>(find.byKey(ValueKey('child-avatar-ring-$picked')));
      final deco = ring.decoration! as BoxDecoration;
      expect(deco.color, Colors.white);
    });

    testWidgets('V2: a period says Take attendance until it is taken, then Attendance taken', (tester) async {
      final s = await start(tester, pRinzin);
      s.now = DateTime(2027, 3, 8, 9, 40);
      await goSection(tester, s, HomeSection.facilitatorToday);
      final slots = s.timetableForFacilitator(pRinzin, s.today);
      final p1 = slots.firstWhere((t) => t.period == 1);
      final p2 = slots.firstWhere((t) => t.period == 2);
      s.savePeriod(sectionId: p1.sectionId, period: 1, subject: 'Dzongkha', absentIds: const {}, leftIds: const {});
      await tester.pumpAndSettle();
      expect(inKey('period-${p1.sectionId}-1', find.textContaining('Attendance taken')), findsWidgets);
      expect(inKey('period-${p2.sectionId}-2', find.text('Take attendance')), findsOneWidget);
      expect(find.text('Head count'), findsNothing);
      expect(find.textContaining('Take period attendance'), findsOneWidget);
      expect(find.byType(TodayTab), findsOneWidget);
    });
  });

  group('M9. older child-tagged notices pick their child when tapped', () {
    testWidgets('discipline, diary update, sign the diary, report card ready, book overdue', (tester) async {
      final s = await start(tester, pPema);
      // Each sender, the child it is about, the section it should open.
      final senders = <(String, String, HomeSection, void Function())>[
        (
          'Discipline note: Tashi',
          'st-tashi',
          HomeSection.parentDiscipline,
          () {
            s.signIn(pDechen);
            s.recordDiscipline(studentId: 'st-tashi', date: s.today, category: 'Uniform', description: 'No tie.', action: 'Spoken to', severity: Severity.minor);
          },
        ),
        (
          'Diary update, ELC A',
          'st-tashi',
          HomeSection.parentWork,
          () {
            s.signIn(pDechen);
            s.setAfternoon(true);
            s.addDiaryEntry(sectionId: 'sec-ELC', subject: s.subjectsICanUse('sec-ELC').first, kind: DiaryKind.note, text: 'Bring a leaf.');
            s.setAfternoon(false);
          },
        ),
        (
          'Please sign the class diary',
          'st-tashi',
          HomeSection.parentWork,
          () {
            s.signIn(pDechen);
            s.remindUnsigned('sec-ELC', s.diaryDays('sec-ELC').first);
          },
        ),
        (
          'Report card ready',
          'st-karmay',
          HomeSection.parentResults,
          () {
            s.signIn(pTshewang);
            s.resultsApprovals.add(ResultsApproval(id: 'ra-x', sectionId: 'sec-III', termId: s.currentTerm.id, submittedById: pKarma, at: s.now));
            s.approveResults('ra-x');
          },
        ),
        (
          'Book overdue',
          'st-karmay',
          HomeSection.parentLibrary,
          () {
            s.signIn(pUgyen);
            s.loans.add(Loan(id: 'ln-x', accession: 'X1', borrowerId: 'st-karmay', borrowerIsStudent: true, out: DateTime(2027, 2, 1), due: DateTime(2027, 2, 15)));
            s.remindOverdue([s.loans.last]);
          },
        ),
      ];
      for (final (title, kid, section, send) in senders) {
        send();
        await switchTo(tester, s, pPema);
        pickChild(s, kid == 'st-tashi' ? 'st-karmay' : 'st-tashi');
        s.goSection(HomeSection.parentOverview);
        await tester.pumpAndSettle();
        await tapNotice(tester, title);
        expect(pickedChild(s)!.id, kid, reason: title);
        expect(sectionShown(section), findsOneWidget, reason: title);
        expect(inKey('child-switcher', find.text(s.student(kid).name)), findsOneWidget, reason: title);
      }
    });
  });

  testWidgets('every OPEN screenshot value opens without errors', (tester) async {
    for (final o in screenshotOpens) {
      final s = await start(tester);
      prepareScreenshot(s, o);
      await tester.pumpAndSettle();
      if (o.section != null) expect(find.byKey(ValueKey('section-${o.section!.name}'), skipOffstage: false), findsOneWidget, reason: o.open);
      openForScreenshot(s, o.open);
      await tester.pumpAndSettle(const Duration(seconds: 1));
      expect(tester.takeException(), isNull, reason: o.open);
      if (o.open == 'inbox') expect(s.shellTab, ShellTab.notifications);
      if (o.open == 'settings') expect(s.shellTab, ShellTab.settings);
      await tester.pumpWidget(const SizedBox());
    }
  });
}
