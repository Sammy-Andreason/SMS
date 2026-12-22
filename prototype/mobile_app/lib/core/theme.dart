import 'package:flutter/cupertino.dart' show CupertinoPageTransitionsBuilder;
import 'package:flutter/material.dart';
import 'package:google_fonts/google_fonts.dart';

/// Colours from the web prototype (prototype/index.html). White theme only.
class AppColors {
  static const bg = Color(0xFFFFFFFF); // cards, bars, sheets, dialogs, inputs
  static const page = Color(0xFFF6F8FA); // pale grey behind the white cards
  static const surface2 = Color(0xFFEBEEF1); // tracks and placeholders: darker than the page so they still show on it
  static const ink = Color(0xFF18212B);
  static const muted = Color(0xFF5A6672);
  static const line = Color(0xFFD9DFE3);
  static const brand = Color(0xFF00C4F8); // school blue: brand areas only
  static const accent = Color(0xFF0077A8); // buttons and links, white text stays readable
  static const accentSoft = Color(0xFFE2F7FE);
  static const saffron = Color(0xFFD99A00);
  static const saffronSoft = Color(0xFFFBF0D3);
  static const good = Color(0xFF2E7A4E);
  static const goodSoft = Color(0xFFE2F2E8);
  static const warn = Color(0xFFA86A12);
  static const warnSoft = Color(0xFFFBEFD9);
  static const bad = Color(0xFFB42318);
  static const badSoft = Color(0xFFFBE5E3);
  static const info = Color(0xFF2B5C8A);
  static const infoSoft = Color(0xFFE3EDF7);
}

/// Corner radii: inputs and small buttons [sm], cards [md], sheets, dialogs
/// and hero cards [lg], pills and chips [full].
abstract final class AppRadius {
  static const double sm = 8;
  static const double md = 12;
  static const double lg = 16;
  static const double full = 999;
}

/// The one type scale. Line heights 16/20/24/24/28/36.
abstract final class AppType {
  static const double xs = 12;
  static const double sm = 14;
  static const double md = 16;
  static const double lg = 18;
  static const double xl = 22;
  static const double xxl = 28;
  static const scale = [xs, sm, md, lg, xl, xxl];
  static const _lines = [16.0, 20.0, 24.0, 24.0, 28.0, 36.0];

  /// Line height as a multiplier for [size] (1.3 for sizes off the scale).
  static double height(double size) {
    final i = scale.indexOf(size);
    return i < 0 ? 1.3 : _lines[i] / size;
  }
}

/// Short, calm motion. Off when the phone asks for reduced motion.
abstract final class AppMotion {
  static const Duration normal = Duration(milliseconds: 250);
  static const Curve curve = Curves.easeOutCubic;

  static bool _off(BuildContext c) => MediaQuery.maybeDisableAnimationsOf(c) ?? false;
  static Duration duration(BuildContext c) => _off(c) ? Duration.zero : normal;
  static AnimationStyle sheet(BuildContext c) =>
      _off(c) ? const AnimationStyle(duration: Duration.zero, reverseDuration: Duration.zero) : const AnimationStyle(duration: normal, reverseDuration: Duration(milliseconds: 200), curve: curve);
}

/// Android pages fade and rise a little; iOS keeps its native slide and swipe back.
class _ProtoPageTransitions extends PageTransitionsBuilder {
  const _ProtoPageTransitions();
  @override
  Duration get transitionDuration => AppMotion.normal;
  @override
  Duration get reverseTransitionDuration => const Duration(milliseconds: 200);
  @override
  Widget buildTransitions<T>(PageRoute<T> route, BuildContext context, Animation<double> animation, Animation<double> secondaryAnimation, Widget child) {
    if (MediaQuery.maybeDisableAnimationsOf(context) ?? false) return child;
    final a = CurvedAnimation(parent: animation, curve: AppMotion.curve, reverseCurve: Curves.easeInCubic);
    return FadeTransition(
      opacity: a,
      child: SlideTransition(
        position: Tween(begin: const Offset(0, .03), end: Offset.zero).animate(a),
        child: child,
      ),
    );
  }
}

