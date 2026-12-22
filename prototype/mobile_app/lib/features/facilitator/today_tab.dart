import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import '../shell/sections.dart';
import 'attendance_tab.dart';
import 'diary_tab.dart';
import 'facilitator_store.dart';
import 'program_register.dart';
import 'work_tab.dart';

/// Today section: my periods (with covers), roll call and period prompts, my
/// diary lines today, work to mark, and my programs.
class TodayTab extends StatelessWidget {
  const TodayTab({super.key});

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final slots = s.timetableForFacilitator(s.meId!, s.today);
    final noRoll = s.myRollCallSections.where((x) => s.rollCall(x.id, s.todayKey) == null).toList();
    final myLines = s.diary.where((e) => e.facilitatorId == s.meId && e.day == s.todayKey && !e.at.isAfter(s.now) && s.section(e.sectionId).schoolId == s.schoolId).toList()..sort((a, b) => a.at.compareTo(b.at));
    final toMark = s.myAssignments.where((a) => s.toMarkCount(a) > 0).toList();
    final covers = [for (final t in slots) ?s.coverFor(t.sectionId, t.period, s.today)];

    return TabBody(
      children: [
        Column(crossAxisAlignment: CrossAxisAlignment.start, children: [Muted('${dayName(s.now)} ${fmtDate(s.now)} · ${fmtTime(s.now)}')]),
        if (covers.isNotEmpty)
          ProtoCard(
            key: const ValueKey('covering-today'),
            accent: AppColors.warn,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text('You are covering ${plural(covers.length, 'period')} today', style: const TextStyle(fontWeight: FontWeight.w700)),
                Muted('For ${covers.map((c) => s.person(c.absentId).name).toSet().join(', ')}, on leave. Take period attendance for each one under My periods today.'),
              ],
            ),
          ),
        for (final sec in noRoll)
          ProtoCard(
            accent: AppColors.warn,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text('Roll call for ${sec.label} is not taken yet', style: const TextStyle(fontWeight: FontWeight.w700)),
                const Muted('Everyone starts present. Tap only the exceptions.'),
                const SizedBox(height: 10),
                FilledButton.icon(
                  key: ValueKey('take-roll-${sec.id}'),
                  onPressed: () => openSection(context, HomeSection.facilitatorAttendance),
                  icon: const Icon(Icons.fact_check_outlined),
                  label: const Text('Take roll call'),
                ),
              ],
            ),
          ),
        SectionHeader('My periods today', subtitle: plural(slots.length, 'period'), action: 'My week', onAction: () => push(context, const TimetableScreen())),
        if (slots.isEmpty && s.myRollCallSections.isEmpty) const EmptyState('No periods today', icon: Icons.event_available_outlined) else _Timeline(slots: slots),
        SectionHeader('My diary lines today', action: 'Diary', onAction: () => openSection(context, HomeSection.facilitatorDiary)),
        if (myLines.isEmpty)
          Muted(s.diaryReleased(s.todayKey) ? 'You have not written anything today.' : 'Nothing yet. The diary goes to parents at ${fmtTime(s.releaseTime(s.now))}.')
        else
          ListCard([
            for (final e in myLines)
              RowTile(
                title: '${s.section(e.sectionId).label} · ${e.subject}',
                subtitle: '${e.kind.label}${e.forStudentId != null ? ', private' : ''}: ${e.text}',
                onTap: () => openSection(context, HomeSection.facilitatorDiary),
              ),
          ]),
        SectionHeader('Homework to mark', action: 'Homework', onAction: () => openSection(context, HomeSection.facilitatorWork)),
        if (toMark.isEmpty)
          const Muted('Nothing waiting. Homework handed in shows up here.')
        else
          ListCard([
            for (final a in toMark)
              RowTile(
                title: a.title,
                subtitle: '${s.section(a.sectionId).label} · ${a.subject}',
                trailing: Pill('${s.toMarkCount(a)} to mark', tone: Tone.accent),
                onTap: () => push(context, AssignmentScreen(a.id)),
              ),
          ]),
        const MyProgramsCard(),
      ],
    );
  }
}

/// Today as a vertical line: the morning roll call for my class first, then
/// my periods in time order. The period running now is highlighted, the
/// next one is marked before the day starts, and past ones are muted.
class _Timeline extends StatelessWidget {
  const _Timeline({required this.slots});
  final List<TimetableSlot> slots;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final anyNow = slots.any((t) => s.periodState(t.period) == PeriodState.now);
    final next = anyNow ? null : slots.where((t) => s.periodState(t.period) == PeriodState.later).firstOrNull;
    final stops = [for (final sec in s.myRollCallSections) _rollCallStop(context, sec.id), for (final t in slots) _periodStop(context, t, identical(t, next))];
    return Column(
      key: const ValueKey('today-timeline'),
      children: [for (var i = 0; i < stops.length; i++) _Rail(stop: stops[i], last: i == stops.length - 1)],
    );
  }
}

