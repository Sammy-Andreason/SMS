import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import 'facilitator_store.dart';
import 'student_sheet.dart';

/// The first day of the current term (Term 1 2027). The prototype's terms have no dates.
final termStart = DateTime(2027, 2, 15);

extension MarkLabel on Mark {
  String get label => switch (this) {
    Mark.present => 'Present',
    Mark.absent => 'Absent',
    Mark.leave => 'Leave',
  };
  Tone get tone => switch (this) {
    Mark.present => Tone.good,
    Mark.absent => Tone.bad,
    Mark.leave => Tone.warn,
  };
  Mark get next => Mark.values[(index + 1) % Mark.values.length];
}

const _preNote = 'Leave asked by parent';

/// Attendance section: the morning roll call for my class, plus period
/// attendance and reports.
class AttendanceTab extends StatefulWidget {
  const AttendanceTab({super.key});
  @override
  State<AttendanceTab> createState() => _AttendanceTabState();
}

class _AttendanceTabState extends State<AttendanceTab> {
  String? _sectionId;
  Map<String, RollMark> _marks = {};
  bool _dirty = false;

  void _load(ProtoStore s, String sectionId) {
    _sectionId = sectionId;
    final rc = s.rollCall(sectionId, s.todayKey);
    // A deep copy: the store compares the new marks with the saved ones.
    _marks = {for (final e in (rc?.marks ?? {}).entries) e.key: RollMark(e.value.mark, leftAtPeriod: e.value.leftAtPeriod, note: e.value.note)};
    // Leave a parent asked for and I accepted: pre-marked until the roll call is saved.
    if (rc == null) {
      for (final st in s.studentsIn(sectionId)) {
        _preMark(s, st.id);
      }
    }
    _dirty = false;
  }

  void _preMark(ProtoStore s, String studentId) {
    final l = s.acceptedLeaveOn(studentId, s.todayKey);
    if (l != null) _marks[studentId] = RollMark(Mark.leave, note: '$_preNote. ${l.why}');
  }

  void _answer(ProtoStore s, ChildLeave l, bool accept) {
    if (!needOnline(context)) return;
    s.answerChildLeave(l.id, accept: accept);
    final st = s.student(l.studentId);
    final saved = s.rollCall(st.sectionId, s.todayKey) != null;
    // With unsaved taps the screen keeps its own marks, so pre-mark here too.
    if (accept && !saved && st.sectionId == _sectionId) setState(() => _preMark(s, st.id));
    toast(
      context,
      accept
          ? (saved && l.covers(s.today)
                ? 'Accepted. Today\'s roll call is already saved: change ${firstName(st.name)}\'s mark there if needed.'
                : 'Accepted. ${firstName(st.name)} is marked On leave in roll call for those days.')
          : 'Declined. The family is told.',
    );
  }

  Mark _markOf(String id) => _marks[id]?.mark ?? Mark.present;

  void _cycle(String id) {
    setState(() {
      final m = _marks.putIfAbsent(id, () => RollMark(Mark.present));
      m.mark = m.mark.next;
      if (m.mark != Mark.leave && (m.note?.startsWith(_preNote) ?? false)) m.note = null;
      _dirty = true;
    });
  }

