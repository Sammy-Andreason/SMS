import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:nps_app_prototype/core/models.dart';
import 'package:nps_app_prototype/core/sample_data.dart';
import 'package:nps_app_prototype/core/store.dart';
import 'package:nps_app_prototype/core/theme.dart';
import 'package:nps_app_prototype/core/widgets.dart';
import 'package:nps_app_prototype/features/parent/admissions_screens.dart';
import 'package:nps_app_prototype/features/parent/family_store.dart';
import 'package:nps_app_prototype/features/parent/fees_screens.dart';
import 'package:nps_app_prototype/features/parent/more_screens.dart';
import 'package:nps_app_prototype/features/parent/parent_home.dart';
import 'package:nps_app_prototype/features/parent/results_screens.dart';
import 'package:nps_app_prototype/features/parent/work_screens.dart';
import 'package:nps_app_prototype/features/shell/home_shell.dart';
import 'package:nps_app_prototype/main.dart';

import 'nav.dart';

Future<ProtoStore> start(WidgetTester tester, String personId, {bool afternoon = false}) async {
  tester.view.physicalSize = const Size(390 * 3, 844 * 3);
  tester.view.devicePixelRatio = 3;
  addTearDown(tester.view.reset);
  final store = ProtoStore();
  await tester.pumpWidget(PrototypeApp(store: store));
  store.setAfternoon(afternoon);
  store.signIn(personId);
  await tester.pumpAndSettle();
  return store;
}

Future<void> open(WidgetTester tester, Widget page) async {
  push(tester.element(find.byType(HomeShell, skipOffstage: false)), page);
  await tester.pumpAndSettle();
  expect(tester.takeException(), isNull, reason: page.runtimeType.toString());
}

Future<void> back(WidgetTester tester) async {
  Navigator.of(tester.element(find.byType(HomeShell, skipOffstage: false))).pop();
  await tester.pumpAndSettle();
}

Finder fieldIn(String key) => find.descendant(of: find.byKey(Key(key)), matching: find.byType(TextField));

Finder get pageScroll => find.descendant(of: find.byType(ProtoPage), matching: find.byType(Scrollable)).first;

Future<void> enter(WidgetTester tester, String key, String text) async {
  await tester.scrollUntilVisible(find.byKey(Key(key)), 200, scrollable: pageScroll);
  await tester.enterText(fieldIn(key), text);
  await tester.pumpAndSettle();
}

Finder get tabScroll => find.descendant(of: find.byType(TabBody), matching: find.byType(Scrollable)).first;

/// Lets a toast run out so it no longer covers the bottom of the page.
Future<void> settleToast(WidgetTester tester) async {
  await tester.pump(const Duration(seconds: 5));
  await tester.pumpAndSettle();
}

Future<void> tapVisible(WidgetTester tester, Finder f) async {
  await tester.scrollUntilVisible(f, 200, scrollable: pageScroll);
  await tester.tap(f);
  await tester.pumpAndSettle();
}