/// One stop on the timeline: the time (or an icon) on the left, a dot on the
/// line, and the card. A white dot with a blue ring is still to come.
typedef _Stop = ({String time, String? sub, IconData? icon, Color dot, Widget card});

class _Rail extends StatelessWidget {
  const _Rail({required this.stop, required this.last});
  final _Stop stop;
  final bool last;

  @override
  Widget build(BuildContext context) {
    // A Stack, not IntrinsicHeight: the card sets the height (a Wrap of pills
    // reports too tall an intrinsic height), and the line runs down beside it.
    return Stack(
      children: [
        if (!last)
          Positioned(
            left: 46 + 9,
            top: 28,
            bottom: 0,
            child: Container(width: 2, color: AppColors.line),
          ),
        Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            SizedBox(
              width: 46,
              child: Padding(
                padding: const EdgeInsets.only(top: 12),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    if (stop.icon != null)
                      Icon(stop.icon, size: 20, color: AppColors.accent)
                    else
                      Text(
                        stop.time,
                        style: const TextStyle(fontWeight: FontWeight.w700, fontSize: AppType.sm, fontFeatures: [FontFeature.tabularFigures()]),
                      ),
                    if (stop.sub != null)
                      Text(
                        stop.sub!,
                        style: const TextStyle(fontSize: AppType.xs, color: AppColors.muted),
                      ),
                  ],
                ),
              ),
            ),
            SizedBox(
              width: 20,
              child: Padding(
                padding: const EdgeInsets.only(top: 16),
                child: Center(
                  child: Container(
                    width: 12,
                    height: 12,
                    decoration: BoxDecoration(
                      shape: BoxShape.circle,
                      color: stop.dot,
                      border: Border.all(color: stop.dot == AppColors.bg ? AppColors.accent : stop.dot, width: 2),
                    ),
                  ),
                ),
              ),
            ),
            const SizedBox(width: 6),
            Expanded(
              child: Padding(
                padding: EdgeInsets.only(bottom: last ? 0 : 8),
                child: stop.card,
              ),
            ),
          ],
        ),
      ],
    );
  }
}

/// The morning roll call for a class I am class facilitator of. It opens the
/// roll call in the Attendance section.
_Stop _rollCallStop(BuildContext context, String sectionId) {
  final s = context.store;
  final sec = s.section(sectionId);
  final rc = s.rollCall(sectionId, s.todayKey);
  return (
    time: '',
    sub: 'Roll call',
    icon: Icons.fact_check_outlined,
    dot: rc == null ? AppColors.warn : AppColors.line,
    card: ProtoCard(
      key: ValueKey('rollcall-$sectionId'),
      accent: rc == null ? AppColors.warn : null,
      padding: const EdgeInsets.all(12),
      onTap: () => openSection(context, HomeSection.facilitatorAttendance),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            'Morning roll call · ${sec.label}',
            style: TextStyle(fontWeight: FontWeight.w700, color: rc == null ? AppColors.ink : AppColors.muted),
          ),
          const SizedBox(height: 4),
          if (rc == null)
            const Wrap(
              spacing: 6,
              runSpacing: 6,
              children: [
                Pill('Not taken yet', tone: Tone.warn),
                Pill('Your class', tone: Tone.accent),
              ],
            )
          else
            Muted('Taken at ${fmtTime(rc.at)} by ${s.person(rc.byId).name}', size: AppType.xs),
        ],
      ),
    ),
  );
}

