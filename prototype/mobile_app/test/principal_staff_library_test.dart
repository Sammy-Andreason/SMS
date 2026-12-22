import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:nps_app_prototype/core/format.dart';
import 'package:nps_app_prototype/core/models.dart';
import 'package:nps_app_prototype/core/sample_data.dart';
import 'package:nps_app_prototype/core/store.dart';
import 'package:nps_app_prototype/core/theme.dart';
import 'package:nps_app_prototype/features/librarian/books_tab.dart';
import 'package:nps_app_prototype/features/librarian/library_data.dart';
import 'package:nps_app_prototype/features/principal/approvals_tab.dart';
import 'package:nps_app_prototype/features/principal/reports_tab.dart';
import 'package:nps_app_prototype/features/principal/today_tab.dart';
import 'package:nps_app_prototype/features/staff/appraisal_tab.dart';
import 'package:nps_app_prototype/features/staff/leave_tab.dart';
import 'package:nps_app_prototype/features/staff/payslips_tab.dart';
import 'package:nps_app_prototype/features/staff/staff_data.dart';
import 'package:nps_app_prototype/main.dart';

import 'nav.dart';

/// Pumps the app at phone size and signs in.
Future<ProtoStore> start(WidgetTester tester, String personId, {double width = 390}) async {
  tester.view.physicalSize = Size(width * 3, 844 * 3);
  tester.view.devicePixelRatio = 3;
  addTearDown(tester.view.reset);
  final store = ProtoStore();
  await tester.pumpWidget(PrototypeApp(store: store));
  store.signIn(personId);
  await tester.pumpAndSettle();
  return store;
}

Future<void> open(WidgetTester tester, ProtoStore s, HomeSection section) async {
  s.goSection(section);
  await tester.pumpAndSettle();
}

/// Scrolls the page's main vertical list until [f] is built and visible.
Future<void> reveal(WidgetTester tester, Finder f) async {
  final scrollable = find.byWidgetPredicate((w) => w is Scrollable && w.axisDirection == AxisDirection.down).last;
  await tester.scrollUntilVisible(f, 200, scrollable: scrollable);
  await tester.pumpAndSettle();
}

Future<void> tapIn(WidgetTester tester, Finder f) async {
  await reveal(tester, f);
  await tester.tap(f);
  await tester.pumpAndSettle();
}

/// Picks a day of March 2027 in the open date picker.
Future<void> pickDay(WidgetTester tester, Key field, int day) async {
  await tester.tap(find.byKey(field));
  await tester.pumpAndSettle();
  await tester.tap(find.descendant(of: find.byType(DatePickerDialog), matching: find.text('$day')));
  await tester.pumpAndSettle();
  await tester.tap(find.descendant(of: find.byType(DatePickerDialog), matching: find.text('OK')));
  await tester.pumpAndSettle();
}

