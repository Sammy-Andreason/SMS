import 'package:flutter/material.dart';
import 'package:flutter/scheduler.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import 'inbox_screen.dart';
import 'sections.dart';
import 'settings_tab.dart';

/// After sign-in: three bottom tabs for everyone (Home, Notifications,
/// Settings). Home is a grid of buttons, one group per role the person holds;
/// each button opens its section as a full screen. There is no role or school
/// switching in the app.
class HomeShell extends StatefulWidget {
  const HomeShell({super.key});

  @override
  State<HomeShell> createState() => _HomeShellState();
}

class _HomeShellState extends State<HomeShell> {
  ProtoStore? _store;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final s = context.storeRead;
    if (s == _store) return;
    _store?.removeListener(_onStore);
    _store = s..addListener(_onStore);
    _onStore();
  }

  @override
  void dispose() {
    _store?.removeListener(_onStore);
    super.dispose();
  }

  /// A section asked for by a notice, `SECTION=` or [ProtoStore.goSection]:
  /// back to the shell, then the section, then the notice's screen on top.
  void _onStore() {
    if (!(_store?.hasOpening ?? false)) return;
    SchedulerBinding.instance.addPostFrameCallback((_) {
      if (!mounted) return;
      final t = _store!.takeOpening();
      if (t == null) return;
      final nav = Navigator.of(context)..popUntil((r) => r.isFirst);
      nav.push(ProtoRoute(nav.context, builder: (_) => SectionScreen(t.section)));
      final page = notifPage(t);
      if (page != null) nav.push(ProtoRoute(nav.context, builder: (_) => page));
    });
    SchedulerBinding.instance.ensureVisualUpdate();
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final tab = s.shellTab;
    final PreferredSizeWidget appBar = switch (tab) {
      ShellTab.home => AppBar(titleSpacing: 12, title: const _SchoolTitle(), actions: const [StageTag(2), SizedBox(width: 12)], bottom: _brandLine),
      ShellTab.notifications => AppBar(
        title: const Text('Notifications'),
        actions: [
          if (s.unreadCount > 0) TextButton(onPressed: s.markAllRead, child: const Text('Mark all read')),
          const StageTag(2),
          const SizedBox(width: 12),
        ],
        bottom: _brandLine,
      ),
      ShellTab.settings => AppBar(title: const Text('Settings'), actions: const [StageTag(2), SizedBox(width: 12)], bottom: _brandLine),
    };
    return Scaffold(
      appBar: appBar,
      body: Column(
        children: [
          const OfflineBanner(),
          Expanded(
            child: KeyedSubtree(
              key: ValueKey('shell-${tab.name}'),
              child: switch (tab) {
                ShellTab.home => const HomeTab(),
                ShellTab.notifications => const InboxTab(),
                ShellTab.settings => const SettingsTab(),
              },
            ),
          ),
        ],
      ),
      bottomNavigationBar: DecoratedBox(
        // A hairline keeps the white bar apart from the grey page.
        decoration: const BoxDecoration(
          border: Border(top: BorderSide(color: AppColors.line)),
        ),
        position: DecorationPosition.foreground,
        child: NavigationBar(
          selectedIndex: tab.index,
          onDestinationSelected: (i) => context.storeRead.goShellTab(ShellTab.values[i]),
          destinations: [
            const NavigationDestination(icon: Icon(Icons.home_outlined), selectedIcon: Icon(Icons.home), label: 'Home'),
            NavigationDestination(
              icon: Badge(isLabelVisible: s.unreadCount > 0, label: Text('${s.unreadCount}'), child: const Icon(Icons.notifications_none)),
              selectedIcon: Badge(isLabelVisible: s.unreadCount > 0, label: Text('${s.unreadCount}'), child: const Icon(Icons.notifications)),
              label: 'Notifications',
            ),
            const NavigationDestination(icon: Icon(Icons.settings_outlined), selectedIcon: Icon(Icons.settings), label: 'Settings'),
          ],
        ),
      ),
    );
  }
}

const _brandLine = PreferredSize(
  preferredSize: Size.fromHeight(4),
  child: ColoredBox(
    color: AppColors.brand,
    child: SizedBox(height: 4, width: double.infinity),
  ),
);

class _SchoolTitle extends StatelessWidget {
  const _SchoolTitle();

  @override
  Widget build(BuildContext context) {
    final school = context.store.school;
    return Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        SchoolLogo(size: 34, asset: school.logoAsset),
        const SizedBox(width: 10),
        Flexible(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(school.name, overflow: TextOverflow.ellipsis, style: display(16)),
              Text(
                school.subtitle ?? school.place,
                style: const TextStyle(fontSize: AppType.xs, color: AppColors.muted),
              ),
            ],
          ),
        ),
      ],
    );
  }
}

/// Home: a greeting, then a grid of buttons under one heading per role.
class HomeTab extends StatelessWidget {
  const HomeTab({super.key});

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final groups = homeGroups(s, s.meId!);
    return TabBody(
      children: [
        Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(greeting(s), style: display(AppType.xl)),
            Muted(fmtDate(s.now)),
          ],
        ),
        for (final (role, sections) in groups) ...[
          Padding(
            padding: const EdgeInsets.only(top: 4),
            child: Text(groupHeading(s, role, s.meId!), key: ValueKey('home-group-${role.name}'), style: display(AppType.lg)),
          ),
          _ButtonGrid(sections),
        ],
      ],
    );
  }
}

class _ButtonGrid extends StatelessWidget {
  const _ButtonGrid(this.sections);
  final List<HomeSection> sections;

  @override
  Widget build(BuildContext context) => LayoutBuilder(
    builder: (context, c) {
      // Three across on a phone; two when the screen is too narrow for the labels.
      final cols = c.maxWidth < 300 ? 2 : 3;
      const gap = 10.0;
      final w = (c.maxWidth - gap * (cols - 1)) / cols;
      return Wrap(
        spacing: gap,
        runSpacing: gap,
        children: [for (final x in sections) SizedBox(width: w, child: HomeButton(x))],
      );
    },
  );
}

/// A Home button: an icon on a light tint, the label, and a count where the
/// section has something waiting.
class HomeButton extends StatelessWidget {
  const HomeButton(this.section, {super.key});
  final HomeSection section;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final d = sectionDef(section);
    final n = d.badge?.call(s) ?? 0;
    return Material(
      color: AppColors.bg,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(AppRadius.md),
        side: const BorderSide(color: AppColors.line),
      ),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        key: ValueKey('home-${section.name}'),
        onTap: () => openSection(context, section),
        child: ConstrainedBox(
          constraints: const BoxConstraints(minHeight: 112),
          child: Padding(
            padding: const EdgeInsets.fromLTRB(6, 14, 6, 10),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Badge(
                  key: ValueKey('home-badge-${section.name}'),
                  isLabelVisible: n > 0,
                  label: Text('$n'),
                  offset: const Offset(6, -4),
                  child: Container(
                    width: 44,
                    height: 44,
                    decoration: const BoxDecoration(color: AppColors.accentSoft, shape: BoxShape.circle),
                    child: Icon(d.icon, size: 22, color: AppColors.accent),
                  ),
                ),
                const SizedBox(height: 8),
                Text(
                  d.label,
                  textAlign: TextAlign.center,
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(fontSize: AppType.sm, height: 1.25, fontWeight: FontWeight.w600, color: AppColors.ink),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// Greeting line at the top of Home.
String greeting(ProtoStore s) {
  final h = s.now.hour;
  final part = h < 12 ? 'Good morning' : (h < 17 ? 'Good afternoon' : 'Good evening');
  return '$part, ${firstName(s.me.name)}';
}
