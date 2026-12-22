import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:nps_app_prototype/core/models.dart';
import 'package:nps_app_prototype/core/sample_data.dart';
import 'package:nps_app_prototype/core/store.dart';
import 'package:nps_app_prototype/core/theme.dart';
import 'package:nps_app_prototype/core/widgets.dart';
import 'package:nps_app_prototype/features/parent/child_leave_screens.dart';
import 'package:nps_app_prototype/features/parent/family_widgets.dart';
import 'package:nps_app_prototype/features/parent/guardian_screens.dart';
import 'package:nps_app_prototype/features/shell/home_shell.dart';
import 'package:nps_app_prototype/features/shell/inbox_screen.dart';
import 'package:nps_app_prototype/features/shell/sections.dart';
import 'package:nps_app_prototype/features/shell/settings_tab.dart';
import 'package:nps_app_prototype/main.dart';

import 'nav.dart';

/// Signs in as every persona and taps every Home button they have, then
/// opens Notifications and Settings, morning and afternoon, online and
/// offline. Fails on any exception or overflow during build.
void main() {
  useGoogleFonts = false;

  const personas = [pPema, pKarma, pTshewang, pTandin, pUgyen, pNamgay, pDechen, pRinzin];

  for (final id in personas) {
    for (final afternoon in [false, true]) {
      testWidgets('every Home button and tab renders for $id (${afternoon ? 'afternoon' : 'morning'})', (tester) async {
        tester.view.physicalSize = const Size(390 * 3, 844 * 3);
        tester.view.devicePixelRatio = 3;
        addTearDown(tester.view.reset);

        final store = ProtoStore();
        await tester.pumpWidget(PrototypeApp(store: store));
        store.setAfternoon(afternoon);
        store.signIn(id);
        await tester.pumpAndSettle();

        final list = find.byWidgetPredicate((w) => w is Scrollable && w.axisDirection == AxisDirection.down).last;
        for (final (role, sections) in homeGroups(store, id)) {
          for (final x in sections) {
            final button = find.byKey(ValueKey('home-${x.name}'));
            await tester.scrollUntilVisible(button, 200, scrollable: list);
            await tester.tap(button);
            await tester.pumpAndSettle();
            expect(tester.takeException(), isNull, reason: '$id ${role.name} ${x.name}');
            expect(sectionShown(x), findsOneWidget, reason: '$id ${x.name}');
            // Every facilitator has a class to write the diary for, a covered one included.
            if (x == HomeSection.facilitatorDiary) expect(find.text('You have no classes this year'), findsNothing, reason: '$id diary');
            await tester.tap(find.byType(BackButton));
            await tester.pumpAndSettle();
            expect(find.byType(HomeTab), findsOneWidget);
          }
        }
        for (final tab in ['Notifications', 'Settings', 'Home']) {
          await tapShellTab(tester, tab);
          expect(tester.takeException(), isNull, reason: '$id $tab');
        }
        expect(find.byType(InboxTab), findsNothing);
        await tapShellTab(tester, 'Notifications');
        expect(find.byType(InboxTab), findsOneWidget);
        await tapShellTab(tester, 'Settings');
        expect(find.byType(SettingsTab), findsOneWidget);
        await tapShellTab(tester, 'Home');
        // Batch 2 screens for each child: leave asked by parents, parents and guardians.
        for (final k in store.childrenOf(id, store.schoolId)) {
          for (final page in <Widget>[AskLeaveScreen(studentId: k.id), GuardiansScreen(studentId: k.id), AskGuardianScreen(studentId: k.id)]) {
            push(shellContext(tester), page);
            await tester.pumpAndSettle();
            expect(tester.takeException(), isNull, reason: '$id $page ${k.id}');
            Navigator.of(tester.element(find.byWidget(page))).pop();
            await tester.pumpAndSettle();
          }
        }
        // Batch 4: for a parent of two, the child sheet.
        if (store.childrenOf(id, store.schoolId).length > 1) {
          await goSection(tester, store, HomeSection.parentFees);
          showChildSheet(shellContext(tester));
          await tester.pumpAndSettle();
          expect(tester.takeException(), isNull, reason: '$id child sheet');
          Navigator.of(tester.element(find.byKey(const ValueKey('child-sheet')))).pop();
          await tester.pumpAndSettle();
        }
        popToShell(tester);
        store.setOnline(false);
        await tester.pumpAndSettle();
        expect(tester.takeException(), isNull);
        for (final tab in ['Notifications', 'Settings', 'Home']) {
          await tapShellTab(tester, tab);
          expect(tester.takeException(), isNull, reason: '$id $tab offline');
        }
      });
    }
  }
}