  void _save(ProtoStore s) {
    // Keep departures and notes saved since this screen loaded (period attendance).
    final saved = s.rollCall(_sectionId!, s.todayKey)?.marks ?? {};
    for (final e in saved.entries) {
      final m = _marks.putIfAbsent(e.key, () => RollMark(Mark.present));
      m.leftAtPeriod ??= e.value.leftAtPeriod;
      m.note ??= e.value.note;
    }
    final keep = {
      for (final e in _marks.entries)
        if (e.value.mark != Mark.present || e.value.leftAtPeriod != null || e.value.note != null) e.key: e.value,
    };
    s.saveRollCall(_sectionId!, keep);
    final absent = keep.values.where((m) => m.mark == Mark.absent).length;
    toast(context, s.online ? 'Roll call saved.${absent > 0 ? ' Families of ${plural(absent, 'absent student')} are told.' : ''}' : 'Saved on this phone. It sends when you are back online.');
    setState(() => _load(s, _sectionId!));
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final mine = s.myRollCallSections;
    final links = ListCard([
      RowTile(
        leading: const Icon(Icons.schedule_outlined, color: AppColors.accent),
        title: 'Period attendance',
        subtitle: s.school.periodAttendanceOn ? 'Who is in a class, period by period' : 'Switched off by the school',
        onTap: s.school.periodAttendanceOn ? () => push(context, const PeriodAttendanceScreen()) : null,
      ),
      RowTile(
        leading: const Icon(Icons.insights_outlined, color: AppColors.accent),
        title: 'Attendance reports',
        subtitle: 'Month and term, absentees, leave',
        onTap: () => push(context, const AttendanceReportScreen()),
      ),
    ]);

    if (mine.isEmpty) {
      return TabBody(
        children: [
          SectionHeader('Attendance', subtitle: fmtDay(s.now)),
          const Note('Morning roll call is taken by the class facilitator. You can take period attendance for the classes you teach.'),
          links,
          const PendingQueue(),
        ],
      );
    }
    if (_sectionId == null || !mine.any((x) => x.id == _sectionId)) {
      _load(s, mine.first.id);
    } else if (!_dirty) {
      _load(s, _sectionId!); // pick up changes saved elsewhere, such as a departure
    }
    final sec = s.section(_sectionId!);
    final students = s.studentsIn(sec.id);
    final rc = s.rollCall(sec.id, s.todayKey);
    final absent = students.where((x) => _markOf(x.id) == Mark.absent).length;
    final leave = students.where((x) => _markOf(x.id) == Mark.leave).length;

    return TabBody(
      children: [
        SectionHeader('Roll call, ${sec.label}', subtitle: '${fmtDay(s.now)} · tap a name to change'),
        if (mine.length > 1)
          Wrap(
            spacing: 8,
            children: [for (final x in mine) ChoiceChip(label: Text(x.label), selected: x.id == sec.id, onSelected: (_) => setState(() => _load(s, x.id)))],
          ),
        if (rc == null)
          const Note('Not taken yet today. Everyone starts present: tap only those who are absent or on leave.', tone: Tone.warn)
        else
          Note(
            '${rc.synced ? 'Saved' : 'Saved on this phone'} by ${s.person(rc.byId).name} at ${fmtTime(rc.at)}.${rc.synced ? '' : ' It sends when online.'} You can change it: the later mark wins.',
            tone: rc.synced ? Tone.good : Tone.warn,
            icon: rc.synced ? Icons.check_circle_outline : Icons.cloud_off_outlined,
          ),
        StatRow([
          StatTile(value: '${students.length - absent - leave}', label: 'Present', tone: Tone.good),
          StatTile(value: '$absent', label: 'Absent', tone: absent > 0 ? Tone.bad : null),
          StatTile(value: '$leave', label: 'Leave', tone: leave > 0 ? Tone.warn : null),
        ]),
        FilledButton.icon(
          key: const ValueKey('save-roll-call'),
          onPressed: rc != null && !_dirty ? null : () => _save(s),
          icon: const Icon(Icons.check),
          label: Text(rc == null ? 'Save roll call' : (_dirty ? 'Save changes' : 'Saved')),
        ),
        ...leaveAskedCards(s, sec.id, (l, accept) => _answer(s, l, accept)),
        ListCard([
          for (final st in students)
            _RollRow(key: ValueKey('roll-${st.id}'), student: st, mark: _markOf(st.id), left: _marks[st.id]?.leftAtPeriod, onTap: () => _cycle(st.id), onInfo: () => showStudentSheet(context, st)),
        ]),
        const PendingQueue(),
        links,
      ],
    );
  }
}

