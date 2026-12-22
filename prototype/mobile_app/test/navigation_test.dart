import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:nps_app_prototype/core/models.dart';
import 'package:nps_app_prototype/core/sample_data.dart';
import 'package:nps_app_prototype/core/store.dart';
import 'package:nps_app_prototype/core/theme.dart';
import 'package:nps_app_prototype/features/auth/sign_in_screen.dart';
import 'package:nps_app_prototype/features/facilitator/facilitator_store.dart';
import 'package:nps_app_prototype/features/parent/admissions_screens.dart';
import 'package:nps_app_prototype/features/parent/family_store.dart';
import 'package:nps_app_prototype/features/librarian/library_data.dart';
import 'package:nps_app_prototype/features/principal/principal_data.dart';
import 'package:nps_app_prototype/features/shell/inbox_screen.dart';
import 'package:nps_app_prototype/features/shell/sections.dart';
import 'package:nps_app_prototype/features/shell/settings_tab.dart';
import 'package:nps_app_prototype/main.dart';

import 'nav.dart';

/// The three-tab shell: Home buttons grouped by role, Notifications, and
/// Settings; notices open sections by key.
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
  popToShell(tester);
  s.signIn(personId);
  await tester.pumpAndSettle();
}

Finder get pageList => find.byWidgetPredicate((w) => w is Scrollable && w.axisDirection == AxisDirection.down).last;

Future<void> reveal(WidgetTester tester, Finder f) async {
  if (f.evaluate().isEmpty) await tester.scrollUntilVisible(f, 200, scrollable: pageList);
  await tester.ensureVisible(f);
  await tester.pumpAndSettle();
}

const personas = [pPema, pKarma, pTshewang, pTandin, pUgyen, pNamgay, pDechen, pRinzin];

const parent = [
  'parentOverview',
  'parentFees',
  'parentWork',
  'parentResults',
  'parentAttendance',
  'parentTimetable',
  'parentLibrary',
  'parentPrograms',
  'parentGuardians',
  'parentDiscipline',
  'parentAdmissions',
];
const facilitator = ['facilitatorToday', 'facilitatorAttendance', 'facilitatorDiary', 'facilitatorMarks', 'facilitatorDiscipline'];
const me = ['staffCheckIn', 'staffLeave', 'staffPayslips', 'staffAppraisal', 'staffLibrary'];

/// Each persona's Home: group headings in order, each with its buttons.
const homes = <String, List<(String, List<String>)>>{
  pPema: [('My children', parent)],
  pKarma: [('My classes', facilitator), ('Me', me)],
  pTshewang: [
    ('School', ['principalToday', 'principalApprovals', 'principalReports']),
    ('Me', me),
  ],
  pTandin: [
    ('My school day', ['studentToday', 'studentWork', 'studentTimetable', 'studentResults', 'studentLibrary', 'studentDiscipline']),
  ],
  pUgyen: [
    ('My classes', facilitator),
    ('Library', ['librarianScan', 'librarianOverdue', 'librarianBooks']),
    ('Me', me),
  ],
  pNamgay: [('Me', me)],
  pDechen: [('My classes', facilitator), ('My child', parent), ('Me', me)],
  pRinzin: [('My classes', facilitator), ('Me', me)],
};

/// The counts the old bottom tabs showed for the seeded data (read off the
/// tab bar before the redesign). Every other button shows none.
const oldBadges = <String, Map<String, int>>{
  pPema: {'parentFees': 2, 'parentWork': 6, 'parentResults': 1},
  pKarma: {'facilitatorAttendance': 1, 'facilitatorDiary': 7},
  pDechen: {'parentWork': 1, 'parentResults': 1},
  pTshewang: {'principalApprovals': 6},
  pUgyen: {'librarianOverdue': 4},
};

