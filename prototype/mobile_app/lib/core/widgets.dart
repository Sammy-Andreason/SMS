import 'package:flutter/material.dart';

import 'format.dart';
import 'store.dart';
import 'theme.dart';

/// Page scaffold used by every pushed screen. [stage] is the roadmap stage the
/// screen ships in (ROADMAP v3), shown as a small tag so reviewers know.
class ProtoPage extends StatelessWidget {
  const ProtoPage({super.key, required this.title, required this.stage, required this.children, this.actions, this.bottom, this.fab, this.padding});
  final String title;
  final int stage;
  final List<Widget> children;
  final List<Widget>? actions;
  final Widget? bottom; // sticky bottom bar (e.g. a Save button)
  final Widget? fab;
  final EdgeInsets? padding;

  @override
  Widget build(BuildContext context) {
    final frame = context.dependOnInheritedWidgetOfExactType<SectionFrame>();
    return Scaffold(
      appBar: AppBar(title: Text(frame?.title ?? title), actions: [...?actions, StageTag(stage), const SizedBox(width: 12)]),
      floatingActionButton: fab,
      body: Column(
        children: [
          const OfflineBanner(),
          Expanded(
            child: ListView(padding: padding ?? const EdgeInsets.fromLTRB(16, 8, 16, 32), children: _spaced([?frame?.header, ...children])),
          ),
          if (bottom != null)
            // White right down to the home indicator, so no grey strip shows under it.
            Container(
              width: double.infinity,
              alignment: Alignment.center,
              decoration: const BoxDecoration(
                border: Border(top: BorderSide(color: AppColors.line)),
                color: AppColors.bg,
              ),
              child: SafeArea(
                top: false,
                child: Padding(padding: const EdgeInsets.fromLTRB(16, 10, 16, 10), child: bottom),
              ),
            ),
        ],
      ),
    );
  }
}

/// Set by a Home section that shows an existing page as its screen: the page
/// takes this [title] and puts [header] (the child pill) above its content.
/// Pages pushed from it are new routes and do not see it.
class SectionFrame extends InheritedWidget {
  const SectionFrame({super.key, required this.title, this.header, required super.child});
  final String title;
  final Widget? header;
  @override
  bool updateShouldNotify(SectionFrame old) => old.title != title || old.header != header;
}

/// Body of a section or a shell tab (the shell owns the app bar).
class TabBody extends StatelessWidget {
  const TabBody({super.key, required this.children, this.onRefresh});
  final List<Widget> children;
  final Future<void> Function()? onRefresh;
  @override
  Widget build(BuildContext context) {
    final list = ListView(padding: const EdgeInsets.fromLTRB(16, 8, 16, 32), children: _spaced(children));
    return onRefresh == null ? list : RefreshIndicator(onRefresh: onRefresh!, child: list);
  }
}

List<Widget> _spaced(List<Widget> c) => [
  for (var i = 0; i < c.length; i++) ...[if (i > 0) const SizedBox(height: 12), c[i]],
];

class StageTag extends StatelessWidget {
  const StageTag(this.stage, {super.key});
  final int stage;
  @override
  Widget build(BuildContext context) => Tooltip(
    message: 'Ships in roadmap stage $stage',
    child: Container(
      padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 1),
      decoration: BoxDecoration(
        border: Border.all(color: AppColors.line),
        borderRadius: BorderRadius.circular(4),
      ),
      child: Text(
        'S$stage',
        style: const TextStyle(fontSize: AppType.xs, height: 1.34, color: AppColors.muted, fontFeatures: [FontFeature.tabularFigures()]),
      ),
    ),
  );
}

/// Shown at the top of every screen while the phone is offline.
class OfflineBanner extends StatelessWidget {
  const OfflineBanner({super.key});
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    if (s.online) return const SizedBox.shrink();
    return Container(
      width: double.infinity,
      color: AppColors.warnSoft,
      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
      child: Text(
        s.pending.isEmpty
            ? 'No connection. Attendance still works and is sent when you are back online.'
            : 'No connection. ${plural(s.pending.length, 'record')} saved on this phone, waiting to send.',
        style: const TextStyle(color: AppColors.warn, fontSize: 14, fontWeight: FontWeight.w600),
      ),
    );
  }
}

