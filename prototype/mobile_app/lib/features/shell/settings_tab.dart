import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import '../auth/prototype_controls.dart';
import '../facilitator/facilitator_store.dart';
import '../parent/family_store.dart';
import '../parent/parent_home.dart' show ChildScreen;
import '../staff/my_library_screen.dart';
import '../staff/staff_data.dart';

/// Settings: who you are, your children or classes, which notices you get,
/// the prototype controls, and sign out.
class SettingsTab extends StatefulWidget {
  const SettingsTab({super.key});

  @override
  State<SettingsTab> createState() => _SettingsTabState();
}

class _SettingsTabState extends State<SettingsTab> {
  /// Notice choices. Only for show in the prototype: every notice is still sent.
  final _off = <String>{};

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final me = s.me;
    final roles = s.orderedRolesAt(me.id, s.school.id);
    final kids = roles.contains(Role.parent) ? s.myChildren : const <Student>[];
    final classes = roles.contains(Role.facilitator) ? s.myTeachingSections : const <Section>[];
    final kinds = [
      if (roles.contains(Role.parent) || roles.contains(Role.student)) ...['Absences and leave', 'Fees and receipts', 'Work, marks and results', 'Class diary'],
      if (roles.contains(Role.facilitator)) 'Roll call and leave asked by parents',
      if (roles.contains(Role.principal)) 'Approvals',
      'Library',
      if (roles.contains(Role.staff)) 'Payslips and my leave',
    ];
    return TabBody(
      children: [
        ProtoCard(
          key: const ValueKey('settings-profile'),
          child: Row(
            children: [
              Avatar(me.name, size: 52),
              const SizedBox(width: 14),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(me.name, style: display(AppType.lg)),
                    if (me.email != null) Muted(me.email!),
                    if (me.phone != null) Muted('+975 ${me.phone}'),
                  ],
                ),
              ),
            ],
          ),
        ),
        ListCard([
          RowTile(
            leading: SchoolLogo(size: 36, asset: s.school.logoAsset),
            title: s.school.name,
            subtitle: roles.map((r) => r == Role.staff ? 'Staff' : r.label).join(', '),
          ),
        ]),
        const Note('Your email or phone is wrong or missing? Ask the school office to correct it. There are no passwords to reset.'),
        if (kids.isNotEmpty) ...[
          SectionHeader(kids.length == 1 ? 'My child' : 'My children'),
          ListCard([
            for (final k in kids)
              RowTile(
                key: ValueKey('settings-child-${k.id}'),
                leading: Avatar(k.name, size: 36),
                title: k.name,
                subtitle: 'Class ${s.sectionOf(k).label} · ${k.admNo}',
                onTap: () => push(context, ChildScreen(studentId: k.id)),
              ),
          ]),
        ],
        if (classes.isNotEmpty) ...[
          const SectionHeader('My classes'),
          ListCard([
            for (final c in classes)
              RowTile(
                key: ValueKey('settings-class-${c.id}'),
                leading: const Icon(Icons.groups_outlined, color: AppColors.accent),
                title: c.label,
                subtitle: [if (c.classFacilitatorId == me.id) 'Class facilitator', ...s.subjectsTaught(me.id, c.id)].join(', '),
              ),
          ]),
        ],
        if (s.isStaffAt(me.id, s.school.id))
          Builder(
            builder: (_) {
              final loans = s.myStaffLoans();
              final overdue = loans.where((l) => l.due.isBefore(s.today)).length;
              return ListCard([
                RowTile(
                  key: const ValueKey('my-library-books'),
                  leading: const Icon(Icons.local_library_outlined, color: AppColors.accent),
                  title: 'My library books',
                  subtitle: loans.isEmpty ? 'Nothing borrowed' : '${plural(loans.length, 'book')} borrowed${overdue > 0 ? ', $overdue overdue' : ''}',
                  trailing: overdue > 0 ? const Pill('Overdue', tone: Tone.bad) : null,
                  onTap: () => push(context, const MyLibraryScreen()),
                ),
              ]);
            },
          ),
        const SectionHeader('Notifications', subtitle: 'In the app and as a push on this phone'),
        ListCard([
          for (final k in kinds)
            RowTile(
              title: k,
              trailing: Switch(key: ValueKey('notify-$k'), value: !_off.contains(k), onChanged: (on) => setState(() => on ? _off.remove(k) : _off.add(k))),
            ),
        ]),
        const SectionHeader('This phone'),
        ListCard([
          const RowTile(title: 'Language', subtitle: 'English. Dzongkha is not part of this version.'),
          RowTile(title: 'Signed-in devices', subtitle: 'This phone, since ${fmtDay(s.now)}', onTap: () => toast(context, 'You can sign out other devices here.')),
        ]),
        const SectionHeader('Prototype controls', subtitle: 'Not part of the app. These stand in for time passing, the network and the office website.'),
        ProtoCard(
          key: const ValueKey('settings-prototype-controls'),
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: prototypeControlItems(context)),
        ),
        FilledButton(
          key: const ValueKey('sign-out'),
          style: FilledButton.styleFrom(backgroundColor: AppColors.bad),
          onPressed: () {
            Navigator.of(context).popUntil((r) => r.isFirst);
            context.storeRead.signOut();
          },
          child: const Text('Sign out'),
        ),
      ],
    );
  }
}