void main() {
  useGoogleFonts = false;

  testWidgets('every person has exactly three bottom tabs, and Notifications counts the unread', (tester) async {
    final s = await start(tester);
    for (final id in personas) {
      await switchTo(tester, s, id);
      final bar = find.byType(NavigationBar);
      expect(
        find.descendant(of: bar, matching: find.byType(NavigationDestination)),
        findsNWidgets(3),
        reason: id,
      );
      for (final label in ['Home', 'Notifications', 'Settings']) {
        expect(
          find.descendant(of: bar, matching: find.text(label)),
          findsOneWidget,
          reason: '$id $label',
        );
      }
      final unread = s.unreadCount;
      final badge = tester.widget<Badge>(find.descendant(of: bar, matching: find.byType(Badge)).first);
      expect(badge.isLabelVisible, unread > 0, reason: id);
      if (unread > 0) {
        expect(
          find.descendant(of: bar, matching: find.text('$unread')),
          findsOneWidget,
          reason: id,
        );
      }
      // No role chips: one Home for every role.
      expect(find.byType(ChoiceChip), findsNothing, reason: id);
    }
  });

  testWidgets('Home is a greeting and the buttons, one heading per role group, in order', (tester) async {
    final s = await start(tester);
    for (final id in personas) {
      await switchTo(tester, s, id);
      expect(find.textContaining('Good morning, '), findsOneWidget, reason: id);
      final expected = homes[id]!;
      final groups = homeGroups(s, id);
      expect([for (final (r, _) in groups) groupHeading(s, r, id)], [for (final (h, _) in expected) h], reason: id);
      expect([for (final (_, xs) in groups) xs.map((x) => x.name).toList()], [for (final (_, b) in expected) b], reason: id);
      double? lastY;
      for (final (r, xs) in groups) {
        final heading = find.byKey(ValueKey('home-group-${r.name}'));
        await reveal(tester, heading);
        expect(tester.widget<Text>(heading).data, groupHeading(s, r, id));
        final y = tester.getTopLeft(heading, warnIfMissed: false).dy + (pageList.evaluate().isEmpty ? 0 : tester.state<ScrollableState>(pageList).position.pixels);
        if (lastY != null) expect(y, greaterThan(lastY), reason: '$id groups in order');
        lastY = y;
        for (final x in xs) {
          expect(find.byKey(ValueKey('home-${x.name}'), skipOffstage: false), findsOneWidget, reason: '$id ${x.name}');
        }
      }
      // Buttons only: no summary cards or attention lists on Home.
      expect(find.text('Needs your attention'), findsNothing);
    }
  });

  testWidgets('Home buttons count what the old tabs counted', (tester) async {
    final s = await start(tester);
    for (final id in personas) {
      await switchTo(tester, s, id);
      for (final (_, xs) in homeGroups(s, id)) {
        for (final x in xs) {
          final want = oldBadges[id]?[x.name] ?? 0;
          final badge = tester.widget<Badge>(find.byKey(ValueKey('home-badge-${x.name}'), skipOffstage: false));
          expect(badge.isLabelVisible, want > 0, reason: '$id ${x.name}');
          if (want > 0) expect((badge.label as Text).data, '$want', reason: '$id ${x.name}');
        }
      }
    }
  });

  testWidgets('a Home button opens its section full screen, with a back button and its stage', (tester) async {
    final s = await start(tester, pKarma);
    await reveal(tester, find.byKey(const ValueKey('home-facilitatorAttendance')));
    await tester.tap(find.byKey(const ValueKey('home-facilitatorAttendance')));
    await tester.pumpAndSettle();
    expect(sectionShown(HomeSection.facilitatorAttendance), findsOneWidget);
    expect(find.byType(BackButton), findsOneWidget);
    expect(find.text('S2'), findsOneWidget);
    expect(find.byType(NavigationBar), findsNothing);
    await tester.tap(find.byType(BackButton));
    await tester.pumpAndSettle();
    expect(find.byType(NavigationBar), findsOneWidget);
    expect(s.shellTab, ShellTab.home);
  });

  testWidgets('two Class diary buttons on one Home: the titles say whose', (tester) async {
    final s = await start(tester, pDechen);
    await goSection(tester, s, HomeSection.facilitatorWork);
    final classes = s.myTeachingSections.map((c) => c.label).join(', ');
    expect(s.myTeachingSections.length, greaterThan(2));
    expect(find.text('Class diary: my classes'), findsOneWidget, reason: classes);
    final child = s.myChildren.single.name;
    await goSection(tester, s, HomeSection.parentWork);
    expect(find.text('Class diary: $child'), findsOneWidget);
    await goSection(tester, s, HomeSection.parentAttendance);
    expect(find.text('Attendance: $child'), findsOneWidget);
    // A label only one group has keeps its plain title.
    await goSection(tester, s, HomeSection.parentFees);
    expect(find.text('Fees'), findsOneWidget);
    // Pema has one Class diary: plain title.
    await switchTo(tester, s, pPema);
    await goSection(tester, s, HomeSection.parentWork);
    expect(find.text('Class diary'), findsWidgets);
    expect(find.textContaining('Class diary: '), findsNothing);
  });

  testWidgets('a parent of two keeps the child pill on every child section, and the pick is shared', (tester) async {
    final s = await start(tester, pPema);
    for (final x in [
      HomeSection.parentFees,
      HomeSection.parentWork,
      HomeSection.parentResults,
      HomeSection.parentAttendance,
      HomeSection.parentTimetable,
      HomeSection.parentLibrary,
      HomeSection.parentPrograms,
      HomeSection.parentGuardians,
      HomeSection.parentDiscipline,
    ]) {
      await goSection(tester, s, x);
      expect(find.byKey(const ValueKey('child-switcher')), findsOneWidget, reason: x.name);
    }
    // Admissions is for the family, not one child.
    await goSection(tester, s, HomeSection.parentAdmissions);
    expect(find.byType(AdmissionsScreen), findsOneWidget);
    expect(find.byKey(const ValueKey('child-switcher')), findsNothing);

    await goSection(tester, s, HomeSection.parentAttendance);
    await tester.tap(find.byKey(const ValueKey('child-switcher')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('pick-st-tashi')));
    await tester.pumpAndSettle();
    expect(find.descendant(of: find.byKey(const ValueKey('child-switcher')), matching: find.text('Tashi Dema')), findsOneWidget);
    expect(find.textContaining('Tashi Dema · ELC A'), findsOneWidget, reason: 'the page shows the picked child');
    await tester.tap(find.byType(BackButton));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('home-parentFees')));
    await tester.pumpAndSettle();
    expect(find.descendant(of: find.byKey(const ValueKey('child-switcher')), matching: find.text('Tashi Dema')), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('Settings: profile, children, classes, notice choices, prototype controls and sign out', (tester) async {
    final s = await start(tester, pDechen);
    await tapShellTab(tester, 'Settings');
    expect(find.byType(SettingsTab), findsOneWidget);
    expect(find.descendant(of: find.byKey(const ValueKey('settings-profile')), matching: find.text('Dechen Wangmo')), findsOneWidget);
    expect(find.text('dechen.w@nps.example'), findsOneWidget);
    expect(find.textContaining('Parent, Facilitator, Staff'), findsOneWidget);
    await reveal(tester, find.byKey(ValueKey('settings-child-${s.myChildren.single.id}')));
    for (final c in s.myTeachingSections) {
      await reveal(tester, find.byKey(ValueKey('settings-class-${c.id}')));
    }
    await reveal(tester, find.byKey(const ValueKey('my-library-books')));
    final toggle = find.byKey(const ValueKey('notify-Library'));
    await reveal(tester, toggle);
    expect(tester.widget<Switch>(toggle).value, isTrue);
    await tester.tap(toggle);
    await tester.pumpAndSettle();
    expect(tester.widget<Switch>(toggle).value, isFalse);

    final controls = find.byKey(const ValueKey('settings-prototype-controls'));
    await reveal(tester, controls);
    for (final t in ['Afternoon (16:10)', 'Phone is online', 'Accounts office (website)']) {
      expect(
        find.descendant(of: controls, matching: find.text(t)),
        findsOneWidget,
        reason: t,
      );
    }
    await tester.tap(find.descendant(of: controls, matching: find.text('Afternoon (16:10)')));
    await tester.pumpAndSettle();
    expect(s.isAfternoon, isTrue);
    await reveal(tester, find.descendant(of: controls, matching: find.text('Reset sample data')));

    await reveal(tester, find.byKey(const ValueKey('sign-out')));
    await tester.tap(find.byKey(const ValueKey('sign-out')));
    await tester.pumpAndSettle();
    expect(s.meId, isNull);
    expect(find.byType(SignInScreen), findsOneWidget);
    // The controls are still on the sign-in screen.
    expect(find.text('Controls'), findsOneWidget);
  });

  testWidgets('a parent opens a child from Settings', (tester) async {
    await start(tester, pPema);
    await tapShellTab(tester, 'Settings');
    for (final id in ['st-karmay', 'st-tashi']) {
      expect(find.byKey(ValueKey('settings-child-$id')), findsOneWidget);
    }
    await tester.tap(find.byKey(const ValueKey('settings-child-st-tashi')));
    await tester.pumpAndSettle();
    expect(find.text('Tashi Dema'), findsWidgets);
    expect(find.text('Class facilitator'), findsOneWidget);
  });

  testWidgets('every notice kind opens its section, and its screen, on the right child', (tester) async {
    final s = await start(tester, pKarma);
    // One of every kind of notice, sent the way the screens send them.
    s.signIn(pTshewang);
    s.remindRollCall();
    s.signIn(pKarma);
    s.saveRollCall('sec-III', {'st-karmay': RollMark(Mark.absent)});
    s.saveRollCall('sec-VII', {'st-tandin': RollMark(Mark.absent)});
    s.createAssignment(
      Assignment(
        id: 'a-n',
        sectionId: 'sec-VII',
        subject: 'Mathematics',
        facilitatorId: pKarma,
        title: 'N',
        instructions: 'N',
        due: DateTime(2027, 3, 12, 9),
        handIn: HandIn.tick,
        setAt: s.now,
        maxMark: 5,
      ),
    );
    s.markWork('a-n', 'st-tandin', mark: 4);
    s.remindOverdue(s.overdueLoans);
    s.officeMoveApplication('ap-2', AppStatus.approved);
    s.officeAnswerRequest('pq-1', RequestStatus.approved);
    s.recordDiscipline(studentId: 'st-tandin', date: s.today, category: 'Uniform', description: 'x', action: 'Spoken to', severity: Severity.serious);
    s.signIn(pPema);
    s.askChildLeave(studentId: 'st-karmay', from: s.today, to: s.today, reason: ChildLeaveReason.sick);
    s.askAddGuardian(studentId: 'st-tashi', relation: Relation.father, name: 'Sonam Dorji', phone: '17554433', email: 'sonam.dorji@gmail.com');
    expect(s.sendPaymentProof(studentId: 'st-karmay', amount: 800, journalNo: '55501299', paidOn: s.today), isNull);
    s.officeConfirmClaim(s.claims.last.id);
    s.officeAnswerGuardian(s.guardianRequests.last.id, add: true);
    s.signIn(pKarma);
    s.answerChildLeave(s.childLeaves.firstWhere((l) => l.studentId == 'st-karmay').id, accept: true);
    s.signIn(pTshewang);
    s.approveResults(s.resultsApprovals.firstWhere((r) => !r.approved).id);
    await tester.pumpAndSettle();

    final kinds = <String>{};
    final byPerson = <String, List<AppNotification>>{};
    for (final n in s.notifications.where((n) => n.target != null)) {
      byPerson.putIfAbsent(n.personId, () => []).add(n);
    }
    for (final MapEntry(key: id, value: list) in byPerson.entries) {
      // One notice per kind and target is enough for each person.
      final seen = <String>{};
      for (final n in list) {
        final t = n.target!;
        if (!seen.add('${n.kind}|${t.section}|${t.screen}|${n.studentId}')) continue;
        expect(s.rolesAt(id, n.schoolId), contains(t.role), reason: '$id: ${n.title}');
        await switchTo(tester, s, id);
        await tapShellTab(tester, 'Notifications');
        expect(find.byType(InboxTab), findsOneWidget);
        final card = find.byKey(ValueKey('notif-${n.id}'));
        await reveal(tester, card);
        await tester.tap(card);
        await tester.pumpAndSettle();
        expect(tester.takeException(), isNull, reason: n.title);
        expect(sectionShown(t.section).hitTestable(), t.screen == null ? findsOneWidget : findsNothing, reason: '$id: ${n.title}');
        if (t.screen == NotifScreen.application) {
          expect(find.byType(ApplicationScreen), findsOneWidget, reason: n.title);
          expect(sectionShown(t.section), findsNothing);
          expect(find.byKey(ValueKey('section-${t.section.name}'), skipOffstage: false), findsOneWidget, reason: 'the section is under it');
        }
        if (s.myChildren.any((k) => k.id == n.studentId)) expect(pickedChild(s)!.id, n.studentId, reason: n.title);
        kinds.add(n.kind);
      }
    }
    expect(kinds, containsAll(<String>['absence', 'attendance', 'family', 'fee', 'assignment', 'mark', 'diary', 'library', 'admission', 'payslip', 'leave', 'approval', 'program', 'discipline']));
  });

  testWidgets('SECTION-style opening goes back to the shell first, and ignores a role the person lacks', (tester) async {
    final s = await start(tester, pPema);
    await goSection(tester, s, HomeSection.parentFees);
    await goSection(tester, s, HomeSection.parentResults);
    expect(sectionShown(HomeSection.parentResults), findsOneWidget);
    expect(find.byKey(const ValueKey('section-parentFees'), skipOffstage: false), findsNothing, reason: 'Fees was closed first');
    await goSection(tester, s, HomeSection.principalApprovals);
    expect(sectionShown(HomeSection.parentResults), findsOneWidget);
    expect(s.hasOpening, isFalse);
  });

  testWidgets('a person with no section open after sign-in sees Home', (tester) async {
    final s = await start(tester, pTshewang);
    expect(s.shellTab, ShellTab.home);
    expect(find.byKey(const ValueKey('home-principalApprovals')), findsOneWidget);
    await tapShellTab(tester, 'Notifications');
    expect(s.shellTab, ShellTab.notifications);
    // Signing in again starts on Home.
    s.signIn(pTshewang);
    await tester.pumpAndSettle();
    expect(s.shellTab, ShellTab.home);
    expect(screenshotOpens.map((o) => o.open), containsAll(['inbox', 'settings']));
  });
}