/// A bordered card. [accent] colours the border (warn, bad, good).
class ProtoCard extends StatelessWidget {
  const ProtoCard({super.key, required this.child, this.onTap, this.accent, this.padding = const EdgeInsets.all(14), this.color});
  final Widget child;
  final VoidCallback? onTap;
  final Color? accent;
  final EdgeInsets padding;
  final Color? color;
  @override
  Widget build(BuildContext context) => Material(
    color: color ?? AppColors.bg,
    shape: RoundedRectangleBorder(
      borderRadius: BorderRadius.circular(AppRadius.md),
      side: BorderSide(color: accent ?? AppColors.line, width: accent == null ? 1 : 1.4),
    ),
    clipBehavior: Clip.antiAlias,
    child: InkWell(
      onTap: onTap,
      child: Padding(padding: padding, child: child),
    ),
  );
}

enum Tone { good, warn, bad, info, mute, accent }

extension ToneColors on Tone {
  Color get fg => switch (this) {
    Tone.good => AppColors.good,
    Tone.warn => AppColors.warn,
    Tone.bad => AppColors.bad,
    Tone.info => AppColors.info,
    Tone.mute => AppColors.muted,
    Tone.accent => AppColors.accent,
  };
  Color get bg => switch (this) {
    Tone.good => AppColors.goodSoft,
    Tone.warn => AppColors.warnSoft,
    Tone.bad => AppColors.badSoft,
    Tone.info => AppColors.infoSoft,
    Tone.mute => AppColors.surface2,
    Tone.accent => AppColors.accentSoft,
  };
}

class Pill extends StatelessWidget {
  const Pill(this.text, {super.key, this.tone = Tone.mute, this.icon});
  final String text;
  final Tone tone;
  final IconData? icon;
  @override
  Widget build(BuildContext context) => Container(
    padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 3),
    decoration: BoxDecoration(color: tone.bg, borderRadius: BorderRadius.circular(AppRadius.full)),
    child: Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        if (icon != null) ...[Icon(icon, size: 13, color: tone.fg), const SizedBox(width: 4)],
        Flexible(
          child: Text(
            text,
            overflow: TextOverflow.ellipsis,
            style: TextStyle(color: tone.fg, fontSize: AppType.xs, height: 1.34, fontWeight: FontWeight.w600),
          ),
        ),
      ],
    ),
  );
}

/// Small uppercase label above a group.
class Eyebrow extends StatelessWidget {
  const Eyebrow(this.text, {super.key, this.color});
  final String text;
  final Color? color;
  @override
  Widget build(BuildContext context) => Text(
    text.toUpperCase(),
    style: TextStyle(fontSize: 12, letterSpacing: .8, fontWeight: FontWeight.w700, color: color ?? AppColors.accent),
  );
}

/// Heading for a group of cards, with an optional action on the right.
class SectionHeader extends StatelessWidget {
  const SectionHeader(this.title, {super.key, this.action, this.onAction, this.subtitle});
  final String title;
  final String? subtitle;
  final String? action;
  final VoidCallback? onAction;
  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(top: 8),
    child: Row(
      crossAxisAlignment: CrossAxisAlignment.end,
      children: [
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(title, style: display(18)),
              if (subtitle != null) Text(subtitle!, style: const TextStyle(color: AppColors.muted, fontSize: 14)),
            ],
          ),
        ),
        if (action != null) TextButton(onPressed: onAction, child: Text(action!)),
      ],
    ),
  );
}

class Muted extends StatelessWidget {
  const Muted(this.text, {super.key, this.size = AppType.sm, this.maxLines});
  final String text;
  final double size;
  final int? maxLines;
  @override
  Widget build(BuildContext context) => Text(
    text,
    maxLines: maxLines,
    overflow: maxLines == null ? null : TextOverflow.ellipsis,
    style: TextStyle(color: AppColors.muted, fontSize: size),
  );
}

class Avatar extends StatelessWidget {
  const Avatar(this.name, {super.key, this.size = 40, this.tone = Tone.accent});
  final String name;
  final double size;
  final Tone tone;
  @override
  Widget build(BuildContext context) => Container(
    width: size,
    height: size,
    alignment: Alignment.center,
    decoration: BoxDecoration(color: tone.bg, shape: BoxShape.circle),
    child: Text(
      initials(name),
      style: TextStyle(color: tone.fg, fontWeight: FontWeight.w700, fontSize: size * .36),
    ),
  );
}

