import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import 'child_leave_screens.dart';
import 'family_store.dart';
import 'family_widgets.dart';

// ---- attendance ----------------------------------------------------------------------

class AttendanceScreen extends StatefulWidget {
  const AttendanceScreen({super.key, required this.studentId});
  final String studentId;

  @override
  State<AttendanceScreen> createState() => _AttendanceScreenState();
}

class _AttendanceScreenState extends State<AttendanceScreen> {
  DateTime? _month;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final st = s.student(widget.studentId);
    final start = s.termStartFor(st.sectionId);
    final first = DateTime(start.year, start.month);
    final last = DateTime(s.today.year, s.today.month);
    final month = _month ?? last;
    final monthEnd = DateTime(month.year, month.month + 1, 0);
    final to = monthEnd.isAfter(s.today) ? s.today : monthEnd;
    final m = s.attendanceSummary(st.id, month, to);
    final t = s.attendanceSummary(st.id, start, s.today);
    String pct(({int present, int absent, int leave, int days, int leftEarly}) x) => x.days == 0 ? '-' : '${(x.present / x.days * 100).round()}%';

    final events = <(DateTime, String, Tone)>[];
    for (var d = month; !d.isAfter(to); d = d.add(const Duration(days: 1))) {
      final rm = s.rollMark(st.id, dayKey(d));
      final mk = s.dayMark(st.id, dayKey(d));
      if (mk == Mark.absent) events.add((d, 'Absent${rm?.note == null ? '' : ': ${rm!.note}'}', Tone.bad));
      if (mk == Mark.leave) events.add((d, 'On leave${rm?.note == null ? '' : ': ${rm!.note}'}', Tone.warn));
      if (mk == Mark.present && rm?.leftAtPeriod != null) events.add((d, 'Left after period ${rm!.leftAtPeriod}${rm.note == null ? '' : ': ${rm.note}'}', Tone.info));
    }

    return ProtoPage(
      title: 'Attendance',
      stage: 2,
      children: [
        Muted('${st.name} · ${s.sectionOf(st).label}'),
        Row(
          children: [
            IconButton(tooltip: 'Previous month', onPressed: month.isAfter(first) ? () => setState(() => _month = DateTime(month.year, month.month - 1)) : null, icon: const Icon(Icons.chevron_left)),
            Expanded(
              child: Text(fmtMonth(month), textAlign: TextAlign.center, style: display(18)),
            ),
            IconButton(tooltip: 'Next month', onPressed: month.isBefore(last) ? () => setState(() => _month = DateTime(month.year, month.month + 1)) : null, icon: const Icon(Icons.chevron_right)),
          ],
        ),
        _MonthGrid(studentId: st.id, month: month),
        const PillWrap([Pill('Present', tone: Tone.good), Pill('Absent', tone: Tone.bad), Pill('Leave', tone: Tone.warn), Pill('Left early', tone: Tone.info), Pill('No roll call', tone: Tone.mute)]),
        StatRow([
          StatTile(value: pct(m), label: '${monthShort(month.month)}, ${m.present} of ${m.days} days', tone: Tone.accent),
          StatTile(value: pct(t), label: 'Term so far, ${t.present} of ${t.days}'),
        ]),
        ProtoCard(child: Column(children: [KV('Absent this month', '${m.absent}'), KV('On leave this month', '${m.leave}'), KV('Left early this month', '${m.leftEarly}')])),
        if (events.isNotEmpty) ...[
          const SectionHeader('This month'),
          ListCard([
            for (final e in events)
              RowTile(
                title: fmtDay(e.$1),
                subtitle: e.$2,
                trailing: Container(
                  width: 10,
                  height: 10,
                  decoration: BoxDecoration(color: e.$3.fg, shape: BoxShape.circle),
                ),
              ),
          ]),
        ],
        if (st.guardianIds.contains(s.meId))
          OutlinedButton.icon(
            key: const ValueKey('ask-leave'),
            onPressed: () => push(context, AskLeaveScreen(studentId: st.id)),
            icon: const Icon(Icons.event_busy_outlined),
            label: const Text('Ask for leave'),
          ),
        ...childLeaveList(context, st.id, title: 'Leave asked'),
        const Muted('A child who leaves during the day still counts as present. If a mark looks wrong, call the school office.', size: 12),
      ],
    );
  }
}