void main() {
  useGoogleFonts = false;

  testWidgets('send payment proof, with inline errors and a duplicate journal number', (tester) async {
    final s = await start(tester, pPema);
    final before = s.claims.length;

    await open(tester, const PaymentProofScreen(studentId: 'st-tashi'));
    // A wrong number and no screenshot: inline errors, nothing sent.
    await enter(tester, 'proof-journal', '12');
    await tester.tap(find.byKey(const Key('proof-send')));
    await tester.pumpAndSettle();
    expect(find.textContaining('The journal number is 5 to 12 digits'), findsOneWidget);
    expect(find.text('Attach the screenshot of the payment.'), findsOneWidget);
    expect(s.claims.length, before);

    expect(find.text('Which app did you use?'), findsNothing);
    await enter(tester, 'proof-journal', '99887766');
    await tapVisible(tester, find.byKey(const Key('proof-shot')));
    await tester.tap(find.byKey(const Key('proof-send')));
    await tester.pumpAndSettle();
    expect(s.claims.length, before + 1);
    final c = s.claims.last;
    expect((c.studentId, c.amount, c.journalNo, c.status), ('st-tashi', 2500, '99887766', ClaimStatus.claimed));
    await settleToast(tester);

    // The same journal number again is refused, inline.
    await open(tester, const PaymentProofScreen(studentId: 'st-karmay'));
    await enter(tester, 'proof-journal', '784512');
    await tapVisible(tester, find.byKey(const Key('proof-shot')));
    await tester.tap(find.byKey(const Key('proof-send')));
    await tester.pumpAndSettle();
    expect(find.textContaining('already sent'), findsOneWidget);
    expect(s.claims.length, before + 1);
    await back(tester);

    // Accounts rejects one and confirms another: the Fees tab shows both.
    pickChild(s, 'st-tashi');
    s.goSection(HomeSection.parentFees);
    await tester.pumpAndSettle();
    expect(find.textContaining('The school is checking the Nu. 2,500 you sent'), findsOneWidget);
    s.officeRejectClaim(c.id, 'No matching amount on the bank statement.');
    expect(s.sendPaymentProof(studentId: 'st-tashi', amount: 2500, journalNo: '99887766', paidOn: s.today), isNull);
    s.officeConfirmClaim(s.claims.last.id);
    await tester.pumpAndSettle();
    expect(tester.takeException(), isNull);
    expect(find.text('Nothing to pay now'), findsOneWidget);
    await open(tester, const PastPaymentsScreen(studentId: 'st-tashi'));
    expect(find.text('Not found'), findsOneWidget);
    await back(tester);
    expect(s.owedBy('st-tashi'), 2500);
    await open(tester, ReceiptScreen(receiptNo: s.claims.last.receiptNo!));
    await back(tester);

    // Offline blocks sending.
    s.setOnline(false);
    await open(tester, const PaymentProofScreen(studentId: 'st-tashi'));
    expect(find.textContaining('You are offline'), findsOneWidget);
    expect(tester.widget<FilledButton>(find.byKey(const Key('proof-send'))).onPressed, isNull);
  });

  testWidgets('tick a tick-when-done assignment, then undo', (tester) async {
    final s = await start(tester, pPema);
    await open(tester, const AssignmentScreen(assignmentId: 'a-read', studentId: 'st-karmay'));
    await tester.tap(find.byKey(const Key('tick-done')));
    await enter(tester, 'tick-note', 'Read The Magic Drum.');
    await tester.pumpAndSettle();
    await tester.tap(find.text('Mark as done'));
    await tester.pumpAndSettle();
    final sub = s.submission('a-read', 'st-karmay');
    expect(sub.status, SubStatus.ticked);
    expect(sub.note, 'Read The Magic Drum.');
    expect(find.textContaining('Marked as done'), findsWidgets);
    // Batch 4: a receipt sheet replaces the toast. Close it.
    await tester.tap(find.byKey(const ValueKey('receipt-done')));
    await tester.pumpAndSettle();

    await tapVisible(tester, find.text('Undo, not done yet'));
    await tester.tap(find.text('Undo'));
    await tester.pumpAndSettle();
    expect(sub.status, SubStatus.notYet);
    expect(sub.note, isNull);
  });

  testWidgets('hand in photos late, and marked work has no undo', (tester) async {
    final s = await start(tester, pPema);
    await open(tester, const AssignmentScreen(assignmentId: 'a-hand', studentId: 'st-karmay'));
    expect(find.textContaining('You can still hand it in'), findsOneWidget);
    await tester.tap(find.text('Take photo'));
    await tester.tap(find.text('Take photo'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Hand in 2 items'));
    await tester.pumpAndSettle();
    final sub = s.submission('a-hand', 'st-karmay');
    expect((sub.status, sub.photos, s.isLate(s.assignment('a-hand'), sub)), (SubStatus.submitted, 2, true));
    expect(find.descendant(of: find.byKey(const ValueKey('handed-in-receipt')), matching: find.text('Late')), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('receipt-done')));
    await tester.pumpAndSettle();
    await back(tester);

    await open(tester, const AssignmentScreen(assignmentId: 'a-frac', studentId: 'st-karmay'));
    expect(find.textContaining('Undo'), findsNothing);
    expect(find.textContaining('Neat working'), findsOneWidget);
  });

  testWidgets('sign the diary late with a reply, then undo the same day', (tester) async {
    final s = await start(tester, pPema);
    expect(s.unsignedDiaryDays('st-karmay'), containsAll(['2027-03-05', '2027-03-03']));
    await open(tester, const DiaryDayScreen(studentId: 'st-karmay', day: '2027-03-05'));
    expect(find.textContaining('did very well in the fractions game'), findsOneWidget);
    await enter(tester, 'diary-reply', 'Thank you, he loved it.');
    await tester.tap(find.byKey(const Key('diary-sign')));
    await tester.pumpAndSettle();
    final g = s.signature('st-karmay', '2027-03-05');
    expect(g?.reply, 'Thank you, he loved it.');
    expect(g?.byId, pPema);
    await settleToast(tester);

    await tapVisible(tester, find.text('Undo signature'));
    await tester.tap(find.text('Undo signature').last);
    await tester.pumpAndSettle();
    expect(s.signature('st-karmay', '2027-03-05'), isNull);
    await back(tester);

    // An old signature can no longer be undone.
    await open(tester, const DiaryDayScreen(studentId: 'st-karmay', day: '2027-03-04'));
    await tester.scrollUntilVisible(find.textContaining('only be undone on the day'), 300, scrollable: pageScroll);
    expect(find.textContaining('only be undone on the day'), findsOneWidget);
    await back(tester);

    // Today's diary waits for the release time.
    s.goSection(HomeSection.parentWork);
    pickChild(s, 'st-karmay');
    await tester.pumpAndSettle();
    expect(find.textContaining('arrives at 15:30'), findsOneWidget);
    s.setAfternoon(true);
    await tester.pumpAndSettle();
    expect(find.textContaining('arrives at 15:30'), findsNothing);
    expect(find.textContaining('Today, Mon 8 Mar'), findsOneWidget);
  });

  testWidgets('open a report card, and a student sees results that are not out', (tester) async {
    final s = await start(tester, pPema);
    pickChild(s, 'st-karmay');
    s.goSection(HomeSection.parentResults);
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('open-report-card')));
    await tester.pumpAndSettle();
    expect(tester.takeException(), isNull);
    expect(find.text('Annual report card 2026'), findsOneWidget);
    expect(find.text('Karma Yeshi'), findsWidgets);
    await back(tester);

    // ELC has no marks.
    pickChild(s, 'st-tashi');
    await tester.pumpAndSettle();
    expect(find.textContaining('ELC has no marks'), findsOneWidget);

    final t = await start(tester, pTandin);
    t.goSection(HomeSection.studentResults);
    await tester.pumpAndSettle();
    expect(find.textContaining('Term 2 2026 results are not out yet'), findsOneWidget);
    t.resultsApprovals.firstWhere((r) => r.id == 'ra-2').approved = true;
    t.commit();
    await tester.pumpAndSettle();
    expect(find.textContaining('Term 2 2026 results are not out yet'), findsNothing);
    expect(find.text('Term 2 2026'), findsOneWidget);
  });

  testWidgets('request a program place', (tester) async {
    final s = await start(tester, pPema);
    await open(tester, const ProgramsScreen(studentId: 'st-karmay'));
    await tapVisible(tester, find.byKey(const Key('request-pg-foot')));
    await tester.tap(find.text('Ask for a place').last);
    await tester.pumpAndSettle();
    final mine = s.programRequests.where((r) => r.byId == pPema);
    expect(mine.length, 1);
    final r = mine.single;
    expect((r.programId, r.studentId, r.byId, r.status), ('pg-foot', 'st-karmay', pPema, RequestStatus.pending));
    expect(find.byKey(const Key('request-pg-foot')), findsNothing);
    expect(s.requestProgramPlace('pg-foot', 'st-karmay'), isNotNull);
    expect(s.programRequests.where((r) => r.byId == pPema).length, 1);
  });

  testWidgets('upload a missing admission document', (tester) async {
    final s = await start(tester, pPema);
    await open(tester, const ApplicationScreen(appId: 'ap-1'));
    await tapVisible(tester, find.byKey(const Key('upload-Passport size photo')));
    await tester.tap(find.text('Take photo and upload'));
    await tester.pumpAndSettle();
    final a = s.application('ap-1');
    expect(a.docs['Passport size photo'], isTrue);
    expect(a.status, AppStatus.submitted);
  });

  for (final afternoon in [false, true]) {
    testWidgets('every parent and student screen renders (${afternoon ? 'afternoon' : 'morning'})', (tester) async {
      final s = await start(tester, pPema, afternoon: afternoon);
      for (final k in s.myChildren) {
        await open(tester, ChildScreen(studentId: k.id));
        await back(tester);
        for (final page in [
          AttendanceScreen(studentId: k.id),
          TimetableScreen(sectionId: k.sectionId),
          LibraryScreen(studentId: k.id),
          ProgramsScreen(studentId: k.id),
          StatementScreen(studentId: k.id),
          PastPaymentsScreen(studentId: k.id),
          PaymentProofScreen(studentId: k.id),
          DiaryScreen(studentId: k.id),
          ProgressScreen(studentId: k.id),
          for (final d in s.releasedDiaryDays(k.id)) DiaryDayScreen(studentId: k.id, day: d),
          DiaryDayScreen(studentId: k.id, day: s.todayKey),
          for (final a in s.assignmentsFor(k.sectionId)) AssignmentScreen(assignmentId: a.id, studentId: k.id),
          for (final r in s.receiptsFor(k.id)) ReceiptScreen(receiptNo: r.no),
          for (final t in s.resultTerms(k.id)) ...[ReportCardScreen(studentId: k.id, termId: t.id), SubjectResultScreen(studentId: k.id, termId: t.id, subject: s.subjectsFor(k.sectionId).first)],
        ]) {
          await open(tester, page);
          await back(tester);
        }
        pickChild(s, k.id);
        for (final x in HomeSection.values.where((x) => x.role == Role.parent)) {
          s.goSection(x);
          await tester.pumpAndSettle();
          expect(tester.takeException(), isNull, reason: x.name);
        }
        popToShell(tester);
        await tester.pumpAndSettle();
      }
      await open(tester, const AdmissionsScreen());
      await back(tester);
      await open(tester, const NewApplicationScreen());
      await back(tester);
      for (final a in s.myApplications) {
        await open(tester, ApplicationScreen(appId: a.id));
        await back(tester);
      }

      final t = await start(tester, pTandin, afternoon: afternoon);
      final me = t.meAsStudent!;
      for (final page in [
        for (final a in t.assignmentsFor(me.sectionId)) AssignmentScreen(assignmentId: a.id, studentId: me.id),
        for (final d in t.releasedDiaryDays(me.id)) DiaryDayScreen(studentId: me.id, day: d),
        ProgressScreen(studentId: me.id),
        for (final term in t.resultTerms(me.id)) ReportCardScreen(studentId: me.id, termId: term.id),
      ]) {
        await open(tester, page);
        await back(tester);
      }
    });
  }

  testWidgets('a student hands in a file', (tester) async {
    final s = await start(tester, pTandin);
    s.goSection(HomeSection.studentWork);
    await tester.pumpAndSettle();
    expect(find.text('Water cycle poster'), findsWidgets);
    await open(tester, const AssignmentScreen(assignmentId: 'a-water', studentId: 'st-tandin'));
    expect(find.text('I have done it'), findsNothing);
    await tester.tap(find.text('Choose file'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Hand in 1 item'));
    await tester.pumpAndSettle();
    final sub = s.submission('a-water', 'st-tandin');
    expect((sub.status, sub.byId), (SubStatus.submitted, pTandin));
    expect(sub.files, ['scan_1.pdf']);
  });
}