class SchoolLogo extends StatelessWidget {
  const SchoolLogo({super.key, this.size = 40, this.asset});
  final double size;
  final String? asset;
  @override
  Widget build(BuildContext context) => Container(
    width: size,
    height: size,
    decoration: BoxDecoration(
      shape: BoxShape.circle,
      color: Colors.white,
      border: Border.all(color: AppColors.line),
    ),
    clipBehavior: Clip.antiAlias,
    child: asset == null ? Icon(Icons.school_outlined, size: size * .55, color: AppColors.accent) : Image.asset(asset!, fit: BoxFit.contain),
  );
}

/// A big number with a label, for summary rows.
class StatTile extends StatelessWidget {
  const StatTile({super.key, required this.value, required this.label, this.tone, this.onTap});
  final String value;
  final String label;
  final Tone? tone;
  final VoidCallback? onTap;
  @override
  Widget build(BuildContext context) => ProtoCard(
    onTap: onTap,
    padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(value, style: display(22, color: tone?.fg ?? AppColors.ink)),
        Text(label, style: const TextStyle(fontSize: 12, color: AppColors.muted)),
      ],
    ),
  );
}

/// A row of [StatTile]s that share the width.
class StatRow extends StatelessWidget {
  const StatRow(this.tiles, {super.key});
  final List<Widget> tiles;
  @override
  Widget build(BuildContext context) => Row(
    children: [
      for (var i = 0; i < tiles.length; i++) ...[if (i > 0) const SizedBox(width: 8), Expanded(child: tiles[i])],
    ],
  );
}

/// Label and value on one line.
class KV extends StatelessWidget {
  const KV(this.k, this.v, {super.key, this.bold = false});
  final String k;
  final String v;
  final bool bold;
  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 3),
    child: Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Expanded(
          child: Text(k, style: const TextStyle(color: AppColors.muted)),
        ),
        const SizedBox(width: 12),
        Flexible(
          child: Text(
            v,
            textAlign: TextAlign.right,
            style: TextStyle(fontWeight: bold ? FontWeight.w700 : FontWeight.w500, fontFeatures: const [FontFeature.tabularFigures()]),
          ),
        ),
      ],
    ),
  );
}

/// A tappable list row inside a card list.
class RowTile extends StatelessWidget {
  const RowTile({super.key, required this.title, this.subtitle, this.leading, this.trailing, this.onTap});
  final String title;
  final String? subtitle;
  final Widget? leading;
  final Widget? trailing;
  final VoidCallback? onTap;
  @override
  Widget build(BuildContext context) => InkWell(
    onTap: onTap,
    child: Padding(
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 11),
      child: Row(
        children: [
          if (leading != null) ...[leading!, const SizedBox(width: 12)],
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(title, style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 16)),
                if (subtitle != null) Padding(padding: const EdgeInsets.only(top: 1), child: Muted(subtitle!, size: 12)),
              ],
            ),
          ),
          if (trailing != null) ...[const SizedBox(width: 8), trailing!],
          if (onTap != null && trailing == null) const Icon(Icons.chevron_right, color: AppColors.muted),
        ],
      ),
    ),
  );
}

/// A card holding [RowTile]s separated by dividers.
class ListCard extends StatelessWidget {
  const ListCard(this.rows, {super.key});
  final List<Widget> rows;
  @override
  Widget build(BuildContext context) => ProtoCard(
    padding: EdgeInsets.zero,
    child: Column(
      children: [
        for (var i = 0; i < rows.length; i++) ...[if (i > 0) const Divider(height: 1), rows[i]],
      ],
    ),
  );
}

/// What an empty list shows: a large icon on the light blue tint, a one line
/// [title], an optional sentence and an optional single action.
class EmptyState extends StatelessWidget {
  const EmptyState(this.title, {super.key, this.message, this.icon = Icons.inbox_outlined, this.actionLabel, this.onAction, this.compact = false});
  final String title;
  final String? message;
  final IconData icon;
  final String? actionLabel;
  final VoidCallback? onAction;