/// "Leave asked by parents" for a class: waiting requests to answer, and
/// accepted ones ahead. Used by whoever takes the class's roll call today.
List<Widget> leaveAskedCards(ProtoStore s, String sectionId, void Function(ChildLeave l, bool accept) answer) {
  final asked = s.leaveAskedFor(sectionId);
  final ahead = s.leaveAcceptedAhead(sectionId);
  if (asked.isEmpty && ahead.isEmpty) return const [];
  return [
    SectionHeader('Leave asked by parents', subtitle: asked.isEmpty ? null : '${asked.length} to answer'),
    for (final l in asked)
      ProtoCard(
        key: ValueKey('child-leave-${l.id}'),
        accent: AppColors.warn,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(s.student(l.studentId).name, style: const TextStyle(fontWeight: FontWeight.w700)),
            Muted('${fmtRange(l.from, l.to)} · ${l.why}'),
            Muted('Asked by ${s.person(l.byId).name}, ${fmtDayTime(l.at)}', size: 12),
            const SizedBox(height: 8),
            Row(
              children: [
                Expanded(
                  child: FilledButton(key: ValueKey('child-leave-${l.id}-accept'), onPressed: () => answer(l, true), child: const Text('Accept')),
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: OutlinedButton(key: ValueKey('child-leave-${l.id}-decline'), onPressed: () => answer(l, false), child: const Text('Decline')),
                ),
              ],
            ),
          ],
        ),
      ),
    if (ahead.isNotEmpty)
      ListCard([
        for (final l in ahead)
          RowTile(
            key: ValueKey('child-leave-${l.id}'),
            title: s.student(l.studentId).name,
            subtitle: '${fmtRange(l.from, l.to)} · ${l.why}',
            trailing: Pill(l.status.label, tone: Tone.good),
          ),
      ]),
  ];
}

class _RollRow extends StatelessWidget {
  const _RollRow({super.key, required this.student, required this.mark, required this.onTap, required this.onInfo, this.left});
  final Student student;
  final Mark mark;
  final int? left;
  final VoidCallback onTap;
  final VoidCallback onInfo;
  @override
  Widget build(BuildContext context) => InkWell(
    onTap: onTap,
    onLongPress: onInfo,
    child: Padding(
      padding: const EdgeInsets.fromLTRB(14, 6, 4, 6),
      child: Row(
        children: [
          Avatar(student.name, size: 32, tone: mark == Mark.present ? Tone.mute : mark.tone),
          const SizedBox(width: 10),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [StudentName(student), if (left != null) Muted('Left after period $left', size: 12)]),
          ),
          Pill(mark.label, tone: mark.tone),
          IconButton(
            tooltip: 'Student info',
            visualDensity: VisualDensity.compact,
            onPressed: onInfo,
            icon: const Icon(Icons.info_outline, size: 20, color: AppColors.muted),
          ),
        ],
      ),
    ),
  );
}

/// Records saved on this phone while offline, waiting to send.
class PendingQueue extends StatelessWidget {
  const PendingQueue({super.key});
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    if (s.pending.isEmpty) return const SizedBox.shrink();
    return ProtoCard(
      accent: AppColors.warn,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text('Waiting to send (${s.pending.length})', style: const TextStyle(fontWeight: FontWeight.w700)),
          const Muted('Saved on this phone. Sends by itself when you are back online.', size: 12),
          const SizedBox(height: 6),
          for (final p in s.pending)
            Padding(
              padding: const EdgeInsets.only(top: 4),
              child: Row(
                children: [
                  const Icon(Icons.cloud_upload_outlined, size: 18, color: AppColors.warn),
                  const SizedBox(width: 8),
                  Expanded(child: Text(p.label)),
                  Muted(fmtTime(p.at)),
                ],
              ),
            ),
        ],
      ),
    );
  }
}

// ---- period attendance --------------------------------------------------------------