class _MonthGrid extends StatelessWidget {
  const _MonthGrid({required this.studentId, required this.month});
  final String studentId;
  final DateTime month;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final days = DateTime(month.year, month.month + 1, 0).day;
    // Weeks of school days (Mon to Fri).
    final weeks = <List<DateTime?>>[];
    var week = List<DateTime?>.filled(5, null);
    for (var i = 1; i <= days; i++) {
      final d = DateTime(month.year, month.month, i);
      if (d.weekday > 5) continue;
      week[d.weekday - 1] = d;
      if (d.weekday == 5 || i == days) {
        weeks.add(week);
        week = List<DateTime?>.filled(5, null);
      }
    }
    if (week.any((d) => d != null)) weeks.add(week);

    Widget cell(DateTime? d) {
      if (d == null) return const SizedBox(height: 40);
      final future = d.isAfter(s.today);
      final mk = future ? null : s.dayMark(studentId, dayKey(d));
      final left = mk == Mark.present && s.rollMark(studentId, dayKey(d))?.leftAtPeriod != null;
      final tone = future
          ? null
          : switch (mk) {
              null => Tone.mute,
              Mark.present => left ? Tone.info : Tone.good,
              Mark.absent => Tone.bad,
              Mark.leave => Tone.warn,
            };
      final isToday = d == s.today;
      return Container(
        height: 40,
        margin: const EdgeInsets.all(2),
        alignment: Alignment.center,
        decoration: BoxDecoration(
          color: tone?.bg ?? AppColors.bg,
          borderRadius: BorderRadius.circular(AppRadius.sm),
          border: Border.all(color: isToday ? AppColors.accent : AppColors.line, width: isToday ? 1.6 : 1),
        ),
        child: Text(
          '${d.day}',
          style: TextStyle(fontWeight: FontWeight.w600, color: tone?.fg ?? AppColors.muted),
        ),
      );
    }

    return ProtoCard(
      padding: const EdgeInsets.all(8),
      child: Column(
        children: [
          Row(
            children: [
              for (final n in ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'])
                Expanded(
                  child: Text(
                    n,
                    textAlign: TextAlign.center,
                    style: const TextStyle(fontSize: 12, color: AppColors.muted, fontWeight: FontWeight.w600),
                  ),
                ),
            ],
          ),
          const SizedBox(height: 4),
          for (final w in weeks) Row(children: [for (final d in w) Expanded(child: cell(d))]),
        ],
      ),
    );
  }
}

// ---- timetable ---------------------------------------------------------------------------

final _pickedDay = Expando<Map<String, int>>('pickedWeekday');

/// A class timetable by weekday, today first and the current period marked.
/// Used by the parent's timetable screen and the student's Timetable section.
List<Widget> timetableView(BuildContext context, String sectionId) {
  final s = context.store;
  final todayWd = s.today.weekday;
  final map = _pickedDay[s] ??= {};
  final wd = map[sectionId] ?? (todayWd <= 5 ? todayWd : 1);
  final slots = s.timetableForSectionOn(sectionId, wd);
  const names = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'];
  return [
    SizedBox(
      height: 40,
      child: ListView(
        scrollDirection: Axis.horizontal,
        children: [
          for (var d = 1; d <= 5; d++)
            Padding(
              padding: const EdgeInsets.only(right: 8),
              child: ChoiceChip(
                label: Text(d == todayWd ? '${names[d - 1]}, today' : names[d - 1]),
                selected: d == wd,
                showCheckmark: false,
                onSelected: (_) {
                  map[sectionId] = d;
                  context.storeRead.commit();
                },
              ),
            ),
        ],
      ),
    ),
    if (slots.isEmpty)
      const EmptyState('No timetable published for this day yet', icon: Icons.calendar_view_week_outlined)
    else
      ListCard([
        for (final t in slots)
          Builder(
            builder: (_) {
              final start = ProtoStore.periodTimes[(t.period - 1).clamp(0, ProtoStore.periodTimes.length - 1)];
              final p = start.split(':').map(int.parse).toList();
              final begins = DateTime(s.today.year, s.today.month, s.today.day, p[0], p[1]);
              final now = wd == todayWd && !s.now.isBefore(begins) && s.now.isBefore(begins.add(const Duration(minutes: 45)));
              return Container(
                color: now ? AppColors.accentSoft : null,
                child: RowTile(
                  leading: SizedBox(
                    width: 48,
                    child: Column(
                      children: [
                        Text('P${t.period}', style: const TextStyle(fontWeight: FontWeight.w700)),
                        Muted(start, size: 12),
                      ],
                    ),
                  ),
                  title: t.subject,
                  subtitle: s.slotFacilitatorName(t),
                  trailing: now ? const Pill('Now', tone: Tone.accent) : null,
                ),
              );
            },
          ),
      ]),
    if (wd == todayWd && s.substitutions.any((x) => x.sectionId == sectionId && x.day == s.todayKey)) const Muted('Some periods today are covered by another facilitator.', size: 12),
  ];
}