  /// Smaller, for a sub-section of a page that has other content around it.
  final bool compact;
  @override
  Widget build(BuildContext context) => Padding(
    padding: EdgeInsets.symmetric(vertical: compact ? 8 : 24, horizontal: 16),
    child: Column(
      children: [
        Container(
          width: compact ? 44 : 64,
          height: compact ? 44 : 64,
          alignment: Alignment.center,
          decoration: const BoxDecoration(color: AppColors.accentSoft, shape: BoxShape.circle),
          child: Icon(icon, size: compact ? 22 : 32, color: AppColors.accent),
        ),
        SizedBox(height: compact ? 8 : 12),
        Text(
          title,
          textAlign: TextAlign.center,
          style: const TextStyle(fontSize: AppType.md, fontWeight: FontWeight.w600),
        ),
        if (message != null) ...[
          const SizedBox(height: 4),
          Text(
            message!,
            textAlign: TextAlign.center,
            style: const TextStyle(color: AppColors.muted, fontSize: AppType.sm),
          ),
        ],
        if (actionLabel != null && onAction != null) ...[const SizedBox(height: 12), OutlinedButton(onPressed: onAction, child: Text(actionLabel!))],
      ],
    ),
  );
}

/// Shown to every staff member who can see a student with an allergy. Only
/// the principal and the class facilitator see the details.
class AllergyFlag extends StatelessWidget {
  const AllergyFlag({super.key, this.details});
  final String? details;
  @override
  Widget build(BuildContext context) => Tooltip(
    message: details ?? 'Has an allergy. Ask the class facilitator for details.',
    child: const Pill('Allergy', tone: Tone.bad, icon: Icons.warning_amber_rounded),
  );
}

/// A grey box standing in for a photo or screenshot.
class PhotoPlaceholder extends StatelessWidget {
  const PhotoPlaceholder({super.key, this.label = 'Photo', this.height = 90, this.width = 90, this.icon = Icons.image_outlined});
  final String label;
  final double height;
  final double width;
  final IconData icon;
  @override
  Widget build(BuildContext context) => Container(
    width: width,
    height: height,
    decoration: BoxDecoration(
      color: AppColors.surface2,
      borderRadius: BorderRadius.circular(AppRadius.sm),
      border: Border.all(color: AppColors.line),
    ),
    child: Column(
      mainAxisAlignment: MainAxisAlignment.center,
      children: [
        Icon(icon, color: AppColors.muted),
        const SizedBox(height: 4),
        Text(
          label,
          style: const TextStyle(fontSize: 12, color: AppColors.muted),
          textAlign: TextAlign.center,
        ),
      ],
    ),
  );
}

/// An inline note box (info, warn, good, bad).
class Note extends StatelessWidget {
  const Note(this.text, {super.key, this.tone = Tone.info, this.icon});
  final String text;
  final Tone tone;
  final IconData? icon;
  @override
  Widget build(BuildContext context) => Container(
    padding: const EdgeInsets.all(12),
    decoration: BoxDecoration(color: tone.bg, borderRadius: BorderRadius.circular(AppRadius.sm)),
    child: Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Icon(icon ?? Icons.info_outline, size: 18, color: tone.fg),
        const SizedBox(width: 8),
        Expanded(
          child: Text(text, style: TextStyle(color: tone.fg, fontSize: 14)),
        ),
      ],
    ),
  );
}

/// A labelled text field with an inline error.
class Field extends StatelessWidget {
  const Field({super.key, required this.label, required this.controller, this.error, this.hint, this.keyboard, this.maxLines = 1, this.onChanged, this.prefix});
  final String label;
  final TextEditingController controller;
  final String? error;
  final String? hint;
  final TextInputType? keyboard;
  final int maxLines;
  final ValueChanged<String>? onChanged;
  final String? prefix;
  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.start,
    children: [
      Text(label, style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 14)),
      const SizedBox(height: 6),
      TextField(
        controller: controller,
        keyboardType: keyboard,
        maxLines: maxLines,
        onChanged: onChanged,
        decoration: InputDecoration(hintText: hint, errorText: error, prefixText: prefix, errorMaxLines: 3),
      ),
    ],
  );
}