enum _P { here, absent, left }

/// Period attendance: who is in, flag absent and left early.
class PeriodAttendanceScreen extends StatefulWidget {
  const PeriodAttendanceScreen({super.key, this.sectionId, this.period});
  final String? sectionId;
  final int? period;
  @override
  State<PeriodAttendanceScreen> createState() => _PeriodAttendanceScreenState();
}

class _PeriodAttendanceScreenState extends State<PeriodAttendanceScreen> {
  late String _sectionId;
  late int _period;
  Map<String, _P> _flags = {};
  bool _ready = false;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (_ready) return;
    _ready = true;
    final s = context.storeRead;
    if (widget.sectionId != null && widget.period != null) {
      _sectionId = widget.sectionId!;
      _period = widget.period!;
    } else {
      // Preselect from my timetable: the period that has started most recently.
      final slots = s.timetableForFacilitator(s.meId!, s.today);
      final started = slots.where((t) => !s.periodStart(t.period).isAfter(s.now)).toList();
      final pick = started.isNotEmpty ? started.last : slots.firstOrNull;
      _sectionId = pick?.sectionId ?? s.myTeachingSections.first.id;
      _period = pick?.period ?? 1;
    }
    _loadFlags(s);
  }

  void _loadFlags(ProtoStore s) {
    final rec = s.periodRecord(_sectionId, _period);
    _flags = {};
    if (rec != null) {
      for (final id in rec.absentIds) {
        _flags[id] = _P.absent;
      }
      for (final id in rec.leftIds) {
        _flags[id] = _P.left;
      }
      return;
    }
    for (final st in s.studentsIn(_sectionId)) {
      final m = s.dayMark(st.id, s.todayKey);
      final left = s.rollMark(st.id, s.todayKey)?.leftAtPeriod;
      // Before roll call, leave the class facilitator accepted counts as away.
      final onLeave = m == null && s.acceptedLeaveOn(st.id, s.todayKey) != null;
      if (m == Mark.absent || m == Mark.leave || onLeave || (left != null && left < _period)) _flags[st.id] = _P.absent;
    }
  }

  String _subject(ProtoStore s) {
    final slot = s.timetableForSectionOn(_sectionId, s.now.weekday).where((t) => t.period == _period).firstOrNull;
    return slot?.subject ?? s.subjectsICanUse(_sectionId).firstOrNull ?? 'Class';
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final students = s.studentsIn(_sectionId);
    final absent = students.where((x) => _flags[x.id] == _P.absent).length;
    final left = students.where((x) => _flags[x.id] == _P.left).length;
    final here = students.length - absent - left;
    final rec = s.periodRecord(_sectionId, _period);
    final sections = {
      for (final x in s.myTeachingSections) x.id: x.label,
      // Classes I cover today, for a facilitator on cover.
      for (final t in s.timetableForFacilitator(s.meId!, s.today)) t.sectionId: s.section(t.sectionId).label,
    };
    if (!sections.containsKey(_sectionId)) sections[_sectionId] = s.section(_sectionId).label;

    return ProtoPage(
      title: 'Period attendance',
      stage: 2,
      bottom: FilledButton(
        key: const ValueKey('confirm-head-count'),
        onPressed: () {
          s.savePeriod(
            sectionId: _sectionId,
            period: _period,
            subject: _subject(s),
            absentIds: {
              for (final e in _flags.entries)
                if (e.value == _P.absent) e.key,
            },
            leftIds: {
              for (final e in _flags.entries)
                if (e.value == _P.left) e.key,
            },
          );
          toast(context, s.online ? 'Period attendance saved: $here of ${students.length} here.' : 'Saved on this phone. It sends when you are back online.');
          Navigator.pop(context);
        },
        child: Text('Save attendance: $here of ${students.length} here'),
      ),
      children: [
        Row(
          children: [
            Expanded(
              child: Picker<String>(
                key: ValueKey('pa-sec-$_sectionId'),
                label: 'Class',
                value: _sectionId,
                items: sections,
                onChanged: (v) => setState(() {
                  _sectionId = v!;
                  _loadFlags(s);
                }),
              ),
            ),
            const SizedBox(width: 10),
            Expanded(
              child: Picker<int>(
                key: ValueKey('pa-per-$_period'),
                label: 'Period',
                value: _period,
                items: {for (var p = 1; p <= 7; p++) p: '$p, ${ProtoStore.periodTimes[p - 1]}'},
                onChanged: (v) => setState(() {
                  _period = v!;
                  _loadFlags(s);
                }),
              ),
            ),
          ],
        ),
        KV('Subject', _subject(s)),
        if (rec != null) Note('Saved by ${s.person(rec.byId).name} at ${fmtTime(rec.at)}. Saving again replaces it.', tone: Tone.good, icon: Icons.check_circle_outline),
        const Muted('Everyone starts here. Tap a name: absent, then left early (recorded with this period). Absent at roll call is filled in for you.'),
        StatRow([
          StatTile(value: '$here', label: 'Here', tone: Tone.good),
          StatTile(value: '$absent', label: 'Absent', tone: absent > 0 ? Tone.bad : null),
          StatTile(value: '$left', label: 'Left early', tone: left > 0 ? Tone.warn : null),
        ]),
        ListCard([
          for (final st in students)
            InkWell(
              key: ValueKey('pa-${st.id}'),
              onTap: () => setState(() => _flags[st.id] = _P.values[((_flags[st.id] ?? _P.here).index + 1) % 3]),
              onLongPress: () => showStudentSheet(context, st),
              child: Padding(
                padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                child: Row(
                  children: [
                    Expanded(child: StudentName(st)),
                    const SizedBox(width: 8),
                    switch (_flags[st.id] ?? _P.here) {
                      _P.here => const Pill('Here', tone: Tone.good),
                      _P.absent => const Pill('Absent', tone: Tone.bad),
                      _P.left => Pill('Left, period $_period', tone: Tone.warn),
                    },
                  ],
                ),
              ),
            ),
        ]),
        const PendingQueue(),
      ],
    );
  }
}