void main() {
  useGoogleFonts = false;

  testWidgets('leave request: an error, then a valid one reaches the principal, who approves it', (tester) async {
    final s = await start(tester, pKarma);
    await open(tester, s, HomeSection.staffLeave);
    final before = s.leaveBalance(pKarma, 'lt-casual');

    await tester.tap(find.byKey(const Key('request-leave')));
    await tester.pumpAndSettle();
    // Last day before the first day (first day defaults to Tue 9 Mar).
    await pickDay(tester, const Key('leave-to'), 8);
    await tester.enterText(find.descendant(of: find.byKey(const Key('leave-reason')), matching: find.byType(TextField)), 'Family puja at home.');
    await tester.tap(find.byKey(const Key('send-leave')));
    await tester.pumpAndSettle();
    expect(find.text('The last day is before the first day.'), findsOneWidget);
    expect(s.leaveRequests.where((r) => r.personId == pKarma && r.status == LeaveStatus.pending), isEmpty);

    // Fix it: Tue 9 to Wed 10 Mar.
    await pickDay(tester, const Key('leave-to'), 10);
    expect(find.text('The last day is before the first day.'), findsNothing);
    await tester.tap(find.byKey(const Key('send-leave')));
    await tester.pumpAndSettle();
    final req = s.leaveRequests.singleWhere((r) => r.personId == pKarma && r.status == LeaveStatus.pending);
    expect(req.days, 2);
    expect(s.leaveBalance(pKarma, 'lt-casual').pending, before.pending + 2);
    final toPrincipal = s.notifications.firstWhere((n) => n.personId == pTshewang && n.title == 'Leave request');
    expect(toPrincipal.body, contains('Karma Tenzin'));
    expect(toPrincipal.target!.section, HomeSection.principalApprovals);

    // The principal sees and approves it (after the toast has gone).
    await tester.pump(const Duration(seconds: 5));
    await tester.pumpAndSettle();
    s.signIn(pTshewang);
    await open(tester, s, HomeSection.principalApprovals);
    expect(s.pendingApprovalsCount(schoolA), 7);
    await tapIn(tester, find.byKey(Key('leave-${req.id}')));
    expect(find.text('Karma Tenzin'), findsWidgets);
    await tester.tap(find.byKey(const Key('decide-approve')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Confirm approval'));
    await tester.pumpAndSettle();
    expect(req.status, LeaveStatus.approved);
    expect(req.decidedById, pTshewang);
    final after = s.leaveBalance(pKarma, 'lt-casual');
    expect(after.used, before.used + 2);
    expect(after.left, before.left - 2);
    final toKarma = s.notifications.firstWhere((n) => n.personId == pKarma && n.title == 'Leave approved');
    expect(toKarma.target!.section, HomeSection.staffLeave);
    expect(s.pendingApprovalsCount(schoolA), 6);

    // Karma sees the approved request.
    s.signIn(pKarma);
    await open(tester, s, HomeSection.staffLeave);
    expect(find.text('Approved'), findsWidgets);
    expect(tester.takeException(), isNull);
  });

  test('leave checks: overlap, more days than left, weekend only, half day', () {
    final s = ProtoStore()..signIn(pKarma);
    LeaveErrors check(String type, DateTime from, DateTime to, {bool half = false}) => s.leaveErrors(personId: pKarma, typeId: type, from: from, to: to, halfDay: half, reason: 'x');
    // Karma had approved medical leave on 22 Feb.
    expect(check('lt-medical', DateTime(2027, 2, 22), DateTime(2027, 2, 23)).dates, contains('approved request'));
    // Casual leave: 10 a year. Three weeks is 15 school days.
    expect(check('lt-casual', DateTime(2027, 3, 15), DateTime(2027, 4, 2)).days, contains('15 days'));
    // Saturday to Sunday.
    expect(check('lt-casual', DateTime(2027, 3, 13), DateTime(2027, 3, 14)).dates, contains('weekend'));
    // Friday to Monday counts 2 days, a half day counts 0.5.
    expect(s.leaveDays(DateTime(2027, 3, 12), DateTime(2027, 3, 15)), 2);
    expect(s.leaveDays(DateTime(2027, 3, 12), DateTime(2027, 3, 12), halfDay: true), 0.5);
    expect(check('lt-casual', DateTime(2027, 3, 12), DateTime(2027, 3, 12)).isEmpty, isTrue);
    expect(s.leaveErrors(personId: pKarma, typeId: 'lt-casual', from: DateTime(2027, 3, 12), to: DateTime(2027, 3, 12), reason: ' ').reason, isNotNull);
  });

  testWidgets('the principal approves a bill', (tester) async {
    final s = await start(tester, pTshewang);
    await open(tester, s, HomeSection.principalApprovals);
    await tapIn(tester, find.byKey(const Key('bill-bl-1')));
    expect(find.text('Photo of the bill'), findsOneWidget);
    await tester.tap(find.byKey(const Key('decide-approve')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Confirm approval'));
    await tester.pumpAndSettle();
    final b = s.bills.firstWhere((b) => b.id == 'bl-1');
    expect(b.status, BillStatus.approved);
    expect(s.notifications.any((n) => n.personId == pNamgay && n.title == 'Bill approved'), isTrue);
    expect(find.byKey(const Key('bill-bl-1')), findsNothing);
  });

  testWidgets('approving VII A results makes the report cards available', (tester) async {
    final s = await start(tester, pTshewang);
    await open(tester, s, HomeSection.principalApprovals);
    expect(s.resultsOut('sec-VII', 't-2026-2'), isFalse);
    await tapIn(tester, find.byKey(const Key('results-ra-2')));
    expect(find.text('Class average by subject'), findsOneWidget);
    await tester.tap(find.byKey(const Key('decide-approve')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Approve and send report cards'));
    await tester.pumpAndSettle();
    expect(s.resultsOut('sec-VII', 't-2026-2'), isTrue);
    expect(s.resultsOut('sec-VI', 't-2026-2'), isFalse);
    final toTandin = s.notifications.firstWhere((n) => n.personId == pTandin && n.title == 'Report card ready');
    expect(toTandin.target!.section, HomeSection.studentResults);
    final guardian = s.student('st-tandin').guardianIds.first;
    final toParent = s.notifications.firstWhere((n) => n.personId == guardian && n.title == 'Report card ready');
    expect(toParent.target!.section, HomeSection.parentResults);
  });

  testWidgets('the principal returns VI A results with a note', (tester) async {
    final s = await start(tester, pTshewang);
    await open(tester, s, HomeSection.principalApprovals);
    await tapIn(tester, find.byKey(const Key('results-ra-1')));
    await tester.tap(find.byKey(const Key('decide-reject')));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextField).last, 'Science marks for two students are missing.');
    await tester.tap(find.text('Return results'));
    await tester.pumpAndSettle();
    final r = s.resultsApprovals.firstWhere((r) => r.id == 'ra-1');
    expect(r.returnedNote, contains('Science'));
    final n = s.notifications.firstWhere((n) => n.personId == 'p-deki' && n.title == 'Results returned');
    expect(n.target!.section, HomeSection.facilitatorMarks);
  });

  testWidgets('lend and return a book by typed accession number', (tester) async {
    final s = await start(tester, pUgyen);
    await open(tester, s, HomeSection.librarianScan);
    final acc = s.books.expand((b) => b.copies).firstWhere((c) => s.openLoan(c) == null);

    // Unknown number first.
    await tester.enterText(find.descendant(of: find.byKey(const Key('acc-field')), matching: find.byType(TextField)), 'NPS-99999');
    await tester.tap(find.byKey(const Key('look-up')));
    await tester.pumpAndSettle();
    expect(find.textContaining('No copy with the number'), findsOneWidget);

    await tester.enterText(find.descendant(of: find.byKey(const Key('acc-field')), matching: find.byType(TextField)), acc.toLowerCase());
    await tester.tap(find.byKey(const Key('look-up')));
    await tester.pumpAndSettle();
    expect(find.text('On the shelf'), findsOneWidget);

    // Lend without a borrower: inline error.
    await tapIn(tester, find.byKey(const Key('lend-book')));
    expect(find.text('Pick the borrower first.'), findsOneWidget);

    await reveal(tester, find.byKey(const Key('borrower-search')));
    await tester.enterText(find.descendant(of: find.byKey(const Key('borrower-search')), matching: find.byType(TextField)), 'Tandin');
    await tester.pumpAndSettle();
    await tapIn(tester, find.byKey(const Key('borrower-st-tandin')));
    await tapIn(tester, find.byKey(const Key('lend-book')));
    final loan = s.openLoan(acc)!;
    expect(loan.borrowerId, 'st-tandin');
    expect(loan.due, s.today.add(Duration(days: s.school.loanDays)));

    // Return it.
    await tester.pump(const Duration(seconds: 5));
    await reveal(tester, find.byKey(const Key('acc-field')));
    await tester.enterText(find.descendant(of: find.byKey(const Key('acc-field')), matching: find.byType(TextField)), acc);
    await tester.tap(find.byKey(const Key('look-up')));
    await tester.pumpAndSettle();
    expect(find.text('Tandin Wangmo'), findsOneWidget);
    await tapIn(tester, find.byKey(const Key('return-book')));
    expect(loan.returned, isNotNull);
    expect(s.openLoan(acc), isNull);
  });

  testWidgets('send an overdue reminder', (tester) async {
    final s = await start(tester, pUgyen);
    await open(tester, s, HomeSection.librarianOverdue);
    final loan = s.overdueHere().firstWhere((l) => l.borrowerId == 'st-karmay');
    await tapIn(tester, find.byKey(Key('remind-${loan.id}')));
    expect(loan.remindedAt, s.now);
    final n = s.notifications.firstWhere((n) => n.personId == pPema && n.title == 'Book overdue' && n.at == s.now);
    expect(n.body, contains('The Giving Tree'));
    expect(n.target!.section, HomeSection.parentLibrary);
    expect(find.descendant(of: find.byKey(Key('remind-${loan.id}')), matching: find.text('Remind again')), findsOneWidget);
  });

  testWidgets('check in for today', (tester) async {
    final s = await start(tester, pKarma);
    await open(tester, s, HomeSection.staffCheckIn);
    expect(s.staffDay(pKarma, s.todayKey), isNull);
    await tester.tap(find.byKey(const Key('check-in')));
    await tester.pumpAndSettle();
    final d = s.staffDay(pKarma, s.todayKey)!;
    expect(d.mark, StaffMark.present);
    expect(d.inAt, s.now);
    expect(find.text('Checked in at ${fmtTime(s.now)}'), findsOneWidget);
  });

  testWidgets('self review: errors, then it goes to the reviewer', (tester) async {
    final s = await start(tester, pKarma);
    await open(tester, s, HomeSection.staffAppraisal);
    final a = s.appraisalsOf(pKarma).firstWhere((a) => a.year == 2027);
    await tester.tap(find.text('Start self review'));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('submit-self-review')));
    await tester.pumpAndSettle();
    expect(find.text('Pick a rating.'), findsNWidgets(a.criteria.length));
    for (var i = 0; i < a.criteria.length; i++) {
      await tapIn(tester, find.byKey(Key('rate-$i-4')));
    }
    await reveal(tester, find.byKey(const Key('self-comment')));
    await tester.enterText(find.descendant(of: find.byKey(const Key('self-comment')), matching: find.byType(TextField)), 'A good year.');
    await tester.tap(find.byKey(const Key('submit-self-review')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Send self review'));
    await tester.pumpAndSettle();
    expect(a.stage, AppraisalStage.withReviewer);
    expect(a.self.values.every((v) => v == 4), isTrue);
    expect(s.notifications.any((n) => n.personId == pTshewang && n.title == 'Self review sent'), isTrue);
  });

  // Every pushed screen renders at the narrowest phone width, without overflow.
  for (final width in [360.0, 420.0]) {
    testWidgets('pushed screens render at $width px', (tester) async {
      final s = await start(tester, pTshewang, width: width);
      final nav = tester.state<NavigatorState>(find.byType(Navigator).first);
      Future<void> show(Widget page) async {
        nav.push(MaterialPageRoute<void>(builder: (_) => page));
        await tester.pumpAndSettle();
        expect(tester.takeException(), isNull, reason: page.runtimeType.toString());
        nav.pop();
        await tester.pumpAndSettle();
      }

      for (final page in <Widget>[
        const StaffTodayScreen(),
        const AttendanceByClassScreen(),
        const AbsenteesScreen(),
        const StaffAttendanceScreen(),
        const LeaveSummaryScreen(),
        const DiaryRatesScreen(),
        const ResultsOverviewScreen(),
        const FeesByClassScreen(),
        const LeaveDecisionScreen(requestId: 'lv-5'),
        const BillDecisionScreen(billId: 'bl-2'),
        const ResultsDecisionScreen(approvalId: 'ra-1'),
        const LeaveRequestScreen(),
        PayslipScreen(payslip: s.payslipsOf(pTshewang).first),
        BookScreen(book: s.books[0]),
      ]) {
        await show(page);
      }
      s.signIn(pKarma);
      await tester.pumpAndSettle();
      for (final a in s.appraisalsOf(pKarma)) {
        await show(AppraisalScreen(appraisalId: a.id));
      }
      // Home and its sections at this width too, with the afternoon clock.
      s.setAfternoon(true);
      for (final id in [pTshewang, pUgyen, pNamgay]) {
        popToShell(tester);
        s.signIn(id);
        await tester.pumpAndSettle();
        expect(tester.takeException(), isNull, reason: '$id Home');
        for (final x in HomeSection.values.where((x) => const [Role.principal, Role.librarian, Role.staff].contains(x.role))) {
          if (!s.rolesAt(id, schoolA).contains(x.role)) continue;
          await open(tester, s, x);
          expect(tester.takeException(), isNull, reason: '$id ${x.name}');
        }
      }
    });
  }
}