class TimetableScreen extends StatelessWidget {
  const TimetableScreen({super.key, required this.sectionId});
  final String sectionId;
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    return ProtoPage(title: 'Timetable, ${s.section(sectionId).label}', stage: 3, children: timetableView(context, sectionId));
  }
}

// ---- library -------------------------------------------------------------------------------

/// The books a child has out. Used by the parent screen and the student section.
List<Widget> libraryList(BuildContext context, String studentId) {
  final s = context.store;
  final loans = s.loansOf(studentId);
  return [
    if (loans.isEmpty) const EmptyState('No library books borrowed right now', icon: Icons.local_library_outlined) else for (final l in loans) LoanCard(loan: l),
    Muted('Books are lent for ${s.schoolById(s.student(studentId).schoolId).loanDays} days. Return them at the library, where the librarian scans them back in.', size: 12),
  ];
}

/// One borrowed copy: title, author, when it was borrowed and when it is due.
/// Overdue loans are flagged in red. Used for students and for staff.
class LoanCard extends StatelessWidget {
  const LoanCard({super.key, required this.loan});
  final Loan loan;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final l = loan;
    final book = s.bookByAccession(l.accession);
    final overdue = l.due.isBefore(s.today);
    final dueSoon = !overdue && !l.due.isAfter(s.today.add(const Duration(days: 2)));
    return ProtoCard(
      accent: overdue ? AppColors.bad : null,
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const PhotoPlaceholder(label: '', width: 44, height: 60, icon: Icons.menu_book_outlined),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                CardTitle(s.bookTitle(l)),
                if (book != null) Muted(book.author, maxLines: 1),
                Muted('Borrowed ${fmtDay(l.out)} · copy ${l.accession}', size: 12),
                const SizedBox(height: 6),
                PillWrap([Pill(overdue ? 'Overdue, was due ${fmtDay(l.due)}' : 'Due back ${fmtDay(l.due)}', tone: overdue ? Tone.bad : (dueSoon ? Tone.warn : Tone.mute))]),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class LibraryScreen extends StatelessWidget {
  const LibraryScreen({super.key, required this.studentId});
  final String studentId;
  @override
  Widget build(BuildContext context) {
    final st = context.store.student(studentId);
    return ProtoPage(title: 'Library books', stage: 5, children: [Muted(st.name), ...libraryList(context, studentId)]);
  }
}

// ---- enrichment programs ------------------------------------------------------------------------

/// A program card: when it is and what it costs. The rest is one tap away.
class ProgramCard extends StatelessWidget {
  const ProgramCard({super.key, required this.program, required this.studentId, this.action});
  final Program program;
  final String studentId;
  final Widget? action;

  void _details(BuildContext context) => showSheet<void>(
    context: context,
    builder: (c) {
      final s = c.store;
      final p = program;
      final left = p.places - p.enrolledIds.length;
      final sessions = p.sessions.values.where((m) => m.containsKey(studentId)).toList();
      return SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(20, 0, 20, 20),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(p.name, style: display(18)),
              const SizedBox(height: 8),
              KV('When', p.schedule),
              KV('Cost', '${nu(p.monthlyFee)} a month'),
              KV('Run by', s.personOrNull(p.instructorId)?.name ?? 'Visiting instructor'),
              if (p.enrolledIds.contains(studentId))
                KV('Attendance', sessions.isEmpty ? 'No sessions yet' : 'Came to ${sessions.where((m) => m[studentId] == true).length} of ${sessions.length}')
              else
                KV('Places', left > 0 ? '$left left' : 'Full'),
            ],
          ),
        ),
      );
    },
  );

  Widget _line(IconData icon, String text) => Padding(
    padding: const EdgeInsets.only(top: 6),
    child: Row(
      children: [
        Icon(icon, size: 18, color: AppColors.muted),
        const SizedBox(width: 8),
        Expanded(child: Text(text)),
      ],
    ),
  );

  @override
  Widget build(BuildContext context) {
    final p = program;
    return ProtoCard(
      onTap: () => _details(context),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Expanded(child: CardTitle(p.name)),
              const Icon(Icons.info_outline, size: 20, color: AppColors.muted),
            ],
          ),
          _line(Icons.schedule, p.schedule),
          _line(Icons.payments_outlined, '${nu(p.monthlyFee)} a month'),
          if (p.waitlistIds.contains(studentId)) _line(Icons.hourglass_top, 'On the waiting list. The school will tell you when there is a place.'),
          if (action != null) ...[const SizedBox(height: 12), action!],
        ],
      ),
    );
  }
}