// ---- reports ------------------------------------------------------------------------

enum _Range { month, lastMonth, term }

class AttendanceReportScreen extends StatefulWidget {
  const AttendanceReportScreen({super.key});
  @override
  State<AttendanceReportScreen> createState() => _AttendanceReportScreenState();
}

class _AttendanceReportScreenState extends State<AttendanceReportScreen> {
  String? _sectionId;
  _Range _range = _Range.month;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final sections = s.myTeachingSections;
    if (sections.isEmpty) return const ProtoPage(title: 'Attendance reports', stage: 2, children: [EmptyState('You have no classes this year')]);
    _sectionId ??= sections.first.id;
    final sec = s.section(_sectionId!);
    final students = s.studentsIn(sec.id);
    final today = s.today;
    final monthStart = DateTime(today.year, today.month, 1);
    final (from, to) = switch (_range) {
      _Range.month => (monthStart, today),
      _Range.lastMonth => (DateTime(today.year, today.month - 1, 1), monthStart.subtract(const Duration(days: 1))),
      _Range.term => (termStart, today),
    };
    final rows = [for (final st in students) (st: st, sum: s.attendanceSummary(st.id, from, to))];
    final totalDays = rows.fold(0, (a, r) => a + r.sum.days);
    final totalPresent = rows.fold(0, (a, r) => a + r.sum.present);
    final classPct = totalDays == 0 ? null : totalPresent / totalDays * 100;
    final rcToday = s.rollCall(sec.id, s.todayKey);
    final outToday = rcToday == null ? <MapEntry<String, RollMark>>[] : rcToday.marks.entries.where((e) => e.value.mark != Mark.present || e.value.leftAtPeriod != null).toList();
    final leaveRows = rows.where((r) => r.sum.leave > 0).toList()..sort((a, b) => b.sum.leave.compareTo(a.sum.leave));

