import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:nps_app_prototype/core/models.dart';
import 'package:nps_app_prototype/core/store.dart';
import 'package:nps_app_prototype/features/shell/home_shell.dart';

/// Test helpers for the three-tab shell and its Home sections.

/// Back to the shell (Home, Notifications or Settings), closing every screen on top.
void popToShell(WidgetTester tester) => tester.state<NavigatorState>(find.byType(Navigator, skipOffstage: false).first).popUntil((r) => r.isFirst);

/// Opens [x] from the shell, as its Home button does.
Future<void> goSection(WidgetTester tester, ProtoStore s, HomeSection x) async {
  s.goSection(x);
  await tester.pumpAndSettle();
}

/// The open section's screen.
Finder sectionShown(HomeSection x) => find.byKey(ValueKey('section-${x.name}'));

/// A context under the app's navigator, for pushing pages, even with a section on top.
BuildContext shellContext(WidgetTester tester) => tester.element(find.byType(HomeShell, skipOffstage: false));

/// Taps a bottom tab, after going back to the shell.
Future<void> tapShellTab(WidgetTester tester, String label) async {
  popToShell(tester);
  await tester.pumpAndSettle();
  await tester.tap(find.descendant(of: find.byType(NavigationBar), matching: find.text(label)));
  await tester.pumpAndSettle();
}
