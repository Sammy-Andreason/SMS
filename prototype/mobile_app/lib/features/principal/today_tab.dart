import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import '../shell/sections.dart';
import '../facilitator/attendance_tab.dart';
import '../facilitator/facilitator_store.dart';
import 'bars.dart';
import 'principal_data.dart';
import 'reports_tab.dart';

/// Staff present, on leave, or not marked yet today.
typedef StaffToday = ({List<Person> present, List<Person> leave, List<Person> unmarked});

extension StaffTodayData on ProtoStore {
  StaffToday staffToday() {
    final present = <Person>[], leave = <Person>[], unmarked = <Person>[];
    for (final p in staffAt(schoolId!)) {
      if (staffOnLeave(p.id, today)) {
        leave.add(p);
      } else if (staffDay(p.id, todayKey)?.mark == StaffMark.present) {
        present.add(p);
      } else {
        unmarked.add(p);
      }
    }
    return (present: present, leave: leave, unmarked: unmarked);
  }
}

class PrincipalTodayTab extends StatelessWidget {
  const PrincipalTodayTab({super.key});

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    var present = 0, absent = 0, leave = 0;
    final notTaken = <Section>[];
    for (final sec in s.sectionsHere()) {
      final c = s.sectionDay(sec.id, s.todayKey);
      if (c == null) {
        notTaken.add(sec);
        continue;
      }
      present += c.present;
      absent += c.absent;
      leave += c.leave;
    }
    final staff = s.staffToday();
    final subs = s.substitutions.where((x) => x.day == s.todayKey).toList();
    final facOnLeave = staff.leave.where((p) => p.roles[s.schoolId]?.contains(Role.facilitator) ?? false).toList();
    final nLeave = s.pendingLeave().length, nBills = s.pendingBills().length, nResults = s.pendingResults().length;
    final last = s.lastSchoolDay;
    var signed = 0, of = 0;
    final diaryRows = <Widget>[];
    for (final sec in s.sectionsHere()) {
      final r = s.diaryRate(sec.id, dayKey(last));
      if (r == null) continue;
      signed += r.signed;
      of += r.total;
      diaryRows.add(BarRow(label: sec.label, value: r.signed / r.total, text: '${r.signed} of ${r.total}', tone: rateTone(r.signed / r.total)));
    }
    final schoolFees = s.fees.where((f) => s.student(f.studentId).schoolId == s.schoolId);
    final collected = schoolFees.fold(0, (a, f) => a + f.paid);
    final overdue = schoolFees.where((f) => f.owed > 0 && f.due.isBefore(s.today)).fold(0, (a, f) => a + f.owed);
    final later = schoolFees.fold(0, (a, f) => a + f.owed) - overdue;

