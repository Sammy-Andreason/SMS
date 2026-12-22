import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import '../shell/sections.dart';
import '../staff/staff_data.dart';
import 'bars.dart';
import '../discipline/discipline_screens.dart';
import 'principal_data.dart';

/// School reports for the principal. Each opens a read-only page.
class ReportsTab extends StatelessWidget {
  const ReportsTab({super.key});

  @override
  Widget build(BuildContext context) {
    RowTile row(String key, IconData icon, String title, String sub, Widget page) => RowTile(
      key: Key('report-$key'),
      leading: Icon(icon, color: AppColors.accent),
      title: title,
      subtitle: sub,
      onTap: () => push(context, page),
    );
    return TabBody(
      children: [
        const SectionHeader('Attendance'),
        ListCard([
          row('attendance', Icons.groups_outlined, 'Attendance by class', 'Today and this month', const AttendanceByClassScreen()),
          row('absentees', Icons.person_off_outlined, 'Absentees', 'Absent or on leave today, and often absent', const AbsenteesScreen()),
          row('staff', Icons.badge_outlined, 'Staff attendance', 'This month', const StaffAttendanceScreen()),
          row('leave', Icons.event_busy_outlined, 'Leave summary', 'Used, waiting and coming up', const LeaveSummaryScreen()),
        ]),
        const SectionHeader('Learning'),
        ListCard([
          row('diary', Icons.edit_note_outlined, 'Class diary signing', 'By class and day', const DiaryRatesScreen()),
          row('results', Icons.insights_outlined, 'Results overview', 'Last approved term, by class', const ResultsOverviewScreen()),
          row('discipline', Icons.gavel_outlined, 'Discipline', 'Every note, serious ones first to check', const SchoolDisciplineScreen()),
        ]),
        const SectionHeader('Money'),
        ListCard([row('fees', Icons.account_balance_wallet_outlined, 'Fees outstanding', 'By class, read only', const FeesByClassScreen())]),
        const Muted('Full financial reports, exports to Excel and PDF, and staff records are on the website.', size: 12),
      ],
    );
  }
}

class AttendanceByClassScreen extends StatelessWidget {
  const AttendanceByClassScreen({super.key});
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final secs = s.sectionsHere();
    return ProtoPage(
      title: 'Attendance by class',
      stage: 2,
      children: [
        Muted('Share of students present. Today is ${fmtDay(s.today)}; the month is ${fmtMonth(s.today)} so far.'),
        const SectionHeader('Today'),
        ProtoCard(
          child: Column(
            children: [
              for (final sec in secs)
                Builder(
                  builder: (_) {
                    final c = s.sectionDay(sec.id, s.todayKey);
                    if (c == null) return BarRow(label: sec.label, value: 0, text: 'Not taken', tone: Tone.mute);
                    final r = c.present / c.total;
                    return BarRow(label: sec.label, value: r, text: pct(r), tone: rateTone(r), sub: '${c.absent} absent, ${c.leave} on leave of ${c.total}');
                  },
                ),
            ],
          ),
        ),
        const SectionHeader('This month'),
        ProtoCard(
          child: Column(
            children: [
              for (final sec in secs)
                Builder(
                  builder: (_) {
                    final r = s.sectionMonthRate(sec.id);
                    return BarRow(label: sec.label, value: r ?? 0, text: r == null ? 'None' : pct(r), tone: r == null ? Tone.mute : rateTone(r));
                  },
                ),
            ],
          ),
        ),
        const Muted('Students who leave mid-day count as present for the day.', size: 12),
      ],
    );
  }
}

