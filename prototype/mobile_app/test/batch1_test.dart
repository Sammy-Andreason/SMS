import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:nps_app_prototype/core/models.dart';
import 'package:nps_app_prototype/core/sample_data.dart';
import 'package:nps_app_prototype/core/store.dart';
import 'package:nps_app_prototype/core/theme.dart';
import 'package:nps_app_prototype/features/auth/sign_in_screen.dart';
import 'package:nps_app_prototype/features/facilitator/attendance_tab.dart';
import 'package:nps_app_prototype/features/facilitator/today_tab.dart';
import 'package:nps_app_prototype/features/librarian/library_data.dart';
import 'package:nps_app_prototype/features/parent/admissions_screens.dart';
import 'package:nps_app_prototype/features/parent/family_store.dart';
import 'package:nps_app_prototype/features/parent/more_screens.dart';
import 'package:nps_app_prototype/features/shell/inbox_screen.dart';
import 'package:nps_app_prototype/features/staff/my_library_screen.dart';
import 'package:nps_app_prototype/features/staff/staff_data.dart';
import 'package:nps_app_prototype/features/student/student_home.dart';
import 'package:nps_app_prototype/features/shell/sections.dart';
import 'package:nps_app_prototype/main.dart';

import 'nav.dart';

/// Batch 1: email only, office actions, the cover facilitator, students with
/// their own login, and staff's own library books.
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

/// Signs in as [personId] in the same store and shows the home shell.
Future<void> switchTo(WidgetTester tester, ProtoStore s, String personId) async {
  tester.state<NavigatorState>(find.byType(Navigator).first).popUntil((r) => r.isFirst);
  s.signIn(personId);
  await tester.pumpAndSettle();
}

Finder get pageList => find.byWidgetPredicate((w) => w is Scrollable && w.axisDirection == AxisDirection.down).last;

Future<void> tapShown(WidgetTester tester, Finder f) async {
  await tester.scrollUntilVisible(f, 200, scrollable: pageList);
  await tester.pumpAndSettle();
  await tester.tap(f);
  await tester.pumpAndSettle();
}

/// Opens the inbox from the bell and taps the newest notice with [title].
Future<void> tapNotice(WidgetTester tester, String title) async {
  await tapShellTab(tester, 'Notifications');
  expect(find.byType(InboxTab), findsOneWidget);
  await tapShown(tester, find.text(title).first);
  expect(tester.takeException(), isNull);
}