    return TabBody(
      children: [
        Eyebrow(fmtDay(s.now)),
        Text('Who is in today', style: display(22)),

        // Students
        const SectionHeader('Students'),
        StatRow([
          StatTile(value: '$present', label: 'Present', tone: Tone.good),
          StatTile(key: const Key('absent-today'), value: '$absent', label: 'Absent', tone: absent > 0 ? Tone.bad : null, onTap: () => push(context, const AbsenteesScreen())),
          StatTile(value: '$leave', label: 'On leave', tone: Tone.info, onTap: () => push(context, const AbsenteesScreen())),
        ]),
        if (notTaken.isNotEmpty) Muted('The numbers above leave out ${notTaken.map((x) => x.label).join(', ')}: no roll call yet.', size: 12),
        const RollCallBoard(),
        // A class with its facilitator on leave and nobody covering: the principal answers its leave.
        for (final sec in s.sectionsHere().where((x) => s.rollCallTaker(x.id) == s.meId))
          ...leaveAskedCards(s, sec.id, (l, accept) {
            if (!needOnline(context)) return;
            s.answerChildLeave(l.id, accept: accept);
            toast(context, accept ? 'Accepted. The family is told.' : 'Declined. The family is told.');
          }),

        // Staff
        SectionHeader('Staff', action: 'Details', onAction: () => push(context, const StaffTodayScreen())),
        StatRow([
          StatTile(value: '${staff.present.length}', label: 'Present', tone: Tone.good),
          StatTile(value: '${staff.leave.length}', label: 'On leave', tone: Tone.info),
          StatTile(value: '${staff.unmarked.length}', label: 'Not marked yet', tone: staff.unmarked.isEmpty ? null : Tone.warn),
        ]),
        if (staff.leave.isNotEmpty || staff.unmarked.isNotEmpty)
          ProtoCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                if (staff.leave.isNotEmpty) ...[const Eyebrow('On leave'), const SizedBox(height: 4), Text(staff.leave.map((p) => p.name).join(', '))],
                if (staff.leave.isNotEmpty && staff.unmarked.isNotEmpty) const SizedBox(height: 10),
                if (staff.unmarked.isNotEmpty) ...[const Eyebrow('Not marked yet', color: AppColors.warn), const SizedBox(height: 4), Text(staff.unmarked.map((p) => p.name).join(', '))],
              ],
            ),
          ),

        // Cover
        if (facOnLeave.isNotEmpty) ...[
          const SectionHeader('Cover for facilitators on leave'),
          for (final p in facOnLeave)
            ProtoCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(p.name, style: const TextStyle(fontWeight: FontWeight.w700)),
                  const SizedBox(height: 4),
                  if (!subs.any((x) => x.absentId == p.id)) const Muted('No periods to cover today, or cover not planned yet.'),
                  for (final x in subs.where((x) => x.absentId == p.id).toList()..sort((a, b) => a.period.compareTo(b.period)))
                    Padding(
                      padding: const EdgeInsets.symmetric(vertical: 2),
                      child: Row(
                        children: [
                          SizedBox(
                            width: 30,
                            child: Text(
                              'P${x.period}',
                              style: const TextStyle(fontWeight: FontWeight.w700, color: AppColors.accent),
                            ),
                          ),
                          SizedBox(width: 52, child: Text(s.section(x.sectionId).label)),
                          Expanded(
                            child: Text('covered by ${s.person(x.coverId).name}', overflow: TextOverflow.ellipsis, style: const TextStyle(fontSize: 14)),
                          ),
                        ],
                      ),
                    ),
                ],
              ),
            ),
        ],

        // Approvals
        const SectionHeader('Waiting for you'),
        ProtoCard(
          key: const Key('approvals-summary'),
          onTap: () => openSection(context, HomeSection.principalApprovals),
          child: nLeave + nBills + nResults == 0
              ? const Text('Nothing waiting. All approvals are done.')
              : Row(
                  children: [
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          if (nLeave > 0) Text(plural(nLeave, 'leave request')),
                          if (nBills > 0) Text(plural(nBills, 'bill')),
                          if (nResults > 0) Text('${plural(nResults, 'class', 'classes')} of term results'),
                        ],
                      ),
                    ),
                    const Text(
                      'Open',
                      style: TextStyle(color: AppColors.accent, fontWeight: FontWeight.w700),
                    ),
                    const Icon(Icons.chevron_right, color: AppColors.accent),
                  ],
                ),
        ),

        // Diary
        SectionHeader('Diary signed, ${fmtDay(last)}', action: 'By day', onAction: () => push(context, const DiaryRatesScreen())),
        ProtoCard(
          child: of == 0
              ? const Muted('No class diary went out that day.')
              : Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      crossAxisAlignment: CrossAxisAlignment.end,
                      children: [
                        Text(pct(signed / of), style: display(28, color: rateTone(signed / of).fg)),
                        const SizedBox(width: 8),
                        Expanded(
                          child: Padding(padding: const EdgeInsets.only(bottom: 3), child: Muted('$signed of $of families signed')),
                        ),
                      ],
                    ),
                    const SizedBox(height: 6),
                    ...diaryRows,
                  ],
                ),
        ),

        // Fees
        SectionHeader('Fees', action: 'By class', onAction: () => push(context, const FeesByClassScreen())),
        StatRow([
          StatTile(value: nu(collected, symbol: false), label: 'Collected (Nu.)', tone: Tone.good),
          StatTile(value: nu(overdue, symbol: false), label: 'Overdue (Nu.)', tone: overdue > 0 ? Tone.bad : null),
        ]),
        Muted('${nu(later)} more falls due later this year. Read only: accounts works on the website.', size: 12),
      ],
    );
  }
}