/// Tests turn this off: google_fonts would try to download fonts.
bool useGoogleFonts = true;

TextStyle _font(String family, TextStyle style) => useGoogleFonts ? GoogleFonts.getFont(family, textStyle: style) : style;

TextStyle display(double size, {FontWeight weight = FontWeight.w700, Color? color}) =>
    _font('Bricolage Grotesque', TextStyle(fontSize: size, fontWeight: weight, color: color ?? AppColors.ink, height: AppType.height(size)));

TextStyle _t(double size, [FontWeight weight = FontWeight.w400]) => TextStyle(fontSize: size, height: AppType.height(size), fontWeight: weight);

ThemeData buildTheme() {
  final base = ThemeData(
    useMaterial3: true,
    brightness: Brightness.light,
    colorScheme: ColorScheme.fromSeed(
      seedColor: AppColors.accent,
      brightness: Brightness.light,
      primary: AppColors.accent,
      onPrimary: Colors.white,
      surface: AppColors.bg,
      onSurface: AppColors.ink,
      error: AppColors.bad,
    ),
    scaffoldBackgroundColor: AppColors.page,
  );
  final scale = base.textTheme.copyWith(
    displayLarge: _t(AppType.xxl, FontWeight.w700),
    displayMedium: _t(AppType.xxl, FontWeight.w700),
    displaySmall: _t(AppType.xxl, FontWeight.w700),
    headlineLarge: _t(AppType.xxl, FontWeight.w700),
    headlineMedium: _t(AppType.xxl, FontWeight.w700),
    headlineSmall: _t(AppType.xl, FontWeight.w700),
    titleLarge: _t(AppType.xl, FontWeight.w600),
    titleMedium: _t(AppType.md, FontWeight.w600),
    titleSmall: _t(AppType.sm, FontWeight.w600),
    bodyLarge: _t(AppType.md),
    bodyMedium: _t(AppType.sm),
    bodySmall: _t(AppType.xs),
    labelLarge: _t(AppType.sm, FontWeight.w600),
    labelMedium: _t(AppType.xs, FontWeight.w600),
    labelSmall: _t(AppType.xs, FontWeight.w500),
  );
  final text = (useGoogleFonts ? GoogleFonts.figtreeTextTheme(scale) : scale).apply(bodyColor: AppColors.ink, displayColor: AppColors.ink);
  return base.copyWith(
    textTheme: text,
    appBarTheme: AppBarTheme(
      backgroundColor: AppColors.bg,
      foregroundColor: AppColors.ink,
      surfaceTintColor: Colors.transparent,
      elevation: 0,
      scrolledUnderElevation: 0,
      centerTitle: false,
      titleTextStyle: display(AppType.lg),
      shape: const Border(bottom: BorderSide(color: AppColors.line)),
    ),
    dividerTheme: const DividerThemeData(color: AppColors.line, space: 1, thickness: 1),
    cardTheme: CardThemeData(
      color: AppColors.bg,
      elevation: 0,
      margin: EdgeInsets.zero,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(AppRadius.md),
        side: const BorderSide(color: AppColors.line),
      ),
    ),
    filledButtonTheme: FilledButtonThemeData(
      style: FilledButton.styleFrom(
        backgroundColor: AppColors.accent,
        foregroundColor: Colors.white,
        minimumSize: const Size(48, 48),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(AppRadius.sm)),
        textStyle: _font('Figtree', TextStyle(fontWeight: FontWeight.w600, fontSize: AppType.md)),
      ),
    ),
    outlinedButtonTheme: OutlinedButtonThemeData(
      style: OutlinedButton.styleFrom(
        foregroundColor: AppColors.accent,
        minimumSize: const Size(48, 48),
        side: const BorderSide(color: AppColors.line),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(AppRadius.sm)),
        textStyle: _font('Figtree', TextStyle(fontWeight: FontWeight.w600, fontSize: AppType.md)),
      ),
    ),
    textButtonTheme: TextButtonThemeData(
      style: TextButton.styleFrom(
        foregroundColor: AppColors.accent,
        textStyle: _font('Figtree', TextStyle(fontWeight: FontWeight.w600, fontSize: AppType.sm)),
      ),
    ),
    inputDecorationTheme: InputDecorationTheme(
      filled: true,
      fillColor: AppColors.bg,
      isDense: true,
      contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 14),
      border: OutlineInputBorder(
        borderRadius: BorderRadius.circular(AppRadius.sm),
        borderSide: const BorderSide(color: AppColors.line),
      ),
      enabledBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(AppRadius.sm),
        borderSide: const BorderSide(color: AppColors.line),
      ),
      focusedBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(AppRadius.sm),
        borderSide: const BorderSide(color: AppColors.accent, width: 1.6),
      ),
      errorBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(AppRadius.sm),
        borderSide: const BorderSide(color: AppColors.bad),
      ),
      labelStyle: const TextStyle(color: AppColors.muted),
    ),
    navigationBarTheme: NavigationBarThemeData(
      backgroundColor: AppColors.bg,
      surfaceTintColor: Colors.transparent,
      indicatorColor: AppColors.accentSoft,
      height: 66,
      labelTextStyle: WidgetStateProperty.resolveWith(
        (s) => _font(
          'Figtree',
          TextStyle(
            fontSize: AppType.xs,
            fontWeight: s.contains(WidgetState.selected) ? FontWeight.w700 : FontWeight.w500,
            color: s.contains(WidgetState.selected) ? AppColors.accent : AppColors.muted,
          ),
        ),
      ),
      iconTheme: WidgetStateProperty.resolveWith((s) => IconThemeData(color: s.contains(WidgetState.selected) ? AppColors.accent : AppColors.muted)),
    ),
    chipTheme: base.chipTheme.copyWith(
      backgroundColor: AppColors.bg,
      selectedColor: AppColors.accentSoft,
      side: const BorderSide(color: AppColors.line),
      shape: const StadiumBorder(side: BorderSide(color: AppColors.line)),
      labelStyle: _font('Figtree', TextStyle(fontSize: AppType.sm, color: AppColors.ink)),
    ),
    segmentedButtonTheme: SegmentedButtonThemeData(
      style: SegmentedButton.styleFrom(
        selectedBackgroundColor: AppColors.accentSoft,
        selectedForegroundColor: AppColors.accent,
        backgroundColor: AppColors.bg,
        side: const BorderSide(color: AppColors.line),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(AppRadius.sm)),
      ),
    ),
    bottomSheetTheme: const BottomSheetThemeData(
      backgroundColor: AppColors.bg,
      modalBackgroundColor: AppColors.bg,
      surfaceTintColor: Colors.transparent,
      showDragHandle: true,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(AppRadius.lg))),
    ),
    dialogTheme: DialogThemeData(
      backgroundColor: AppColors.bg,
      surfaceTintColor: Colors.transparent,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(AppRadius.lg)),
    ),
    datePickerTheme: DatePickerThemeData(
      backgroundColor: AppColors.bg,
      surfaceTintColor: Colors.transparent,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(AppRadius.lg)),
    ),
    popupMenuTheme: const PopupMenuThemeData(color: AppColors.bg, surfaceTintColor: Colors.transparent),
    pageTransitionsTheme: const PageTransitionsTheme(
      builders: {
        TargetPlatform.android: _ProtoPageTransitions(),
        TargetPlatform.fuchsia: _ProtoPageTransitions(),
        TargetPlatform.linux: _ProtoPageTransitions(),
        TargetPlatform.windows: _ProtoPageTransitions(),
        TargetPlatform.iOS: CupertinoPageTransitionsBuilder(),
        TargetPlatform.macOS: CupertinoPageTransitionsBuilder(),
      },
    ),
    snackBarTheme: SnackBarThemeData(
      behavior: SnackBarBehavior.floating,
      backgroundColor: AppColors.ink,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(AppRadius.sm)),
    ),
  );
}