class AbsenteesScreen extends StatelessWidget {
  const AbsenteesScreen({super.key});
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final today = <(Student, RollMark)>[];
    for (final sec in s.sectionsHere()) {
      final rc = s.receivedRollCall(sec.id, s.todayKey);
      if (rc == null) continue;
      for (final e in rc.marks.entries) {
        if (e.value.mark != Mark.present) today.add((s.student(e.key), e.value));
      }
    }
    final absent = today.where((x) => x.$2.mark == Mark.absent).toList();
    final leave = today.where((x) => x.$2.mark == Mark.leave).toList();
    final first = DateTime(s.today.year, s.today.month);
    final often = <(Student, int)>[];
    for (final st in s.studentsHere()) {
      final a = s.attendanceSummary(st.id, first, s.today).absent;
      if (a >= 2) often.add((st, a));
    }
    often.sort((a, b) => b.$2.compareTo(a.$2));
    RowTile tile(Student st, String sub, Widget? trailing) => RowTile(title: st.name, subtitle: '${s.section(st.sectionId).label} · $sub', trailing: trailing);
    return ProtoPage(
      title: 'Absentees',
      stage: 2,
      children: [
        SectionHeader('Absent today (${absent.length})'),
        if (absent.isEmpty) const EmptyState('No one is absent', message: 'In the classes marked so far.', icon: Icons.check_circle_outline, compact: true),
        if (absent.isNotEmpty) ListCard([for (final (st, m) in absent) tile(st, m.note ?? 'No reason given', const Pill('Absent', tone: Tone.bad))]),
        SectionHeader('On leave today (${leave.length})'),
        if (leave.isEmpty) const EmptyState('No one is on leave today', icon: Icons.event_available_outlined, compact: true),
        if (leave.isNotEmpty) ListCard([for (final (st, m) in leave) tile(st, m.note ?? 'Leave', const Pill('Leave', tone: Tone.info))]),
        SectionHeader('Absent 2 or more days in ${monthName(s.today.month)}', subtitle: 'Families are told on each absence'),
        if (often.isEmpty) const EmptyState('No one so far this month', icon: Icons.check_circle_outline, compact: true),
        if (often.isNotEmpty) ListCard([for (final (st, n) in often) tile(st, '${plural(n, 'day')} absent', Pill('$n', tone: Tone.warn))]),
      ],
    );
  }
}

class StaffAttendanceScreen extends StatelessWidget {
  const StaffAttendanceScreen({super.key});
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final days = s.schoolDaysThisMonth();
    return ProtoPage(
      title: 'Staff attendance',
      stage: 2,
      children: [
        Muted('${fmtMonth(s.today)}: ${plural(days.length, 'school day')} so far, today included.'),
        ListCard([
          for (final p in s.staffAt(s.schoolId!))
            Builder(
              builder: (_) {
                var present = 0, leave = 0, office = 0;
                for (final d in days) {
                  final sd = s.staffDay(p.id, dayKey(d));
                  if (sd?.mark == StaffMark.present) present++;
                  if (sd?.mark == StaffMark.leave) leave++;
                  if (sd?.byOffice ?? false) office++;
                }
                final unmarked = days.length - present - leave;
                return Padding(
                  padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 8),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        children: [
                          Expanded(
                            child: Text(
                              p.name,
                              overflow: TextOverflow.ellipsis,
                              style: const TextStyle(fontWeight: FontWeight.w600),
                            ),
                          ),
                          Text('$present of ${days.length}', style: const TextStyle(fontWeight: FontWeight.w600)),
                        ],
                      ),
                      const SizedBox(height: 4),
                      Bar(days.isEmpty ? 0 : present / days.length, tone: Tone.good),
                      const SizedBox(height: 3),
                      Muted(
                        [
                          if (leave > 0) '${plural(leave, 'day')} leave',
                          if (unmarked > 0) '$unmarked not marked',
                          if (office > 0) '$office marked by the office',
                          if (leave == 0 && unmarked == 0 && office == 0) 'Every day marked in the app',
                        ].join(' · '),
                        size: 12,
                      ),
                    ],
                  ),
                );
              },
            ),
        ]),
      ],
    );
  }
}