/// Every class with today's roll call: who took it and when, or not yet.
/// The principal reminds only the class facilitators still missing.
class RollCallBoard extends StatelessWidget {
  const RollCallBoard({super.key});

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final missing = s.rollCallMissing();
    final late = s.rollCallLate();
    final reminder = s.rollCallReminder?.day == s.todayKey ? s.rollCallReminder : null;
    final done = s.rollCallRemindedForNow;
    return ProtoCard(
      key: const ValueKey('roll-call-board'),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          const Eyebrow('Roll call today'),
          const SizedBox(height: 6),
          for (final sec in s.sectionsHere())
            Builder(
              builder: (_) {
                final rc = s.receivedRollCall(sec.id, s.todayKey);
                return Padding(
                  key: ValueKey('board-${sec.id}'),
                  padding: const EdgeInsets.symmetric(vertical: 3),
                  child: Row(
                    children: [
                      SizedBox(
                        width: 56,
                        child: Text(sec.label, style: const TextStyle(fontWeight: FontWeight.w700)),
                      ),
                      Expanded(child: Muted(rc == null ? s.person(s.rollCallTaker(sec.id)).name : '${s.person(rc.byId).name}, ${fmtTime(rc.at)}', size: 14, maxLines: 1)),
                      const SizedBox(width: 6),
                      rc == null ? const Pill('Not taken yet', tone: Tone.warn) : const Pill('Taken', tone: Tone.good),
                    ],
                  ),
                );
              },
            ),
          const SizedBox(height: 8),
          if (missing.isEmpty)
            const Note('Roll call is taken in every class.', tone: Tone.good, icon: Icons.check_circle_outline)
          else ...[
            FilledButton.icon(
              key: const ValueKey('remind-roll-call'),
              onPressed: done
                  ? null
                  : () {
                      if (!needOnline(context)) return;
                      final st = context.storeRead;
                      final n = st.rollCallLate().length;
                      st.remindRollCall();
                      toast(context, 'Reminder sent to ${plural(n, 'facilitator')}.');
                    },
              icon: const Icon(Icons.notifications_active_outlined),
              label: Text('Remind ${plural(late.length, 'facilitator')}'),
            ),
            if (reminder != null)
              Padding(
                padding: const EdgeInsets.only(top: 6),
                child: Muted(
                  'Reminded at ${fmtTime(reminder.at)}: ${reminder.sectionIds.map((id) => s.section(id).label).join(', ')}.${done ? ' The button opens again if another class is missing.' : ''}',
                  size: 12,
                ),
              ),
          ],
        ],
      ),
    );
  }
}

/// Staff by today's status, with check-in times.
class StaffTodayScreen extends StatelessWidget {
  const StaffTodayScreen({super.key});
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final t = s.staffToday();
    Widget group(String title, List<Person> list, Tone tone, String Function(Person) sub) => Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionHeader('$title (${list.length})'),
        const SizedBox(height: 8),
        if (list.isEmpty) const EmptyState('No one', icon: Icons.person_outline, compact: true),
        if (list.isNotEmpty)
          ListCard([
            for (final p in list)
              RowTile(
                leading: Avatar(p.name, size: 34, tone: tone),
                title: p.name,
                subtitle: sub(p),
              ),
          ]),
      ],
    );
    return ProtoPage(
      title: 'Staff today',
      stage: 2,
      children: [
        group('Not marked yet', t.unmarked, Tone.warn, (p) => p.position ?? 'Staff'),
        group('On leave', t.leave, Tone.info, (p) {
          final r = s.onLeave(s.schoolId!, s.today).where((r) => r.personId == p.id).firstOrNull;
          return r == null ? (p.position ?? 'Staff') : '${s.leaveType(r.typeId).name}, until ${fmtDay(r.to)}';
        }),
        group('Present', t.present, Tone.good, (p) {
          final d = s.staffDay(p.id, s.todayKey)!;
          return '${p.position ?? 'Staff'} · in at ${d.inAt == null ? '?' : fmtTime(d.inAt!)}${d.byOffice ? ', marked by the office' : ''}';
        }),
      ],
    );
  }
}
