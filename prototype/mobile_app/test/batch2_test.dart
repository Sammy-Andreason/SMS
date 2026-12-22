import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:nps_app_prototype/core/format.dart';
import 'package:nps_app_prototype/core/models.dart';
import 'package:nps_app_prototype/core/sample_data.dart';
import 'package:nps_app_prototype/core/store.dart';
import 'package:nps_app_prototype/core/theme.dart';
import 'package:nps_app_prototype/core/widgets.dart';
import 'package:nps_app_prototype/features/auth/sign_in_screen.dart';
import 'package:nps_app_prototype/features/facilitator/attendance_tab.dart';
import 'package:nps_app_prototype/features/facilitator/facilitator_store.dart';
import 'package:nps_app_prototype/features/parent/child_leave_screens.dart';
import 'package:nps_app_prototype/features/parent/family_store.dart';
import 'package:nps_app_prototype/features/parent/guardian_screens.dart';
import 'package:nps_app_prototype/features/parent/more_screens.dart';
import 'package:nps_app_prototype/features/parent/parent_home.dart';
import 'package:nps_app_prototype/features/principal/principal_data.dart';
import 'package:nps_app_prototype/features/principal/today_tab.dart';
import 'package:nps_app_prototype/features/shell/inbox_screen.dart';
import 'package:nps_app_prototype/features/student/student_home.dart';
import 'package:nps_app_prototype/features/shell/sections.dart';
import 'package:nps_app_prototype/main.dart';

import 'nav.dart';

/// Batch 2: the principal's roll-call board, a parent asking leave for a
/// child, and a parent asking the school to add another parent.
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

Future<void> openPage(WidgetTester tester, Widget page) async {
  push(shellContext(tester), page);
  await tester.pumpAndSettle();
  expect(tester.takeException(), isNull);
}

bool enabled(WidgetTester tester, Finder f) => tester.widget<ButtonStyleButton>(f).onPressed != null;

Finder inRow(String key, String text) => find.descendant(of: find.byKey(ValueKey(key)), matching: find.text(text));