_Stop _periodStop(BuildContext context, TimetableSlot slot, bool isNext) {
  final s = context.store;
  final sec = s.section(slot.sectionId);
  final subject = FacilitatorStore.plainSubject(slot.subject);
  final cover = s.coverFor(slot.sectionId, slot.period, s.today);
  final rec = s.periodRecord(slot.sectionId, slot.period);
  final state = s.periodState(slot.period);
  final started = state != PeriodState.later;
  final on = s.school.periodAttendanceOn;
  final size = s.studentsIn(sec.id).length;
  final pills = <Widget>[
    if (state == PeriodState.now) const Pill('Now', tone: Tone.accent, icon: Icons.play_arrow_rounded),
    if (isNext) const Pill('Next', tone: Tone.info),
    if (cover != null) const Pill('Cover', tone: Tone.warn),
    // Period attendance: done or to do, said in words.
    if (on && rec != null) Pill('Attendance taken, ${size - rec.absentIds.length - rec.leftIds.length}/$size', tone: Tone.good, icon: Icons.check),
    if (on && rec == null && started) const Pill('Take attendance', tone: Tone.accent, icon: Icons.fact_check_outlined),
    if (s.periodDiaryWritten(slot.sectionId, slot.period)) const Pill('Diary written', tone: Tone.good, icon: Icons.check),
  ];
  final notes = [if (cover != null) 'Cover for ${s.person(cover.absentId).name}', if (rec != null) 'Saved ${fmtTime(rec.at)}'];
  final past = state == PeriodState.past;
  return (
    time: ProtoStore.periodTimes[slot.period - 1],
    sub: 'P${slot.period}',
    icon: null,
    dot: state == PeriodState.now ? AppColors.accent : (past ? AppColors.line : AppColors.bg),
    card: ProtoCard(
      key: ValueKey('period-${slot.sectionId}-${slot.period}'),
      accent: state == PeriodState.now ? AppColors.accent : null,
      padding: const EdgeInsets.fromLTRB(12, 10, 4, 10),
      onTap: on ? () => push(context, PeriodAttendanceScreen(sectionId: slot.sectionId, period: slot.period)) : null,
      child: Row(
        children: [
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  '${sec.label} · $subject',
                  style: TextStyle(fontWeight: FontWeight.w700, color: past ? AppColors.muted : AppColors.ink),
                ),
                if (pills.isNotEmpty) ...[const SizedBox(height: 4), Wrap(spacing: 6, runSpacing: 6, children: pills)],
                if (notes.isNotEmpty) ...[const SizedBox(height: 4), Muted(notes.join(' · '), size: AppType.xs)],
              ],
            ),
          ),
          IconButton(
            key: ValueKey('period-diary-${slot.sectionId}-${slot.period}'),
            tooltip: 'Diary for ${sec.label}',
            color: AppColors.accent,
            onPressed: () => push(context, PeriodDiaryScreen(sectionId: slot.sectionId, period: slot.period, subject: subject)),
            icon: const Icon(Icons.edit_note_outlined),
          ),
        ],
      ),
    ),
  );
}

class _TimeBox extends StatelessWidget {
  const _TimeBox({required this.period});
  final int period;
  @override
  Widget build(BuildContext context) => Container(
    width: 52,
    padding: const EdgeInsets.symmetric(vertical: 4),
    decoration: BoxDecoration(color: AppColors.accentSoft, borderRadius: BorderRadius.circular(AppRadius.sm)),
    child: Column(
      children: [
        Text(
          ProtoStore.periodTimes[period - 1],
          style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 14, color: AppColors.accent),
        ),
        Text('P$period', style: const TextStyle(fontSize: 12, color: AppColors.muted)),
      ],
    ),
  );
}

/// My timetable for the week, with today's covers applied.
class TimetableScreen extends StatefulWidget {
  const TimetableScreen({super.key});
  @override
  State<TimetableScreen> createState() => _TimetableScreenState();
}

class _TimetableScreenState extends State<TimetableScreen> {
  int? _weekday;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final today = s.today;
    _weekday ??= today.weekday <= 5 ? today.weekday : 1;
    final monday = today.subtract(Duration(days: (today.weekday - 1) % 7));
    final day = monday.add(Duration(days: _weekday! - 1));
    final slots = s.timetableForFacilitator(s.meId!, day);
    final weekCount = [for (var d = 0; d < 5; d++) s.timetableForFacilitator(s.meId!, monday.add(Duration(days: d))).length].fold(0, (a, b) => a + b);
    return ProtoPage(
      title: 'My timetable',
      stage: 3,
      children: [
        Muted('Week of ${fmtDay(monday)} · ${plural(weekCount, 'period')}'),
        Wrap(
          spacing: 6,
          runSpacing: 4,
          children: [
            for (var d = 1; d <= 5; d++)
              ChoiceChip(
                label: Text(dayShort(monday.add(Duration(days: d - 1)))),
                selected: d == _weekday,
                onSelected: (_) => setState(() => _weekday = d),
              ),
          ],
        ),
        SectionHeader(sameDay(day, today) ? 'Today, ${fmtDay(day)}' : dayName(day)),
        if (slots.isEmpty)
          const EmptyState('No periods', icon: Icons.event_available_outlined)
        else
          ListCard([
            for (final t in slots)
              Builder(
                builder: (_) {
                  final cover = s.coverFor(t.sectionId, t.period, day);
                  return RowTile(
                    leading: _TimeBox(period: t.period),
                    title: '${s.section(t.sectionId).label} · ${FacilitatorStore.plainSubject(t.subject)}',
                    subtitle: cover != null ? 'Cover for ${s.person(cover.absentId).name}' : null,
                    trailing: cover != null ? const Pill('Cover', tone: Tone.warn) : null,
                  );
                },
              ),
          ]),
        const Muted('Covers for colleagues on leave are added by the school office for the day.', size: 12),
      ],
    );
  }
}