class LeaveSummaryScreen extends StatelessWidget {
  const LeaveSummaryScreen({super.key});
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final mine = s.leaveRequests.where((r) => r.schoolId == s.schoolId && r.from.year == s.today.year).toList();
    final upcoming = mine.where((r) => r.status == LeaveStatus.approved && !r.to.isBefore(s.today)).toList()..sort((a, b) => a.from.compareTo(b.from));
    final waiting = mine.where((r) => r.status == LeaveStatus.pending).length;
    return ProtoPage(
      title: 'Leave summary',
      stage: 2,
      children: [
        StatRow([
          StatTile(value: fmtNum(mine.where((r) => r.status == LeaveStatus.approved).fold(0.0, (a, r) => a + r.days)), label: 'Days taken ${s.today.year}'),
          StatTile(value: '$waiting', label: 'Waiting for you', tone: waiting > 0 ? Tone.warn : null, onTap: () => openSection(context, HomeSection.principalApprovals)),
        ]),
        const SectionHeader('By type'),
        ProtoCard(
          child: Column(
            children: [
              for (final t in s.leaveTypes)
                Builder(
                  builder: (_) {
                    final used = mine.where((r) => r.typeId == t.id && r.status == LeaveStatus.approved).fold(0.0, (a, r) => a + r.days);
                    final pend = mine.where((r) => r.typeId == t.id && r.status == LeaveStatus.pending).fold(0.0, (a, r) => a + r.days);
                    return KV(t.name, '${fmtNum(used)} taken${pend > 0 ? ', ${fmtNum(pend)} waiting' : ''}');
                  },
                ),
            ],
          ),
        ),
        const SectionHeader('Approved, today and coming up'),
        if (upcoming.isEmpty) const EmptyState('No approved leave coming up', icon: Icons.event_available_outlined, compact: true),
        if (upcoming.isNotEmpty)
          ListCard([for (final r in upcoming) RowTile(title: s.person(r.personId).name, subtitle: '${s.leaveType(r.typeId).name} · ${fmtRange(r.from, r.to)} · ${fmtDays(r.days)}')]),
        const SectionHeader('By person'),
        ListCard([
          for (final p in s.staffAt(s.schoolId!))
            Builder(
              builder: (_) {
                final taken = mine.where((r) => r.personId == p.id && r.status == LeaveStatus.approved).fold(0.0, (a, r) => a + r.days);
                return RowTile(
                  title: p.name,
                  subtitle: p.position,
                  trailing: Text(taken == 0 ? 'None' : fmtDays(taken), style: const TextStyle(fontWeight: FontWeight.w600)),
                );
              },
            ),
        ]),
      ],
    );
  }
}

class DiaryRatesScreen extends StatelessWidget {
  const DiaryRatesScreen({super.key});
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final days = s.diaryDaysHere(max: 4).reversed.toList();
    final secs = s.sectionsHere().where((sec) => days.any((d) => s.diaryRate(sec.id, d) != null)).toList();
    return ProtoPage(
      title: 'Diary signing',
      stage: 3,
      children: [
        const Muted('Share of families who signed the class diary, by class and day. Late signatures count.'),
        if (days.isEmpty) const EmptyState('No diary has gone out yet', icon: Icons.edit_note_outlined),
        if (days.isNotEmpty)
          ProtoCard(
            padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 12),
            child: Column(
              children: [
                Row(
                  children: [
                    const SizedBox(width: 56),
                    for (final d in days) Expanded(child: Center(child: Muted('${dayShort(parseDayKey(d))} ${parseDayKey(d).day}', size: 12))),
                  ],
                ),
                const SizedBox(height: 6),
                for (final sec in secs)
                  Padding(
                    padding: const EdgeInsets.symmetric(vertical: 4),
                    child: Row(
                      children: [
                        SizedBox(
                          width: 56,
                          child: Text(sec.label, style: const TextStyle(fontWeight: FontWeight.w600)),
                        ),
                        for (final d in days)
                          Expanded(
                            child: Builder(
                              builder: (_) {
                                final r = s.diaryRate(sec.id, d);
                                if (r == null) return const Center(child: Muted('None', size: 12));
                                final v = r.signed / r.total;
                                final tone = rateTone(v);
                                return Container(
                                  margin: const EdgeInsets.symmetric(horizontal: 2),
                                  padding: const EdgeInsets.symmetric(vertical: 6),
                                  decoration: BoxDecoration(color: tone.bg, borderRadius: BorderRadius.circular(AppRadius.sm)),
                                  alignment: Alignment.center,
                                  child: Text(
                                    pct(v),
                                    style: TextStyle(color: tone.fg, fontWeight: FontWeight.w700, fontSize: 12),
                                  ),
                                );
                              },
                            ),
                          ),
                      ],
                    ),
                  ),
              ],
            ),
          ),
        if (days.isNotEmpty) const Muted('Classes with no diary on those days are not listed. Facilitators can remind families who have not signed.', size: 12),
      ],
    );
  }
}