void main() {
  useGoogleFonts = false;

  group('B8. principal roll-call board', () {
    testWidgets('lists every class with its roll call state today', (tester) async {
      final s = await start(tester, pTshewang);
      await goSection(tester, s, HomeSection.principalToday);
      expect(find.byType(PrincipalTodayTab), findsOneWidget);
      await reveal(tester, find.byKey(const ValueKey('roll-call-board')));
      expect(inRow('board-sec-III', 'Not taken yet'), findsOneWidget);
      final v = s.rollCall('sec-V', s.todayKey)!;
      await reveal(tester, find.byKey(const ValueKey('board-sec-V')));
      expect(find.descendant(of: find.byKey(const ValueKey('board-sec-V')), matching: find.textContaining('${s.person(v.byId).name}, ${fmtTime(v.at)}')), findsOneWidget);
      for (final sec in s.sectionsHere()) {
        expect(find.byKey(ValueKey('board-${sec.id}')), findsOneWidget, reason: sec.label);
      }
      // Roll calls taken today are before the prototype's clock.
      for (final r in s.rollCalls.where((r) => r.day == s.todayKey)) {
        expect(r.at.isAfter(s.now), isFalse, reason: r.sectionId);
      }
    });

    testWidgets('reminds only the facilitators with no roll call, then waits', (tester) async {
      final s = await start(tester, pTshewang);
      await goSection(tester, s, HomeSection.principalToday);
      final remind = find.byKey(const ValueKey('remind-roll-call'));
      await reveal(tester, remind);
      expect(find.text('Remind 1 facilitator'), findsOneWidget);
      expect(enabled(tester, remind), isTrue);
      await tester.tap(remind);
      await tester.pumpAndSettle();
      final sent = s.notifications.where((n) => n.kind == 'attendance' && n.at == s.now).toList();
      expect(sent.map((n) => n.personId), [pKarma]);
      expect(sent.single.target!.section, HomeSection.facilitatorAttendance);
      await reveal(tester, find.textContaining('Reminded at ${fmtTime(s.now)}'));
      expect(find.textContaining('Reminded at ${fmtTime(s.now)}'), findsOneWidget);
      expect(enabled(tester, remind), isFalse);

      // Something changes: another class has no roll call. The button opens again for both.
      s.rollCalls.removeWhere((r) => r.sectionId == 'sec-V' && r.day == s.todayKey);
      s.commit();
      await tester.pumpAndSettle();
      expect(find.text('Remind 2 facilitators'), findsOneWidget);
      expect(enabled(tester, remind), isTrue);
    });

    testWidgets('a new day opens the button again', (tester) async {
      final s = await start(tester, pTshewang);
      s.remindRollCall();
      expect(s.rollCallRemindedForNow, isTrue);
      s.now = DateTime(2027, 3, 9, 8, 20);
      s.rollCalls.removeWhere((r) => r.day == s.todayKey);
      expect(s.rollCallRemindedForNow, isFalse);
    });

    testWidgets('the reminder opens Karma\'s roll call; once taken the board is all done', (tester) async {
      final s = await start(tester, pTshewang);
      s.remindRollCall();
      await switchTo(tester, s, pKarma);
      await tapNotice(tester, 'Roll call not taken yet');
      expect(sectionShown(HomeSection.facilitatorAttendance), findsOneWidget);
      expect(find.byType(AttendanceTab), findsOneWidget);
      expect(find.text('Roll call, III A'), findsOneWidget);
      await tapShown(tester, find.byKey(const ValueKey('save-roll-call')));
      await switchTo(tester, s, pTshewang);
      await goSection(tester, s, HomeSection.principalToday);
      await reveal(tester, find.byKey(const ValueKey('roll-call-board')));
      expect(find.textContaining('Roll call is taken in every class'), findsOneWidget);
      expect(find.byKey(const ValueKey('remind-roll-call')), findsNothing);
    });
  });

  group('B9. a parent asks leave for a child', () {
    testWidgets('Pema asks, Karma accepts, the child is pre-marked On leave and no absence alert goes out', (tester) async {
      final s = await start(tester, pPema);
      await openPage(tester, const AttendanceScreen(studentId: 'st-karmay'));
      await tapShown(tester, find.byKey(const ValueKey('ask-leave')));
      expect(find.byType(AskLeaveScreen), findsOneWidget);
      await tester.tap(find.text('Sick'));
      await tester.pumpAndSettle();
      await tester.enterText(find.descendant(of: find.byKey(const ValueKey('child-leave-note')), matching: find.byType(TextField)), 'Fever since last night');
      await tester.tap(find.byKey(const ValueKey('send-child-leave')));
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull);
      final leave = s.childLeaves.lastWhere((l) => l.studentId == 'st-karmay');
      expect(leave.status, ChildLeaveStatus.asked);
      expect(leave.from, s.today);
      expect(leave.reason, ChildLeaveReason.sick);
      expect(find.byType(AttendanceScreen), findsOneWidget);
      await reveal(tester, find.byKey(ValueKey('child-leave-${leave.id}')));
      expect(inRow('child-leave-${leave.id}', 'Asked'), findsOneWidget);
      final toFac = s.notifications.firstWhere((n) => n.personId == pKarma && n.kind == 'leave' && n.at == s.now);
      expect(toFac.target!.section, HomeSection.facilitatorAttendance);

      await switchTo(tester, s, pKarma);
      await tapNotice(tester, toFac.title);
      expect(find.byType(AttendanceTab), findsOneWidget);
      expect(find.text('Leave asked by parents'), findsOneWidget);
      await tapShown(tester, find.byKey(ValueKey('child-leave-${leave.id}-accept')));
      expect(leave.status, ChildLeaveStatus.accepted);
      await reveal(tester, find.byKey(const ValueKey('roll-st-karmay')));
      expect(inRow('roll-st-karmay', 'Leave'), findsOneWidget);
      await tapShown(tester, find.byKey(const ValueKey('save-roll-call')));
      expect(s.dayMark('st-karmay', s.todayKey), Mark.leave);
      expect(s.notifications.where((n) => n.kind == 'absence' && n.personId == pPema && n.at == s.now), isEmpty);

      await switchTo(tester, s, pPema);
      await tapNotice(tester, 'Leave accepted: Karma');
      expect(find.byType(AttendanceScreen), findsOneWidget);
      await reveal(tester, find.byKey(ValueKey('child-leave-${leave.id}')));
      expect(inRow('child-leave-${leave.id}', 'Accepted'), findsOneWidget);
    });

    testWidgets('the facilitator can still change a pre-marked child; Absent sends the alert', (tester) async {
      final s = await start(tester, pPema);
      expect(s.askChildLeave(studentId: 'st-karmay', from: s.today, to: s.today, reason: ChildLeaveReason.family), isNull);
      final leave = s.childLeaves.last;
      await switchTo(tester, s, pKarma);
      s.answerChildLeave(leave.id, accept: true);
      s.goSection(HomeSection.facilitatorAttendance);
      await tester.pumpAndSettle();
      final row = find.byKey(const ValueKey('roll-st-karmay'));
      await reveal(tester, row);
      expect(inRow('roll-st-karmay', 'Leave'), findsOneWidget);
      await tester.tap(row); // Leave -> Present
      await tester.pumpAndSettle();
      await tester.tap(row); // Present -> Absent
      await tester.pumpAndSettle();
      expect(inRow('roll-st-karmay', 'Absent'), findsOneWidget);
      await tapShown(tester, find.byKey(const ValueKey('save-roll-call')));
      expect(s.dayMark('st-karmay', s.todayKey), Mark.absent);
      expect(s.notifications.where((n) => n.kind == 'absence' && n.personId == pPema && n.at == s.now), isNotEmpty);
      // Saved, so the pre-mark does not come back.
      await tester.pumpAndSettle();
      expect(inRow('roll-st-karmay', 'Absent'), findsOneWidget);
    });

    testWidgets('changed back to Present, it stays Present', (tester) async {
      final s = await start(tester, pPema);
      s.askChildLeave(studentId: 'st-karmay', from: s.today, to: s.today, reason: ChildLeaveReason.sick);
      await switchTo(tester, s, pKarma);
      s.answerChildLeave(s.childLeaves.last.id, accept: true);
      s.goSection(HomeSection.facilitatorAttendance);
      await tester.pumpAndSettle();
      await tapShown(tester, find.byKey(const ValueKey('roll-st-karmay')));
      await tapShown(tester, find.byKey(const ValueKey('save-roll-call')));
      expect(s.dayMark('st-karmay', s.todayKey), Mark.present);
      expect(inRow('roll-st-karmay', 'Present'), findsOneWidget);
    });

    testWidgets('accepting while roll call has unsaved changes still pre-marks the child', (tester) async {
      final s = await start(tester, pPema);
      s.askChildLeave(studentId: 'st-karmay', from: s.today, to: s.today, reason: ChildLeaveReason.sick);
      final leave = s.childLeaves.last;
      await switchTo(tester, s, pKarma);
      s.goSection(HomeSection.facilitatorAttendance);
      await tester.pumpAndSettle();
      final other = s.studentsIn('sec-III').firstWhere((x) => x.id != 'st-karmay');
      await tapShown(tester, find.byKey(ValueKey('roll-${other.id}')));
      await tapShown(tester, find.byKey(ValueKey('child-leave-${leave.id}-accept')));
      await reveal(tester, find.byKey(const ValueKey('roll-st-karmay')));
      expect(inRow('roll-st-karmay', 'Leave'), findsOneWidget);
      expect(inRow('roll-${other.id}', 'Absent'), findsOneWidget);
    });

    testWidgets('a declined request reads Declined and the parent is told', (tester) async {
      final s = await start(tester, pPema);
      s.askChildLeave(studentId: 'st-karmay', from: s.today.add(const Duration(days: 1)), to: s.today.add(const Duration(days: 2)), reason: ChildLeaveReason.other, note: 'Trip to Bumthang');
      final leave = s.childLeaves.last;
      await switchTo(tester, s, pKarma);
      s.goSection(HomeSection.facilitatorAttendance);
      await tester.pumpAndSettle();
      await tapShown(tester, find.byKey(ValueKey('child-leave-${leave.id}-decline')));
      expect(leave.status, ChildLeaveStatus.declined);
      await switchTo(tester, s, pPema);
      await tapNotice(tester, 'Leave declined: Karma');
      expect(find.byType(AttendanceScreen), findsOneWidget);
      await reveal(tester, find.byKey(ValueKey('child-leave-${leave.id}')));
      expect(inRow('child-leave-${leave.id}', 'Declined'), findsOneWidget);
    });

    testWidgets('the date picker opens on the prototype\'s today', (tester) async {
      final s = await start(tester, pPema);
      await openPage(tester, const AskLeaveScreen(studentId: 'st-karmay'));
      await tester.tap(find.byKey(const ValueKey('child-leave-to')));
      await tester.pumpAndSettle();
      expect(find.byType(DatePickerDialog), findsOneWidget);
      await tester.tap(find.text('OK'));
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull);
      expect(find.descendant(of: find.byKey(const ValueKey('child-leave-to')), matching: find.text(fmtDay(s.today))), findsOneWidget);
    });

    testWidgets('the form checks dates and the note', (tester) async {
      final s = await start(tester, pPema);
      final y = s.today.subtract(const Duration(days: 1));
      expect(s.askChildLeave(studentId: 'st-karmay', from: y, to: s.today, reason: ChildLeaveReason.sick), isNotNull);
      expect(s.askChildLeave(studentId: 'st-karmay', from: s.today.add(const Duration(days: 2)), to: s.today, reason: ChildLeaveReason.sick), isNotNull);
      expect(s.askChildLeave(studentId: 'st-karmay', from: s.today, to: s.today, reason: ChildLeaveReason.other), isNotNull);
      expect(s.askChildLeave(studentId: 'st-karmay', from: s.today, to: s.today, reason: ChildLeaveReason.sick), isNull);
      expect(
        s.askChildLeave(studentId: 'st-karmay', from: s.today, to: s.today, reason: ChildLeaveReason.sick),
        isNotNull,
        reason: 'already asked for these days',
      );
      s.setOnline(false);
      expect(s.askChildLeave(studentId: 'st-tashi', from: s.today, to: s.today, reason: ChildLeaveReason.sick), isNotNull);
    });

    testWidgets('a roll call already saved today is not changed by accepting', (tester) async {
      final s = await start(tester, pPema);
      s.askChildLeave(studentId: 'st-tashi', from: s.today, to: s.today, reason: ChildLeaveReason.sick);
      expect(s.rollCall('sec-ELC', s.todayKey), isNotNull);
      await switchTo(tester, s, pDechen);
      s.answerChildLeave(s.childLeaves.last.id, accept: true);
      expect(s.dayMark('st-tashi', s.todayKey), Mark.present);
    });

    testWidgets('the sample request from Chimi\'s family waits on Karma\'s roll call screen', (tester) async {
      final s = await start(tester, pKarma);
      s.goSection(HomeSection.facilitatorAttendance);
      await tester.pumpAndSettle();
      final asked = s.leaveAskedFor('sec-III');
      expect(asked.map((l) => l.studentId), contains('st-chimi'));
      await reveal(tester, find.byKey(ValueKey('child-leave-${asked.first.id}-accept')));
      expect(find.textContaining('Chimi Yangzom'), findsWidgets);
    });

    testWidgets('Tandin sees the leave her parent asked for, and is told the answer', (tester) async {
      final s = await start(tester);
      final parent = s.student('st-tandin').guardianIds.first;
      s.signIn(parent);
      expect(s.askChildLeave(studentId: 'st-tandin', from: s.today.add(const Duration(days: 1)), to: s.today.add(const Duration(days: 1)), reason: ChildLeaveReason.family), isNull);
      s.signIn(pUgyen);
      s.answerChildLeave(s.childLeaves.last.id, accept: true);
      await switchTo(tester, s, pTandin);
      await goSection(tester, s, HomeSection.studentToday);
      expect(find.byType(StudentHomeTab), findsOneWidget);
      await reveal(tester, find.byKey(ValueKey('child-leave-${s.childLeaves.last.id}')));
      expect(inRow('child-leave-${s.childLeaves.last.id}', 'Accepted'), findsOneWidget);
      await tapNotice(tester, 'Leave accepted');
      expect(find.byType(StudentHomeTab), findsOneWidget);
    });
  });

  group('B10. ask the school to add a parent', () {
    testWidgets('Pema asks for Tashi\'s father; the office adds him; he can sign in', (tester) async {
      final s = await start(tester, pPema);
      await openPage(tester, const ChildScreen(studentId: 'st-tashi'));
      await tapShown(tester, find.byKey(const ValueKey('parents-guardians')));
      expect(find.byType(GuardiansScreen), findsOneWidget);
      expect(find.text('Mother'), findsWidgets);
      await tapShown(tester, find.byKey(const ValueKey('ask-add-parent')));
      expect(find.byType(AskGuardianScreen), findsOneWidget);
      // Only free places are offered: Father and Guardian.
      expect(s.freeRelations('st-tashi'), [Relation.father, Relation.guardian]);
      Future<void> type(String key, String v) => tester.enterText(find.descendant(of: find.byKey(ValueKey(key)), matching: find.byType(TextField)), v);
      await type('guardian-name', 'Sonam Dorji');
      await type('guardian-phone', '17554433');
      await type('guardian-email', 'sonam.dorji@gmail.com');
      await tester.pumpAndSettle();
      await tapShown(tester, find.byKey(const ValueKey('send-guardian-request')));
      expect(tester.takeException(), isNull);
      final req = s.guardianRequests.last;
      expect(req.relation, Relation.father);
      expect(req.status, GuardianRequestStatus.waiting);
      expect(find.byType(GuardiansScreen), findsOneWidget);
      expect(find.text('Asked on ${fmtDay(s.now)}, waiting for the school'), findsOneWidget);
      expect(find.byKey(const ValueKey('ask-add-parent')), findsNothing);

      // The office adds him in the prototype controls.
      tester.state<NavigatorState>(find.byType(Navigator).first).popUntil((r) => r.isFirst);
      s.signOut();
      await tester.pumpAndSettle();
      await tester.tap(find.text('Controls'));
      await tester.pumpAndSettle();
      await tapShown(tester, find.byKey(ValueKey('office-guardian-${req.id}-add')));
      expect(req.status, GuardianRequestStatus.added);
      final dad = s.person(req.personId!);
      expect(s.student('st-tashi').guardianIds, contains(dad.id));
      expect(s.student('st-tashi').relations[dad.id], Relation.father);
      Navigator.of(tester.element(find.byType(SignInScreen))).pop();
      await tester.pumpAndSettle();

      // He shows on the sign-in list, and signs in with his email.
      await reveal(tester, find.text('Sonam Dorji'));
      await tester.scrollUntilVisible(find.byType(TextField), -200, scrollable: pageList);
      await tester.enterText(find.byType(TextField).first, 'sonam.dorji@gmail.com');
      await tapShown(tester, find.text('Sign in').last);
      await tester.pumpAndSettle();
      expect(s.meId, dad.id);
      expect(s.myChildren.map((k) => k.id), ['st-tashi']);
      for (final x in HomeSection.values.where((x) => x.role == Role.parent)) {
        await goSection(tester, s, x);
        expect(tester.takeException(), isNull, reason: x.name);
      }
      await tapNotice(tester, 'Welcome to Nazhoen Pelri School');
      expect(find.byType(ParentHomeTab), findsOneWidget);
      expect(sectionShown(HomeSection.parentOverview), findsOneWidget);

      await switchTo(tester, s, pPema);
      await tapNotice(tester, 'Sonam Dorji is added');
      expect(find.byType(GuardiansScreen), findsOneWidget);
      expect(find.text('Sonam Dorji'), findsOneWidget);
    });

    testWidgets('a declined request is told, and the button comes back', (tester) async {
      final s = await start(tester, pPema);
      expect(s.askAddGuardian(studentId: 'st-karmay', relation: Relation.guardian, name: 'Ap Dorji', phone: '17998877', email: 'ap.dorji@gmail.com'), isNull);
      final req = s.guardianRequests.last;
      s.officeAnswerGuardian(req.id, add: false);
      expect(req.status, GuardianRequestStatus.declined);
      await tapNotice(tester, 'Parent not added');
      expect(find.byType(GuardiansScreen), findsOneWidget);
      expect(find.byKey(const ValueKey('ask-add-parent')), findsOneWidget);
    });

    testWidgets('with all three places used, the screen explains instead of the button', (tester) async {
      final s = await start(tester, pPema);
      s.askAddGuardian(studentId: 'st-karmay', relation: Relation.father, name: 'Dorji Wangdi', phone: '17112233', email: 'dorji.w@gmail.com');
      s.officeAnswerGuardian(s.guardianRequests.last.id, add: true);
      expect(s.freeRelations('st-karmay'), [Relation.guardian]);
      s.askAddGuardian(studentId: 'st-karmay', relation: Relation.guardian, name: 'Aum Lhamo', phone: '17445566', email: 'aum.lhamo@gmail.com');
      s.officeAnswerGuardian(s.guardianRequests.last.id, add: true);
      expect(s.freeRelations('st-karmay'), isEmpty);
      await tester.pumpAndSettle();
      await openPage(tester, const GuardiansScreen(studentId: 'st-karmay'));
      expect(find.byKey(const ValueKey('ask-add-parent')), findsNothing);
      expect(find.textContaining('All three places'), findsOneWidget);
    });

    testWidgets('the request is checked: email, phone, places taken, people already linked', (tester) async {
      final s = await start(tester, pPema);
      String? ask(Relation r, String phone, String email) => s.askAddGuardian(studentId: 'st-tashi', relation: r, name: 'Someone', phone: phone, email: email);
      expect(ask(Relation.father, '17554433', ''), isNotNull);
      expect(ask(Relation.father, '1234', 'x@gmail.com'), isNotNull);
      expect(ask(Relation.mother, '17554433', 'x@gmail.com'), isNotNull, reason: 'the mother place is taken');
      expect(ask(Relation.father, '17612209', 'pema.choki@gmail.com'), isNotNull, reason: 'Pema is already linked');
      // Someone the school already has (Karma Tenzin) is linked, not copied.
      expect(ask(Relation.father, '77129034', 'karma.t@nps.example'), isNull);
      expect(ask(Relation.guardian, '17000001', 'a@gmail.com'), isNotNull, reason: 'one request at a time');
      final count = s.people.length;
      s.officeAnswerGuardian(s.guardianRequests.last.id, add: true);
      expect(s.people.length, count);
      expect(s.childrenOf(pKarma).map((k) => k.id), contains('st-tashi'));
    });

    testWidgets('someone the school has by phone only is never given the asked email', (tester) async {
      final s = await start(tester, pPema);
      expect(s.person('p-kinley').email, isNull);
      expect(s.askAddGuardian(studentId: 'st-tashi', relation: Relation.guardian, name: 'Kinley Wangchuk', phone: '77302245', email: 'kinley.w@gmail.com'), isNull);
      final req = s.guardianRequests.last;
      expect(s.guardianMatch(req).note, contains('This phone belongs to Kinley Wangchuk'));
      expect(s.officeAnswerGuardian(req.id, add: true), isNotNull);
      expect(req.status, GuardianRequestStatus.waiting);
      expect(s.person('p-kinley').email, isNull);
      expect(s.findByContact('kinley.w@gmail.com'), isNull);
      expect(s.student('st-tashi').guardianIds, isNot(contains('p-kinley')));
      expect(s.notifications.where((n) => n.personId == pPema && n.kind == 'family'), isEmpty);
    });

    testWidgets('Home has a Parents and guardians button, and the child page links to it too', (tester) async {
      final s = await start(tester, pPema);
      await tapShown(tester, find.byKey(const ValueKey('home-parentGuardians')));
      expect(find.byType(GuardiansScreen), findsOneWidget);
      expect(sectionShown(HomeSection.parentGuardians), findsOneWidget);
      popToShell(tester);
      await tester.pumpAndSettle();
      await openPage(tester, ChildScreen(studentId: s.myChildren.first.id));
      await tapShown(tester, find.byKey(const ValueKey('parents-guardians')));
      expect(find.byType(GuardiansScreen), findsOneWidget);
    });
  });

  testWidgets('every new notice points at a role its person holds, and a section on their Home', (tester) async {
    final s = await start(tester, pTshewang);
    s.remindRollCall();
    s.signIn(pPema);
    s.askChildLeave(studentId: 'st-karmay', from: s.today, to: s.today, reason: ChildLeaveReason.sick);
    s.askChildLeave(studentId: 'st-tashi', from: s.today, to: s.today, reason: ChildLeaveReason.sick);
    s.askAddGuardian(studentId: 'st-tashi', relation: Relation.father, name: 'Sonam Dorji', phone: '17554433', email: 'sonam.dorji@gmail.com');
    s.askAddGuardian(studentId: 'st-karmay', relation: Relation.father, name: 'Dorji Wangdi', phone: '17112233', email: 'dorji.w@gmail.com');
    final tandinParent = s.student('st-tandin').guardianIds.first;
    s.signIn(tandinParent);
    s.askChildLeave(studentId: 'st-tandin', from: s.today, to: s.today, reason: ChildLeaveReason.sick);
    s.signIn(pKarma);
    s.answerChildLeave(s.childLeaves.firstWhere((l) => l.studentId == 'st-karmay').id, accept: true);
    s.signIn(pDechen);
    s.answerChildLeave(s.childLeaves.firstWhere((l) => l.studentId == 'st-tashi').id, accept: false);
    s.signIn(pUgyen);
    s.answerChildLeave(s.childLeaves.firstWhere((l) => l.studentId == 'st-tandin').id, accept: true);
    s.officeAnswerGuardian(s.guardianRequests.firstWhere((r) => r.studentId == 'st-tashi').id, add: true);
    s.officeAnswerGuardian(s.guardianRequests.firstWhere((r) => r.studentId == 'st-karmay').id, add: false);
    final kinds = s.notifications.map((n) => n.kind).toSet();
    expect(kinds, containsAll(['attendance', 'leave', 'family']));
    // The section each new notice should open, per role.
    const expected = <String, Map<Role, HomeSection>>{
      'Roll call not taken yet': {Role.facilitator: HomeSection.facilitatorAttendance},
      'Leave asked for': {Role.facilitator: HomeSection.facilitatorAttendance},
      'Leave accepted:': {Role.parent: HomeSection.parentAttendance},
      'Leave declined:': {Role.parent: HomeSection.parentAttendance},
      'Leave accepted': {Role.student: HomeSection.studentToday},
      'is added': {Role.parent: HomeSection.parentGuardians},
      'Welcome to': {Role.parent: HomeSection.parentOverview},
      'Parent not added': {Role.parent: HomeSection.parentGuardians},
    };
    final seen = <String>{};
    for (final n in s.notifications) {
      final t = n.target;
      if (t == null) continue;
      expect(s.rolesAt(n.personId, n.schoolId), contains(t.role), reason: '${n.personId}: ${n.title}');
      expect(homeGroups(s, n.personId).expand((g) => g.$2), contains(homeButtonOf(t.section)), reason: '${n.personId}: ${n.title}');
      final key = expected.keys.where((k) => n.title.contains(k) && expected[k]!.containsKey(t.role)).firstOrNull;
      if (key == null) continue;
      expect((t.section, t.screen), (expected[key]![t.role], null), reason: '${t.role.name}: ${n.title}');
      seen.add(key);
    }
    expect(seen, expected.keys.toSet(), reason: 'every action above sent its notice');
  });

  testWidgets('the new screens open for every parent child, each about that child', (tester) async {
    final s = await start(tester, pPema);
    for (final k in s.myChildren) {
      final pages = <(Widget, String)>[
        (AttendanceScreen(studentId: k.id), 'Attendance'),
        (AskLeaveScreen(studentId: k.id), 'Ask for leave'),
        (GuardiansScreen(studentId: k.id), 'Parents and guardians'),
        (AskGuardianScreen(studentId: k.id), 'Add a parent'),
      ];
      for (final (page, title) in pages) {
        await openPage(tester, page);
        expect(find.text(title), findsWidgets, reason: '$title ${k.id}');
        expect(
          find.descendant(of: find.byWidget(page), matching: find.textContaining(k.name)),
          findsWidgets,
          reason: '$title names ${k.name}',
        );
        Navigator.of(tester.element(find.byWidget(page))).pop();
        await tester.pumpAndSettle();
      }
    }
    // Leave asked by a parent shows in the class's roll call, for whoever takes it.
    expect(s.leaveAskedFor('sec-III').map((l) => l.studentId), isNot(contains('st-karmay')));
    s.askChildLeave(studentId: 'st-karmay', from: s.today, to: s.today, reason: ChildLeaveReason.sick);
    expect(s.leaveAskedFor('sec-III').map((l) => l.studentId), contains('st-karmay'));
  });
}