    return ProtoPage(
      title: 'Attendance reports',
      stage: 2,
      children: [
        Picker<String>(
          label: 'Class',
          value: sec.id,
          items: {for (final x in sections) x.id: '${x.label}${s.isClassFacilitatorOf(x.id) ? ' (my class)' : ''}'},
          onChanged: (v) => setState(() => _sectionId = v),
        ),
        Wrap(
          spacing: 8,
          children: [
            for (final r in _Range.values)
              ChoiceChip(
                label: Text(switch (r) {
                  _Range.month => monthName(today.month),
                  _Range.lastMonth => monthName(DateTime(today.year, today.month - 1).month),
                  _Range.term => 'Term so far',
                }),
                selected: _range == r,
                onSelected: (_) => setState(() => _range = r),
              ),
          ],
        ),
        Muted('${fmtDay(from)} to ${fmtDay(to)} · days with a roll call'),
        StatRow([
          StatTile(value: classPct == null ? '-' : '${classPct.round()}%', label: 'Class present'),
          StatTile(value: '${outToday.where((e) => e.value.mark == Mark.absent).length}', label: 'Absent today'),
          StatTile(value: '${outToday.where((e) => e.value.mark == Mark.leave).length}', label: 'Leave today'),
        ]),
        const SectionHeader('Today'),
        if (rcToday == null)
          const Note('Roll call is not taken yet today.', tone: Tone.warn)
        else if (outToday.isEmpty)
          const Note('Everyone is present today.', tone: Tone.good, icon: Icons.check_circle_outline)
        else
          ListCard([
            for (final e in outToday)
              RowTile(
                title: s.student(e.key).name,
                subtitle: e.value.mark == Mark.present ? 'Left after period ${e.value.leftAtPeriod}${e.value.note != null ? ' · ${e.value.note}' : ''}' : e.value.note,
                trailing: Pill(e.value.mark == Mark.present ? 'Left early' : e.value.mark.label, tone: e.value.mark == Mark.present ? Tone.warn : e.value.mark.tone),
                onTap: () => showStudentSheet(context, s.student(e.key)),
              ),
          ]),
        const SectionHeader('Leave'),
        if (leaveRows.isEmpty)
          const Muted('No leave in this period.')
        else
          ListCard([
            for (final r in leaveRows)
              RowTile(
                title: r.st.name,
                trailing: Text(plural(r.sum.leave, 'day'), style: const TextStyle(fontWeight: FontWeight.w600)),
              ),
          ]),
        const SectionHeader('Each student', subtitle: 'Days present'),
        ListCard([
          for (final r in rows)
            RowTile(
              leading: _pctBadge(r.sum.days == 0 ? null : r.sum.present / r.sum.days * 100),
              title: r.st.name,
              trailing: allergyFlagFor(s, r.st),
              subtitle: '${r.sum.present} present, ${r.sum.absent} absent, ${r.sum.leave} leave${r.sum.leftEarly > 0 ? ', left early ${r.sum.leftEarly}' : ''}',
              onTap: () => showStudentSheet(context, r.st),
            ),
        ]),
      ],
    );
  }

  Widget _pctBadge(double? pct) {
    final tone = pct == null ? Tone.mute : (pct >= 90 ? Tone.good : (pct >= 75 ? Tone.warn : Tone.bad));
    return Container(
      width: 48,
      padding: const EdgeInsets.symmetric(vertical: 6),
      alignment: Alignment.center,
      decoration: BoxDecoration(color: tone.bg, borderRadius: BorderRadius.circular(AppRadius.sm)),
      child: Text(
        pct == null ? '-' : '${pct.round()}%',
        style: TextStyle(color: tone.fg, fontWeight: FontWeight.w700, fontSize: 14),
      ),
    );
  }
}