class ProgramsScreen extends StatelessWidget {
  const ProgramsScreen({super.key, required this.studentId});
  final String studentId;

  Future<void> _request(BuildContext context, Program p) async {
    final s = context.storeRead;
    final st = s.student(studentId);
    final full = s.isFull(p);
    final ok = await confirmSheet(
      context,
      title: full ? 'Join the waiting list?' : 'Ask for a place?',
      body: full
          ? '${p.name} is full. The office will put ${firstName(st.name)} on the waiting list and tell you when a place opens.'
          : 'The office will reply in the app. Once they approve, ${nu(p.monthlyFee)} a month is added to ${firstName(st.name)}\'s fees.',
      confirm: full ? 'Join the waiting list' : 'Ask for a place',
    );
    if (!ok || !context.mounted) return;
    final err = s.requestProgramPlace(p.id, studentId);
    toast(context, err ?? 'Sent to the office. You will be told when they reply.');
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final st = s.student(studentId);
    final mine = s.programsOf(studentId);
    final open = s.programsOpenTo(studentId);
    final cls = s.sectionOf(st).cls;
    return ProtoPage(
      title: 'Enrichment programs',
      stage: 5,
      children: [
        const Muted('Extra activities outside class hours. You choose if your child joins.'),
        SectionHeader('${firstName(st.name)} goes to'),
        if (mine.isEmpty) const EmptyState('Nothing yet', message: 'Pick one below to ask for a place.', icon: Icons.palette_outlined, compact: true) else for (final p in mine) ProgramCard(program: p, studentId: studentId),
        SectionHeader('${firstName(st.name)} can join'),
        if (open.isEmpty)
          EmptyState('Nothing open to class $cls right now', icon: Icons.palette_outlined)
        else
          for (final p in open)
            Builder(
              builder: (_) {
                final req = s.openRequest(p.id, studentId);
                final full = s.isFull(p);
                return ProgramCard(
                  program: p,
                  studentId: studentId,
                  action: req != null
                      ? PillWrap([
                          Pill(
                            req.status == RequestStatus.waitlisted
                                ? 'On the waiting list'
                                : full
                                ? 'You asked for the waiting list'
                                : 'You asked. Waiting for the school',
                            tone: Tone.info,
                            icon: Icons.hourglass_top,
                          ),
                        ])
                      : p.waitlistIds.contains(studentId)
                      ? null
                      : OutlinedButton(key: Key('request-${p.id}'), onPressed: s.online ? () => _request(context, p) : null, child: Text(full ? 'Full. Join the waiting list' : 'Ask for a place')),
                );
              },
            ),
        const Muted('Asking is free. You pay only after the school gives your child a place.', size: 12),
      ],
    );
  }
}