class ResultsOverviewScreen extends StatelessWidget {
  const ResultsOverviewScreen({super.key});
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final terms = s.approvedTerms;
    if (terms.isEmpty) return const ProtoPage(title: 'Results overview', stage: 4, children: [EmptyState('No term has been approved yet')]);
    final t = terms.last;
    return ProtoPage(
      title: 'Results overview',
      stage: 4,
      children: [
        Muted('${t.label}: class average of every student\'s term percentage.'),
        ProtoCard(
          child: Column(
            children: [
              for (final sec in s.sectionsHere())
                Builder(
                  builder: (_) {
                    if (!s.resultsOut(sec.id, t.id)) {
                      return Padding(
                        padding: const EdgeInsets.symmetric(vertical: 5),
                        child: Row(
                          children: [
                            SizedBox(
                              width: 64,
                              child: Text(sec.label, style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 14)),
                            ),
                            const Expanded(
                              child: Align(
                                alignment: Alignment.centerLeft,
                                child: Pill('Waiting for your approval', tone: Tone.warn),
                              ),
                            ),
                          ],
                        ),
                      );
                    }
                    final avg = s.classAverage(sec.id, t.id);
                    if (avg == null) return BarRow(label: sec.label, value: 0, text: 'No marks', tone: Tone.mute, sub: 'Rubric levels only');
                    final low = s.below50(sec.id, t.id).length;
                    return BarRow(
                      label: sec.label,
                      value: avg / 100,
                      text: '${avg.round()}%',
                      tone: avg < 50 ? Tone.bad : Tone.accent,
                      sub: '${ProtoStore.grade(avg)} average${low > 0 ? ' · $low below 50%' : ''}',
                    );
                  },
                ),
            ],
          ),
        ),
      ],
    );
  }
}

class FeesByClassScreen extends StatelessWidget {
  const FeesByClassScreen({super.key});
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final rows = <(Section, int, int, int)>[]; // section, owed, overdue, families overdue
    for (final sec in s.sectionsHere()) {
      var owed = 0, overdue = 0, n = 0;
      for (final st in s.studentsIn(sec.id)) {
        owed += s.owedBy(st.id);
        final o = s.overdueBy(st.id);
        overdue += o;
        if (o > 0) n++;
      }
      rows.add((sec, owed, overdue, n));
    }
    final maxOverdue = rows.fold(0, (a, r) => r.$3 > a ? r.$3 : a);
    final total = rows.fold(0, (a, r) => a + r.$3);
    return ProtoPage(
      title: 'Fees outstanding',
      stage: 2,
      children: [
        StatRow([
          StatTile(value: nu(total, symbol: false), label: 'Overdue (Nu.)', tone: total > 0 ? Tone.bad : null),
          StatTile(value: '${rows.fold(0, (a, r) => a + r.$4)}', label: 'Students overdue'),
        ]),
        ProtoCard(
          child: Column(
            children: [
              for (final (sec, owed, overdue, n) in rows)
                BarRow(
                  label: sec.label,
                  value: maxOverdue == 0 ? 0 : overdue / maxOverdue,
                  text: nu(overdue, symbol: false),
                  tone: Tone.bad,
                  sub: '${plural(n, 'student')} overdue · ${nu(owed)} owed in all',
                ),
            ],
          ),
        ),
        const Note('Read only. The accountant records payments and sends reminders on the website.'),
      ],
    );
  }
}
