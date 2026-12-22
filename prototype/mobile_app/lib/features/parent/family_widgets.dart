import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import 'family_store.dart';

/// The child the section is about. With two or more children, a pill (initials,
/// name, class, arrow) that opens [showChildSheet]; with one, just the name.
class ChildSwitcher extends StatelessWidget {
  const ChildSwitcher({super.key});

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final kids = s.myChildren;
    final picked = pickedChild(s);
    if (picked == null) return const SizedBox.shrink();
    final label = Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        Avatar(picked.name, size: 28),
        const SizedBox(width: 8),
        Flexible(
          child: Text(
            picked.name,
            overflow: TextOverflow.ellipsis,
            style: const TextStyle(fontWeight: FontWeight.w700, fontSize: AppType.md),
          ),
        ),
        const SizedBox(width: 6),
        Text(
          s.sectionOf(picked).label,
          style: const TextStyle(color: AppColors.muted, fontSize: AppType.sm),
        ),
      ],
    );
    if (kids.length < 2) {
      return Align(
        alignment: Alignment.centerLeft,
        child: KeyedSubtree(key: const ValueKey('child-name'), child: label),
      );
    }
    // A dot tells the parent another child needs them.
    final others = kids.where((k) => k.id != picked.id).any((k) => s.attentionCount(k.id) > 0);
    return Align(
      alignment: Alignment.centerLeft,
      child: Material(
        color: AppColors.bg,
        shape: const StadiumBorder(side: BorderSide(color: AppColors.line)),
        clipBehavior: Clip.antiAlias,
        child: InkWell(
          key: const ValueKey('child-switcher'),
          onTap: () => showChildSheet(context),
          child: ConstrainedBox(
            constraints: const BoxConstraints(minHeight: 44),
            child: Padding(
              padding: const EdgeInsets.fromLTRB(6, 6, 10, 6),
              child: Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Flexible(child: label),
                  const SizedBox(width: 4),
                  Badge(
                    isLabelVisible: others,
                    smallSize: 8,
                    child: const Icon(Icons.expand_more, color: AppColors.muted),
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// Lists the parent's children, each with a count of what needs attention.
Future<void> showChildSheet(BuildContext context) => showSheet(
  context: context,
  isScrollControlled: true,
  builder: (c) {
    final s = c.store;
    final picked = pickedChild(s);
    return SafeArea(
      key: const ValueKey('child-sheet'),
      child: SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(20, 0, 20, 16),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text('Your children', style: display(AppType.lg)),
            const SizedBox(height: 4),
            const Muted('The count is what needs you: overdue fees, work due or late, diary days to sign, new report cards and unread notices.'),
            const SizedBox(height: 12),
            for (final k in s.myChildren) _ChildRow(child: k, picked: k.id == picked?.id),
          ],
        ),
      ),
    );
  },
);

class _ChildRow extends StatelessWidget {
  const _ChildRow({required this.child, required this.picked});
  final Student child;
  final bool picked;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final a = s.attentionFor(child.id);
    final n = s.attentionCount(child.id);
    final parts = [
      if (a.fees > 0) '${plural(a.fees, 'fee')} overdue',
      if (a.work > 0) '${plural(a.work, 'piece', 'pieces')} of work due',
      if (a.diary > 0) '${plural(a.diary, 'diary day')} to sign',
      if (a.reports > 0) plural(a.reports, 'new report card'),
      if (a.unread > 0) '${a.unread} unread',
    ];
    return Padding(
      padding: const EdgeInsets.only(bottom: 8),
      child: ProtoCard(
        key: ValueKey('pick-${child.id}'),
        accent: picked ? AppColors.accent : null,
        color: picked ? AppColors.accentSoft : null,
        onTap: () {
          pickChild(context.storeRead, child.id);
          Navigator.pop(context);
        },
        child: Row(
          children: [
            // On the tinted row the avatar's own tint would vanish: give it a white ring.
            Container(
              key: ValueKey('child-avatar-ring-${child.id}'),
              padding: const EdgeInsets.all(2),
              decoration: BoxDecoration(color: picked ? Colors.white : Colors.transparent, shape: BoxShape.circle),
              child: Avatar(child.name, size: 40),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    '${child.name} · ${s.sectionOf(child).label}',
                    style: const TextStyle(fontWeight: FontWeight.w700, fontSize: AppType.md),
                  ),
                  Muted(parts.isEmpty ? 'Nothing needs you' : parts.join(', '), size: AppType.xs),
                ],
              ),
            ),
            const SizedBox(width: 8),
            Container(
              constraints: const BoxConstraints(minWidth: 28),
              padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
              decoration: BoxDecoration(color: n > 0 ? AppColors.bad : AppColors.surface2, borderRadius: BorderRadius.circular(AppRadius.full)),
              child: Text(
                '$n',
                textAlign: TextAlign.center,
                style: TextStyle(color: n > 0 ? Colors.white : AppColors.muted, fontWeight: FontWeight.w700, fontSize: AppType.xs),
              ),
            ),
            if (picked) ...[const SizedBox(width: 8), const Icon(Icons.check, color: AppColors.accent)],
          ],
        ),
      ),
    );
  }
}

/// Builds [builder] for the picked child, or an empty state when the parent
/// has no linked child.
class ForPickedChild extends StatelessWidget {
  const ForPickedChild({super.key, required this.builder});
  final List<Widget> Function(BuildContext context, Student child) builder;

  @override
  Widget build(BuildContext context) {
    final child = pickedChild(context.store);
    if (child == null) return const TabBody(children: [noChildrenYet]);
    return TabBody(children: [const ChildSwitcher(), ...builder(context, child)]);
  }
}

const noChildrenYet = EmptyState('No children linked to you yet', message: 'The office links them using your phone number or email.');

/// A big title line inside a card.
class CardTitle extends StatelessWidget {
  const CardTitle(this.text, {super.key});
  final String text;
  @override
  Widget build(BuildContext context) => Text(text, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 16));
}

/// A row of pills that wraps instead of overflowing.
class PillWrap extends StatelessWidget {
  const PillWrap(this.pills, {super.key});
  final List<Widget> pills;
  @override
  Widget build(BuildContext context) => Wrap(spacing: 6, runSpacing: 6, children: pills);
}
