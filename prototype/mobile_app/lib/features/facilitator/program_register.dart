import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/widgets.dart';
import 'attendance_tab.dart' show PendingQueue;
import 'facilitator_store.dart';
import 'student_sheet.dart';

/// The instructor's register for one session of an enrichment program. Works
/// like roll call: everyone starts present, tap the ones who are not.
class ProgramRegisterScreen extends StatefulWidget {
  const ProgramRegisterScreen(this.programId, {super.key});
  final String programId;
  @override
  State<ProgramRegisterScreen> createState() => _ProgramRegisterScreenState();
}

class _ProgramRegisterScreenState extends State<ProgramRegisterScreen> {
  String? _day;
  Map<String, bool> _present = {};

  void _load(ProtoStore s, Program p, String day) {
    _day = day;
    final saved = p.sessions[day];
    _present = {for (final id in p.enrolledIds) id: saved?[id] ?? true};
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final p = s.programs.firstWhere((x) => x.id == widget.programId);
    if (_day == null) _load(s, p, s.todayKey);
    final days = {s.todayKey, ...p.sessions.keys}.toList()..sort((a, b) => b.compareTo(a));
    final here = _present.values.where((v) => v).length;
    final saved = p.sessions[_day!];

    return ProtoPage(
      title: p.name,
      stage: 5,
      bottom: FilledButton(
        key: const ValueKey('save-register'),
        onPressed: p.enrolledIds.isEmpty
            ? null
            : () {
                s.saveSession(p, _day!, _present);
                toast(context, s.online ? 'Register saved: $here of ${p.enrolledIds.length} here.' : 'Saved on this phone. It sends when you are back online.');
              },
        child: Text('Save register: $here of ${p.enrolledIds.length} here'),
      ),
      children: [
        Muted('${p.schedule} · ${plural(p.enrolledIds.length, 'student')} enrolled'),
        SingleChildScrollView(
          scrollDirection: Axis.horizontal,
          child: Row(
            children: [
              for (final d in days.take(6))
                Padding(
                  padding: const EdgeInsets.only(right: 8),
                  child: ChoiceChip(label: Text(d == s.todayKey ? 'Today' : fmtDay(parseDayKey(d))), selected: d == _day, onSelected: (_) => setState(() => _load(s, p, d))),
                ),
            ],
          ),
        ),
        if (saved != null)
          Note(
            'Saved for ${fmtDay(parseDayKey(_day!))}: ${saved.values.where((v) => v).length} of ${saved.length} were here. Saving again replaces it.',
            tone: Tone.good,
            icon: Icons.check_circle_outline,
          )
        else
          const Note('Everyone starts present. Tap the ones who are not here.'),
        if (p.enrolledIds.isEmpty) const EmptyState('No one is enrolled yet'),
        if (p.enrolledIds.isNotEmpty)
          ListCard([
            for (final id in p.enrolledIds)
              Builder(
                builder: (_) {
                  final st = s.student(id);
                  final ok = _present[id] ?? true;
                  return InkWell(
                    key: ValueKey('reg-$id'),
                    onTap: () => setState(() => _present[id] = !ok),
                    onLongPress: () => showStudentSheet(context, st),
                    child: Padding(
                      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                      child: Row(
                        children: [
                          Expanded(
                            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [StudentName(st), Muted('Class ${s.sectionOf(st).label}', size: 12)]),
                          ),
                          Pill(ok ? 'Present' : 'Absent', tone: ok ? Tone.good : Tone.bad),
                        ],
                      ),
                    ),
                  );
                },
              ),
          ]),
        const PendingQueue(),
      ],
    );
  }
}

/// "My programs" rows for the Today section, only for people who instruct one.
class MyProgramsCard extends StatelessWidget {
  const MyProgramsCard({super.key});
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final mine = s.myPrograms;
    if (mine.isEmpty) return const SizedBox.shrink();
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        const SectionHeader('My enrichment programs', subtitle: 'Take the register for each session'),
        const SizedBox(height: 8),
        ListCard([
          for (final p in mine)
            RowTile(
              key: ValueKey('program-${p.id}'),
              title: p.name,
              subtitle: '${p.schedule} · ${p.sessions.containsKey(s.todayKey) ? 'register saved today' : plural(p.enrolledIds.length, 'student')}',
              onTap: () => push(context, ProgramRegisterScreen(p.id)),
            ),
        ]),
      ],
    );
  }
}
