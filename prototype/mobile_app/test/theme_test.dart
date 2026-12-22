import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:nps_app_prototype/core/models.dart';
import 'package:nps_app_prototype/core/sample_data.dart';
import 'package:nps_app_prototype/core/store.dart';
import 'package:nps_app_prototype/core/theme.dart';
import 'package:nps_app_prototype/core/widgets.dart';
import 'package:nps_app_prototype/main.dart';

/// Batch 3 (A7): the theme tidy-up. Pale page grey behind white cards, a
/// light blue tint for selection, one type scale, radii tokens, one empty
/// state and calm motion.
void main() {
  setUpAll(() => useGoogleFonts = false);

  BorderRadius radiusOf(ShapeBorder? s) => ((s as RoundedRectangleBorder).borderRadius as BorderRadius);

  group('tokens', () {
    test('the page is pale grey and cards stay white with a 1 px line and no shadow', () {
      final t = buildTheme();
      expect(AppColors.page, const Color(0xFFF6F8FA));
      expect(t.scaffoldBackgroundColor, AppColors.page);
      expect(t.cardTheme.color, AppColors.bg);
      expect(t.cardTheme.elevation, 0);
      final shape = t.cardTheme.shape as RoundedRectangleBorder;
      expect(shape.borderRadius, BorderRadius.circular(AppRadius.md));
      expect(shape.side, const BorderSide(color: AppColors.line));
    });

    test('app bar, navigation bar, sheets, dialogs and inputs are white so nothing vanishes on the grey', () {
      final t = buildTheme();
      expect(t.appBarTheme.backgroundColor, AppColors.bg);
      expect(t.navigationBarTheme.backgroundColor, AppColors.bg);
      expect(t.bottomSheetTheme.backgroundColor, AppColors.bg);
      expect(t.dialogTheme.backgroundColor, AppColors.bg);
      expect(t.inputDecorationTheme.fillColor, AppColors.bg);
      // The grey fill for tracks and placeholders must still show on the page.
      expect(AppColors.surface2, isNot(AppColors.page));
      expect(AppColors.surface2.computeLuminance(), lessThan(AppColors.page.computeLuminance() - .02));
    });

    test('selection uses the light blue tint', () {
      final t = buildTheme();
      expect(t.navigationBarTheme.indicatorColor, AppColors.accentSoft);
      expect(t.chipTheme.selectedColor, AppColors.accentSoft);
      final seg = t.segmentedButtonTheme.style!.backgroundColor!.resolve({WidgetState.selected});
      expect(seg, AppColors.accentSoft);
    });

    test('radii are 8 for inputs and buttons, 12 for cards, 16 for sheets and dialogs, full for chips', () {
      expect([AppRadius.sm, AppRadius.md, AppRadius.lg], [8, 12, 16]);
      final t = buildTheme();
      expect((t.inputDecorationTheme.border as OutlineInputBorder).borderRadius, BorderRadius.circular(AppRadius.sm));
      expect(radiusOf(t.filledButtonTheme.style!.shape!.resolve({})), BorderRadius.circular(AppRadius.sm));
      expect(radiusOf(t.outlinedButtonTheme.style!.shape!.resolve({})), BorderRadius.circular(AppRadius.sm));
      expect(radiusOf(t.bottomSheetTheme.shape), const BorderRadius.vertical(top: Radius.circular(AppRadius.lg)));
      expect(radiusOf(t.dialogTheme.shape), BorderRadius.circular(AppRadius.lg));
      expect(t.chipTheme.shape, isA<StadiumBorder>());
    });

    test('one type scale 12/14/16/18/22/28 with line heights 16/20/24/24/28/36', () {
      expect(AppType.scale, [12, 14, 16, 18, 22, 28]);
      final tt = buildTheme().textTheme;
      expect(tt.bodySmall!.fontSize, 12);
      expect(tt.bodyMedium!.fontSize, 14);
      expect(tt.bodyLarge!.fontSize, 16);
      expect(tt.titleMedium!.fontSize, 16);
      expect(tt.titleLarge!.fontSize, 22);
      expect(tt.headlineSmall!.fontSize, 22);
      expect(tt.headlineMedium!.fontSize, 28);
      expect(tt.bodyMedium!.height! * 14, closeTo(20, .01));
      expect(display(AppType.lg).height! * 18, closeTo(24, .01));
      expect(display(AppType.xxl).height! * 28, closeTo(36, .01));
      expect(buildTheme().appBarTheme.titleTextStyle!.fontSize, AppType.lg);
    });

    test('no screen uses a font size outside the scale', () {
      final allowed = {
        for (final v in AppType.scale) ...[v.toString(), v.toInt().toString()],
      };
      final bad = <String>[];
      final literal = RegExp(r'(?:fontSize: |display\(|Muted\([^;]*?size: )(\d+(?:\.\d+)?)\b');
      for (final f in Directory('lib').listSync(recursive: true).whereType<File>().where((f) => f.path.endsWith('.dart'))) {
        final lines = f.readAsLinesSync();
        for (var i = 0; i < lines.length; i++) {
          for (final m in literal.allMatches(lines[i])) {
            if (!allowed.contains(m.group(1))) bad.add('${f.path}:${i + 1} ${m.group(0)}');
          }
        }
      }
      expect(bad, isEmpty);
    });
  });

  group('motion', () {
    testWidgets('page and sheet motion is 200 to 300 ms with easeOutCubic, and off when the phone asks', (tester) async {
      late Duration normal;
      late Duration reduced;
      late AnimationStyle sheet;
      late AnimationStyle sheetReduced;
      await tester.pumpWidget(
        MaterialApp(
          home: Builder(
            builder: (c) {
              normal = AppMotion.duration(c);
              sheet = AppMotion.sheet(c);
              return MediaQuery(
                data: MediaQuery.of(c).copyWith(disableAnimations: true),
                child: Builder(
                  builder: (c2) {
                    reduced = AppMotion.duration(c2);
                    sheetReduced = AppMotion.sheet(c2);
                    return const SizedBox();
                  },
                ),
              );
            },
          ),
        ),
      );
      expect(normal.inMilliseconds, inInclusiveRange(200, 300));
      expect(AppMotion.curve, Curves.easeOutCubic);
      expect(sheet.curve, Curves.easeOutCubic);
      expect(sheet.duration!.inMilliseconds, inInclusiveRange(200, 300));
      expect(reduced, Duration.zero);
      expect(sheetReduced.duration, Duration.zero);
    });

    testWidgets('with animations off a pushed page shows on the next frame', (tester) async {
      await tester.pumpWidget(
        MediaQuery(
          data: const MediaQueryData(disableAnimations: true),
          child: MaterialApp(
            theme: buildTheme(),
            home: Builder(
              builder: (c) => TextButton(
                onPressed: () => push(c, const Scaffold(body: Text('Second'))),
                child: const Text('Go'),
              ),
            ),
          ),
        ),
      );
      await tester.tap(find.text('Go'));
      await tester.pump();
      await tester.pump();
      expect(find.text('Second'), findsOneWidget);
      expect(tester.binding.hasScheduledFrame, isFalse);
    });
  });

  group('empty state', () {
    testWidgets('shows a large icon on the light blue tint, a title, one sentence and one action', (tester) async {
      var tapped = 0;
      await tester.pumpWidget(
        MaterialApp(
          theme: buildTheme(),
          home: Scaffold(
            body: EmptyState('No payslips yet', message: 'Payslips show up here each month.', icon: Icons.receipt_long_outlined, actionLabel: 'Refresh', onAction: () => tapped++),
          ),
        ),
      );
      expect(find.text('No payslips yet'), findsOneWidget);
      expect(find.text('Payslips show up here each month.'), findsOneWidget);
      final icon = tester.widget<Icon>(find.byIcon(Icons.receipt_long_outlined));
      expect(icon.size, greaterThanOrEqualTo(32));
      final tint = find.ancestor(of: find.byIcon(Icons.receipt_long_outlined), matching: find.byType(Container)).first;
      expect((tester.widget<Container>(tint).decoration as BoxDecoration).color, AppColors.accentSoft);
      await tester.tap(find.text('Refresh'));
      expect(tapped, 1);
    });

    testWidgets('has no button when no action is given', (tester) async {
      await tester.pumpWidget(
        MaterialApp(
          theme: buildTheme(),
          home: const Scaffold(body: EmptyState('Nothing here')),
        ),
      );
      expect(find.text('Nothing here'), findsOneWidget);
      expect(find.byType(TextButton), findsNothing);
      expect(find.byType(FilledButton), findsNothing);
    });
  });

  testWidgets('the librarian clears a search that found nothing from the empty state', (tester) async {
    tester.view.physicalSize = const Size(390 * 3, 844 * 3);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);
    final s = ProtoStore();
    await tester.pumpWidget(PrototypeApp(store: s));
    s.signIn(pUgyen);
    s.goSection(HomeSection.librarianBooks);
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('book-search')), 'zzzz no such book');
    await tester.pumpAndSettle();
    expect(find.text('No book matches your search'), findsOneWidget);
    await tester.tap(find.text('Clear search'));
    await tester.pumpAndSettle();
    expect(find.text('No book matches your search'), findsNothing);
    expect(tester.widget<TextField>(find.byKey(const Key('book-search'))).controller!.text, isEmpty);
    expect(find.byType(RowTile), findsWidgets);
  });

  testWidgets('the running app paints the pale grey page behind the sign-in screen', (tester) async {
    tester.view.physicalSize = const Size(390 * 3, 844 * 3);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(PrototypeApp(store: ProtoStore()));
    await tester.pumpAndSettle();
    final ctx = tester.element(find.byType(Scaffold).first);
    expect(Theme.of(ctx).scaffoldBackgroundColor, AppColors.page);
  });
}