void main() {
  useGoogleFonts = false;

  group('1. email only', () {
    testWidgets('a fee reminder says it was also sent by email, never SMS', (tester) async {
      await start(tester, pPema);
      await tapShellTab(tester, 'Notifications');
      await tester.scrollUntilVisible(find.text('Also sent by email'), 200, scrollable: pageList);
      expect(find.text('Also sent by email'), findsWidgets);
      expect(find.textContaining('SMS'), findsNothing);
    });

    testWidgets('signing in by phone goes straight in: the prototype has no code step', (tester) async {
      final s = await start(tester);
      expect(find.textContaining('we text'), findsNothing);
      expect(find.textContaining('SMS'), findsNothing);
      await tester.enterText(find.byType(TextField).first, '17612209');
      await tester.tap(find.text('Sign in').last);
      await tester.pumpAndSettle();
      expect(s.meId, pPema);
      expect(find.text('6-digit code'), findsNothing);
    });

    testWidgets('a phone with no email on file is told to ask the office', (tester) async {
      await start(tester);
      await tester.enterText(find.byType(TextField).first, '77302245'); // Kinley Wangchuk: phone only
      await tester.tap(find.text('Sign in').last);
      await tester.pumpAndSettle();
      expect(find.textContaining('Ask the school office to add your email.'), findsOneWidget);
      expect(find.text('6-digit code'), findsNothing);
    });

    testWidgets('every persona on the sign-in list has an email', (tester) async {
      final s = await start(tester);
      for (final id in [pPema, pKarma, pTshewang, pTandin, pUgyen, pNamgay, pDechen, pRinzin]) {
        expect(s.person(id).email, isNotNull, reason: id);
      }
    });
  });

  group('2. office actions', () {
    testWidgets('the office offers a place on an application and the parent opens it from the notice', (tester) async {
      final s = await start(tester);
      // The controls open from the sign-in screen, with nobody signed in.
      await tester.tap(find.text('Controls'));
      await tester.pumpAndSettle();
      final app = s.applications.firstWhere((a) => a.parentId == pDechen);
      expect(app.status, AppStatus.submitted);
      await tapShown(tester, find.byKey(ValueKey('office-app-${app.id}-approved')));
      expect(app.status, AppStatus.approved);
      expect(app.history.last, contains('Approved'));
      Navigator.of(tester.element(find.byType(SignInScreen))).pop();
      await tester.pumpAndSettle();

      s.signIn(pDechen);
      await tester.pumpAndSettle();
      await tapNotice(tester, 'Admission update');
      expect(find.byType(ApplicationScreen), findsOneWidget);
      expect(find.text(app.childName), findsWidgets);
    });

    testWidgets('a waiting application can be moved on step by step', (tester) async {
      final s = await start(tester);
      final app = s.applications.firstWhere((a) => a.parentId == pDechen);
      s.officeMoveApplication(app.id, AppStatus.waitlisted);
      expect(app.status, AppStatus.waitlisted);
      expect(s.officeNextStatuses(app), containsAll([AppStatus.approved, AppStatus.rejected]));
      s.officeMoveApplication(app.id, AppStatus.rejected);
      expect(s.officeNextStatuses(app), isEmpty);
      expect(s.notifications.where((n) => n.personId == pDechen && n.kind == 'admission').length, 2);
      // Documents missing: nothing to decide until the family uploads.
      expect(s.officeNextStatuses(s.applications.firstWhere((a) => a.id == 'ap-1')), isEmpty);
    });

    testWidgets('the office gives a program place; the fee is added and the parent opens programs from the notice', (tester) async {
      final s = await start(tester);
      await tester.tap(find.text('Controls'));
      await tester.pumpAndSettle();
      final req = s.programRequests.firstWhere((r) => r.status == RequestStatus.pending);
      final p = s.programs.firstWhere((x) => x.id == req.programId);
      final owed = s.owedBy(req.studentId);
      await tapShown(tester, find.byKey(ValueKey('office-req-${req.id}-approved')));
      expect(req.status, RequestStatus.approved);
      expect(p.enrolledIds, contains(req.studentId));
      expect(s.owedBy(req.studentId), owed + p.monthlyFee);
      Navigator.of(tester.element(find.byType(SignInScreen))).pop();
      await tester.pumpAndSettle();

      s.signIn(req.byId);
      await tester.pumpAndSettle();
      await tapNotice(tester, 'Place in ${p.name}');
      expect(find.byType(ProgramsScreen), findsOneWidget);
    });

    testWidgets('a request waitlisted by the office reads that way, and the notice opens programs', (tester) async {
      final s = await start(tester, pDechen);
      s.officeAnswerRequest('pq-1', RequestStatus.waitlisted);
      await tester.pumpAndSettle();
      await tapNotice(tester, 'Waiting list for Art club');
      expect(find.byType(ProgramsScreen), findsOneWidget);
      expect(find.textContaining('waiting for the office'), findsNothing);
      expect(find.textContaining('On the waiting list'), findsWidgets);
      s.officeAnswerRequest('pq-1', RequestStatus.declined);
      await switchTo(tester, s, pDechen);
      await tapNotice(tester, 'No place in Art club');
      expect(find.byType(ProgramsScreen), findsOneWidget);
    });

    testWidgets('a full program puts the child on the waiting list, then declines', (tester) async {
      final s = await start(tester, pPema);
      expect(s.requestProgramPlace('pg-callig', 'st-karmay'), isNull);
      final req = s.programRequests.last;
      s.officeAnswerRequest(req.id, RequestStatus.waitlisted);
      expect(s.programs.firstWhere((p) => p.id == 'pg-callig').waitlistIds, contains('st-karmay'));
      expect(s.notifications.first.title, 'Waiting list for Dzongkha calligraphy');
      s.officeAnswerRequest(req.id, RequestStatus.declined);
      expect(s.programs.firstWhere((p) => p.id == 'pg-callig').waitlistIds, isNot(contains('st-karmay')));
      expect(s.notifications.first.target!.section, HomeSection.parentPrograms);
    });
  });

  group('3. the cover facilitator', () {
    testWidgets('Rinzin is on the sign-in list', (tester) async {
      await start(tester);
      await tester.scrollUntilVisible(find.text('Rinzin Dorji'), 200, scrollable: pageList);
      expect(find.text('Rinzin Dorji'), findsOneWidget);
    });

    testWidgets('Rinzin is told he is covering, sees the periods and takes period attendance', (tester) async {
      final s = await start(tester, pRinzin);
      expect(s.rolesAt(pRinzin, s.schoolId!), contains(Role.facilitator));
      final notice = s.myNotifications().firstWhere((n) => n.title == 'You are covering today');
      expect(notice.body, contains('Kinley Wangchuk'));
      expect(notice.body, contains('P2, 09:30'));
      await tapNotice(tester, 'You are covering today');
      expect(find.byType(TodayTab), findsOneWidget);
      expect(find.textContaining('You are covering 7 periods'), findsOneWidget);
      final first = s.timetableForFacilitator(pRinzin, s.today).first;
      await tapShown(tester, find.byKey(ValueKey('period-${first.sectionId}-${first.period}')));
      expect(find.byType(PeriodAttendanceScreen), findsOneWidget);
      await tester.tap(find.byKey(const ValueKey('confirm-head-count')));
      await tester.pumpAndSettle();
      final rec = s.periodRecords.firstWhere((r) => r.sectionId == first.sectionId && r.period == first.period && r.day == s.todayKey);
      expect(rec.byId, pRinzin);
      expect(rec.subject, 'Dzongkha');
      expect(tester.takeException(), isNull);
    });
  });

  group('4. students with their own login', () {
    testWidgets('a student marked absent is told, and the notice opens their Home', (tester) async {
      final s = await start(tester, pUgyen);
      s.saveRollCall('sec-VII', {'st-tandin': RollMark(Mark.absent)});
      final mine = s.notifications.where((n) => n.personId == pTandin && n.kind == 'absence').toList();
      expect(mine, hasLength(1));
      expect(mine.single.target!.role, Role.student);
      expect(s.notifications.any((n) => n.kind == 'absence' && s.student('st-tandin').guardianIds.contains(n.personId)), isTrue);
      await switchTo(tester, s, pTandin);
      await tapNotice(tester, mine.single.title);
      expect(find.byType(StudentHomeTab), findsOneWidget);
      expect(find.text('Marked absent today'), findsOneWidget);
    });

    testWidgets('new work and marks reach the student on their own tabs', (tester) async {
      final s = await start(tester, pKarma);
      s.setAfternoon(true);
      s.createAssignment(
        Assignment(
          id: 'a-x',
          sectionId: 'sec-VII',
          subject: 'Mathematics',
          facilitatorId: pKarma,
          title: 'Ratio sheet',
          instructions: 'All of it.',
          due: DateTime(2027, 3, 12, 9),
          handIn: HandIn.photo,
          setAt: s.now,
          maxMark: 10,
        ),
      );
      s.markWork('a-x', 'st-tandin', mark: 8);
      final guardian = s.student('st-tandin').guardianIds.first;
      for (final title in ['Diary update, VII A', 'Marked: Ratio sheet']) {
        final toStudent = s.notifications.firstWhere((n) => n.personId == pTandin && n.title == title);
        expect(toStudent.target!.section, HomeSection.studentWork, reason: title);
        final toParent = s.notifications.firstWhere((n) => n.personId == guardian && n.title == title);
        expect(toParent.target!.role, Role.parent, reason: title);
      }
      await switchTo(tester, s, pTandin);
      for (final title in ['Marked: Ratio sheet', 'Diary update, VII A']) {
        s.goSection(HomeSection.studentToday);
        await tester.pumpAndSettle();
        await tapNotice(tester, title);
        expect(sectionShown(HomeSection.studentWork), findsOneWidget, reason: title);
        expect(find.byKey(const ValueKey('work-view-upcoming')), findsOneWidget, reason: title);
      }
    });

    testWidgets('every notice points at a role its person holds, and a section on their Home', (tester) async {
      final s = await start(tester, pKarma);
      // Some actions, so sent notices are checked too.
      s.saveRollCall('sec-III', {s.studentsIn('sec-III').first.id: RollMark(Mark.absent)});
      s.saveRollCall('sec-VII', {'st-tandin': RollMark(Mark.absent)});
      s.createAssignment(
        Assignment(id: 'a-y', sectionId: 'sec-VII', subject: 'Mathematics', facilitatorId: pKarma, title: 'Y', instructions: 'Y', due: DateTime(2027, 3, 12, 9), handIn: HandIn.tick, setAt: s.now),
      );
      s.remindOverdue(s.overdueLoans);
      s.markWork('a-y', 'st-tandin', mark: 1);
      s.setAfternoon(true);
      s.addDiaryEntry(sectionId: 'sec-VII', subject: 'Mathematics', kind: DiaryKind.homework, text: 'Late line');
      s.officeMoveApplication('ap-2', AppStatus.approved);
      s.officeAnswerRequest('pq-1', RequestStatus.approved);
      // The section each kind of notice should open, per role.
      const expected = <String, Map<Role, HomeSection>>{
        'is absent today': {Role.parent: HomeSection.parentAttendance},
        'You are marked absent': {Role.student: HomeSection.studentToday},
        'Diary update': {Role.parent: HomeSection.parentWork, Role.student: HomeSection.studentWork},
        'Class diary for': {Role.parent: HomeSection.parentWork, Role.student: HomeSection.studentWork},
        'Book overdue': {Role.parent: HomeSection.parentLibrary, Role.student: HomeSection.studentLibrary, Role.staff: HomeSection.staffLibrary},
        'Marked:': {Role.parent: HomeSection.parentWork, Role.student: HomeSection.studentWork},
        'Admission update': {Role.parent: HomeSection.parentAdmissions},
        'Place in': {Role.parent: HomeSection.parentPrograms},
      };
      final seen = <String>{};
      for (final n in s.notifications) {
        final t = n.target;
        if (t == null) continue;
        expect(s.rolesAt(n.personId, n.schoolId), contains(t.role), reason: '${n.personId}: ${n.title}');
        expect(homeGroups(s, n.personId).expand((g) => g.$2), contains(homeButtonOf(t.section)), reason: '${n.personId}: ${n.title}');
        final key = expected.keys.where(n.title.contains).firstOrNull;
        if (key == null) continue;
        expect(t.section, expected[key]![t.role], reason: '${t.role.name}: ${n.title}');
        seen.add(key);
      }
      expect(seen, expected.keys.toSet(), reason: 'every action above sent its notice');
    });
  });

  group('5. staff library books', () {
    testWidgets('Karma opens his library books from Home and from Settings, and sees one overdue', (tester) async {
      final s = await start(tester, pKarma);
      expect(s.myStaffLoans().length, greaterThanOrEqualTo(2));
      expect(s.myStaffLoans().where((l) => l.due.isBefore(s.today)), isNotEmpty);
      await tapShown(tester, find.byKey(const ValueKey('home-staffLibrary')));
      expect(find.byType(MyLibraryScreen), findsOneWidget);
      expect(find.textContaining('Overdue'), findsWidgets);
      await tapShellTab(tester, 'Settings');
      await tapShown(tester, find.byKey(const ValueKey('my-library-books')));
      expect(find.byType(MyLibraryScreen), findsOneWidget);
      expect(find.textContaining('Overdue'), findsWidgets);
      expect(tester.takeException(), isNull);
    });

    testWidgets('the overdue reminder to a staff borrower opens My library books', (tester) async {
      final s = await start(tester, pUgyen);
      final loan = s.overdueHere().firstWhere((l) => l.borrowerId == pKarma);
      s.remindOverdue([loan]);
      final n = s.notifications.firstWhere((n) => n.personId == pKarma && n.at == s.now);
      expect((n.target!.section, n.target!.screen), (HomeSection.staffLibrary, null));
      await switchTo(tester, s, pKarma);
      await tapNotice(tester, 'Book overdue');
      expect(find.byType(MyLibraryScreen), findsOneWidget);
    });
  });
}