/// A labelled dropdown.
class Picker<T> extends StatelessWidget {
  const Picker({super.key, required this.label, required this.value, required this.items, required this.onChanged, this.error});
  final String label;
  final T? value;
  final Map<T, String> items;
  final ValueChanged<T?> onChanged;
  final String? error;
  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.start,
    children: [
      Text(label, style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 14)),
      const SizedBox(height: 6),
      DropdownButtonFormField<T>(
        initialValue: value,
        isExpanded: true,
        items: [
          for (final e in items.entries)
            DropdownMenuItem(
              value: e.key,
              child: Text(e.value, overflow: TextOverflow.ellipsis),
            ),
        ],
        onChanged: onChanged,
        decoration: InputDecoration(errorText: error),
      ),
    ],
  );
}

void toast(BuildContext context, String text) {
  ScaffoldMessenger.of(context)
    ..hideCurrentSnackBar()
    ..showSnackBar(SnackBar(content: Text(text)));
}

Future<T?> push<T>(BuildContext context, Widget page) => Navigator.of(context).push<T>(ProtoRoute<T>(context, builder: (_) => page));

/// A page route that keeps the platform transition (iOS swipe back) but
/// shows the page at once when the phone asks for reduced motion.
class ProtoRoute<T> extends MaterialPageRoute<T> {
  ProtoRoute(BuildContext context, {required super.builder}) : _still = AppMotion.duration(context) == Duration.zero;
  final bool _still;
  @override
  Duration get transitionDuration => _still ? Duration.zero : super.transitionDuration;
  @override
  Duration get reverseTransitionDuration => _still ? Duration.zero : super.reverseTransitionDuration;
}

/// Every bottom sheet goes through here: white, 16 px top corners, calm motion.
Future<T?> showSheet<T>({required BuildContext context, required WidgetBuilder builder, bool isScrollControlled = false}) =>
    showModalBottomSheet<T>(context: context, isScrollControlled: isScrollControlled, sheetAnimationStyle: AppMotion.sheet(context), builder: builder);

/// A yes/no question in a bottom sheet. Returns true on confirm.
Future<bool> confirmSheet(BuildContext context, {required String title, required String body, required String confirm, bool danger = false}) async {
  final ok = await showSheet<bool>(
    context: context,
    builder: (c) => SafeArea(
      child: Padding(
        padding: const EdgeInsets.fromLTRB(20, 0, 20, 16),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(title, style: display(18)),
            const SizedBox(height: 8),
            Text(body, style: const TextStyle(color: AppColors.muted)),
            const SizedBox(height: 18),
            FilledButton(
              style: danger ? FilledButton.styleFrom(backgroundColor: AppColors.bad) : null,
              onPressed: () => Navigator.pop(c, true),
              child: Text(confirm),
            ),
            const SizedBox(height: 8),
            OutlinedButton(onPressed: () => Navigator.pop(c, false), child: const Text('Cancel')),
          ],
        ),
      ),
    ),
  );
  return ok ?? false;
}

/// Asks for a short text (a reason, a note). Returns null on cancel.
Future<String?> textSheet(BuildContext context, {required String title, required String label, String confirm = 'Send', bool required = true, String? initial}) {
  final c = TextEditingController(text: initial);
  String? err;
  return showSheet<String>(
    context: context,
    isScrollControlled: true,
    builder: (ctx) => StatefulBuilder(
      builder: (ctx, set) => Padding(
        padding: EdgeInsets.fromLTRB(20, 0, 20, 16 + MediaQuery.of(ctx).viewInsets.bottom),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(title, style: display(18)),
            const SizedBox(height: 12),
            Field(label: label, controller: c, maxLines: 3, error: err),
            const SizedBox(height: 14),
            FilledButton(
              onPressed: () {
                if (required && c.text.trim().isEmpty) {
                  set(() => err = 'Please write something first.');
                  return;
                }
                Navigator.pop(ctx, c.text.trim());
              },
              child: Text(confirm),
            ),
          ],
        ),
      ),
    ),
  );
}

/// Blocks an action that needs the internet while offline. Returns true if online.
bool needOnline(BuildContext context) {
  if (context.storeRead.online) return true;
  toast(context, 'You are offline. This needs a connection.');
  return false;
}
