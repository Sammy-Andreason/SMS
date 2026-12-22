import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import '../parent/admissions_screens.dart';
import '../parent/family_store.dart';
import '../parent/family_widgets.dart';

IconData kindIcon(String kind) => switch (kind) {
  'absence' => Icons.person_off_outlined,
  'attendance' => Icons.fact_check_outlined,
  'family' => Icons.family_restroom_outlined,
  'fee' => Icons.account_balance_wallet_outlined,
  'assignment' => Icons.menu_book_outlined,
  'mark' => Icons.grading_outlined,
  'diary' => Icons.edit_note_outlined,
  'library' => Icons.local_library_outlined,
  'admission' => Icons.how_to_reg_outlined,
  'payslip' => Icons.receipt_long_outlined,
  'leave' => Icons.event_busy_outlined,
  'approval' => Icons.task_alt_outlined,
  'program' => Icons.palette_outlined,
  'discipline' => Icons.gavel_outlined,
  _ => Icons.notifications_none,
};

/// The screen a notice opens on top of its section, if any.
Widget? notifPage(NotifTarget t) => switch (t.screen) {
  null => null,
  NotifScreen.application => t.refId == null ? null : ApplicationScreen(appId: t.refId!),
};

/// Every notification is also kept here: push is a hint, the inbox is the
/// record (ARCHITECTURE §7). Tapping one opens its section. A parent's
/// notices about one child carry the child's first name; a parent of two or
/// more can filter by child.
class InboxTab extends StatefulWidget {
  const InboxTab({super.key});

  @override
  State<InboxTab> createState() => _InboxTabState();
}

class _InboxTabState extends State<InboxTab> {
  String? _child;

  void _open(AppNotification n) {
    final st = context.storeRead;
    st.markRead(n.id);
    final t = n.target;
    if (t != null && st.rolesAt(st.meId!, st.schoolId!).contains(t.role)) {
      // A notice about one child opens the section on that child.
      if (t.role == Role.parent && n.studentId != null && st.myChildren.any((k) => k.id == n.studentId)) pickChild(st, n.studentId!);
      st.open(t);
    }
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final kids = {for (final k in s.myChildren) k.id: k};
    if (_child != null && !kids.containsKey(_child)) _child = null;
    final all = s.myNotifications();
    final list = _child == null ? all : all.where((n) => n.studentId == _child).toList();
    return TabBody(
      children: [
        if (kids.length > 1)
          SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            child: Row(
              children: [
                ChoiceChip(key: const ValueKey('inbox-filter-all'), label: const Text('All'), selected: _child == null, showCheckmark: false, onSelected: (_) => setState(() => _child = null)),
                for (final k in kids.values)
                  Padding(
                    padding: const EdgeInsets.only(left: 8),
                    child: ChoiceChip(
                      key: ValueKey('inbox-filter-${k.id}'),
                      label: Text(firstName(k.name)),
                      selected: _child == k.id,
                      showCheckmark: false,
                      onSelected: (_) => setState(() => _child = k.id),
                    ),
                  ),
              ],
            ),
          ),
        if (list.isEmpty)
          _child == null
              ? const EmptyState('Nothing yet', message: 'Absences, new work, marks, the diary, fees and payslips show up here.', icon: Icons.notifications_none)
              : EmptyState('Nothing about ${firstName(kids[_child]!.name)}', message: 'Notices about both children stay under All.', icon: Icons.notifications_none),
        for (final n in list)
          ProtoCard(
            key: ValueKey('notif-${n.id}'),
            accent: n.read ? null : AppColors.accent,
            onTap: () => _open(n),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Container(
                  width: 36,
                  height: 36,
                  decoration: BoxDecoration(color: n.read ? AppColors.surface2 : AppColors.accentSoft, shape: BoxShape.circle),
                  child: Icon(kindIcon(n.kind), size: 19, color: n.read ? AppColors.muted : AppColors.accent),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        children: [
                          Expanded(
                            child: Text(n.title, style: TextStyle(fontWeight: n.read ? FontWeight.w600 : FontWeight.w800)),
                          ),
                          Muted(sameDay(n.at, s.now) ? fmtTime(n.at) : fmtDay(n.at), size: 12),
                        ],
                      ),
                      const SizedBox(height: 2),
                      Text(n.body, style: const TextStyle(fontSize: 14)),
                      if (kids[n.studentId] != null || n.email)
                        Padding(
                          padding: const EdgeInsets.only(top: 6),
                          child: PillWrap([
                            if (kids[n.studentId] case final k?) Pill(firstName(k.name), key: ValueKey('notif-child-${n.id}'), tone: Tone.accent, icon: Icons.person_outline),
                            if (n.email) const Pill('Also sent by email', tone: Tone.info, icon: Icons.mail_outline),
                          ]),
                        ),
                    ],
                  ),
                ),
              ],
            ),
          ),
        if (list.isNotEmpty) const Muted('Pushes carry no names or amounts on the lock screen. The details load when you open the app.', size: 12),
      ],
    );
  }
}

/// Convenience for features: does the signed-in person hold this role here?
bool hasRole(BuildContext context, Role r) {
  final s = context.store;
  return s.rolesAt(s.meId!, s.schoolId!).contains(r);
}
