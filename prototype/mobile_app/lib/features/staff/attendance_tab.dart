import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import 'staff_data.dart';

/// Own attendance: check in for today, and this month at a glance.
class MyAttendanceTab extends StatelessWidget {
  const MyAttendanceTab({super.key});

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final today = s.myDayToday();
    final first = DateTime(s.today.year, s.today.month);
    var present = 0, leave = 0, absent = 0, unmarked = 0;
    for (var d = first; !d.isAfter(s.today); d = d.add(const Duration(days: 1))) {
      if (d.weekday > 5) continue;
      switch (s.staffDay(s.meId!, dayKey(d))?.mark) {
        case StaffMark.present:
          present++;
        case StaffMark.leave:
          leave++;
        case StaffMark.absent:
          absent++;
        case null:
          unmarked++;
      }
    }
    return TabBody(
      children: [
        Eyebrow(fmtDay(s.now)),
        _TodayCard(day: today),
        SectionHeader(fmtMonth(s.today), subtitle: 'School days so far this month'),
        StatRow([
          StatTile(value: '$present', label: 'Present', tone: Tone.good),
          StatTile(value: '$leave', label: 'On leave', tone: Tone.info),
          StatTile(value: '${absent + unmarked}', label: 'Not marked', tone: absent + unmarked > 0 ? Tone.warn : null),
        ]),
        _MonthCalendar(personId: s.meId!, month: first),
        const Muted('The office can also mark your attendance on the website. Ask the office if a day looks wrong.', size: 12),
      ],
    );
  }
}

class _TodayCard extends StatelessWidget {
  const _TodayCard({required this.day});
  final StaffDay? day;

  @override
  Widget build(BuildContext context) {
    final d = day;
    if (d == null) {
      return ProtoCard(
        accent: AppColors.warn,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text('You have not checked in today', style: display(18)),
            const SizedBox(height: 4),
            const Muted('Check in when you arrive at school. The time is recorded.'),
            const SizedBox(height: 12),
            FilledButton.icon(
              key: const Key('check-in'),
              onPressed: () {
                final s = context.storeRead;
                s.checkIn();
                toast(context, 'Checked in at ${fmtTime(s.now)}.');
              },
              icon: const Icon(Icons.login),
              label: const Text('Check in'),
            ),
          ],
        ),
      );
    }
    final (title, sub, tone) = switch (d.mark) {
      StaffMark.present => ('Checked in at ${d.inAt == null ? '' : fmtTime(d.inAt!)}', d.byOffice ? 'Marked by the office.' : 'You checked in on this phone.', Tone.good),
      StaffMark.leave => ('On leave today', 'Your approved leave covers today.', Tone.info),
      StaffMark.absent => ('Marked absent today', 'Talk to the office if this is wrong.', Tone.bad),
    };
    return ProtoCard(
      child: Row(
        children: [
          Container(
            width: 42,
            height: 42,
            decoration: BoxDecoration(color: tone.bg, shape: BoxShape.circle),
            child: Icon(d.mark == StaffMark.present ? Icons.check : Icons.event_busy_outlined, color: tone.fg),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(title, style: display(18)),
                Muted(sub),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

/// A Monday-to-Sunday grid of the month, coloured by the day's mark.
class _MonthCalendar extends StatelessWidget {
  const _MonthCalendar({required this.personId, required this.month});
  final String personId;
  final DateTime month;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final days = DateTime(month.year, month.month + 1, 0).day;
    final lead = DateTime(month.year, month.month).weekday - 1;
    final cells = <Widget>[
      for (final h in ['M', 'T', 'W', 'T', 'F', 'S', 'S']) Center(child: Muted(h, size: 12)),
      for (var i = 0; i < lead; i++) const SizedBox.shrink(),
      for (var n = 1; n <= days; n++) _cell(s, DateTime(month.year, month.month, n)),
    ];
    return ProtoCard(
      child: Column(
        children: [
          GridView.count(crossAxisCount: 7, shrinkWrap: true, physics: const NeverScrollableScrollPhysics(), mainAxisSpacing: 4, crossAxisSpacing: 4, children: cells),
          const SizedBox(height: 10),
          const Wrap(
            spacing: 8,
            runSpacing: 6,
            children: [
              Pill('Present', tone: Tone.good),
              Pill('On leave', tone: Tone.info),
              Pill('Absent', tone: Tone.bad),
              Pill('Not marked', tone: Tone.warn),
            ],
          ),
        ],
      ),
    );
  }

  Widget _cell(ProtoStore s, DateTime d) {
    final weekend = d.weekday > 5;
    final future = d.isAfter(s.today);
    final mark = s.staffDay(personId, dayKey(d))?.mark;
    final tone = weekend || future
        ? null
        : switch (mark) {
            StaffMark.present => Tone.good,
            StaffMark.leave => Tone.info,
            StaffMark.absent => Tone.bad,
            null => Tone.warn,
          };
    final isToday = sameDay(d, s.today);
    return Container(
      alignment: Alignment.center,
      decoration: BoxDecoration(
        color: tone?.bg ?? (weekend ? AppColors.surface2 : AppColors.bg),
        borderRadius: BorderRadius.circular(AppRadius.sm),
        border: isToday ? Border.all(color: AppColors.accent, width: 1.6) : null,
      ),
      child: Text(
        '${d.day}',
        style: TextStyle(fontSize: 14, fontWeight: FontWeight.w600, color: tone?.fg ?? AppColors.muted),
      ),
    );
  }
}
