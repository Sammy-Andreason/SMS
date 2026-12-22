import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/widgets.dart';
import '../staff/leave_tab.dart';
import 'family_store.dart';

Tone childLeaveTone(ChildLeaveStatus s) => switch (s) {
  ChildLeaveStatus.asked => Tone.warn,
  ChildLeaveStatus.accepted => Tone.good,
  ChildLeaveStatus.declined => Tone.bad,
};

/// A child's leave requests with their status chip. Shown to parents on the
/// attendance screen and to a student with their own login on Home.
List<Widget> childLeaveList(BuildContext context, String studentId, {required String title}) {
  final s = context.store;
  final list = s.childLeavesFor(studentId);
  if (list.isEmpty) return const [];
  return [
    SectionHeader(title),
    ListCard([
      for (final l in list)
        RowTile(
          key: ValueKey('child-leave-${l.id}'),
          title: fmtRange(l.from, l.to),
          subtitle: '${l.why} · asked ${fmtDay(l.at)}${l.answeredById == null ? '' : ', ${l.status.label.toLowerCase()} by ${s.person(l.answeredById!).name}'}',
          trailing: Pill(l.status.label, tone: childLeaveTone(l.status)),
        ),
    ]),
  ];
}

/// A parent asks the class facilitator for leave for a child: today or later.
class AskLeaveScreen extends StatefulWidget {
  const AskLeaveScreen({super.key, required this.studentId});
  final String studentId;
  @override
  State<AskLeaveScreen> createState() => _AskLeaveScreenState();
}

class _AskLeaveScreenState extends State<AskLeaveScreen> {
  final _note = TextEditingController();
  late DateTime _from;
  late DateTime _to;
  ChildLeaveReason _reason = ChildLeaveReason.sick;
  String? _err;

  @override
  void initState() {
    super.initState();
    // Leave is for school days: start on the next one.
    var d = context.storeRead.today;
    while (d.weekday > 5) {
      d = d.add(const Duration(days: 1));
    }
    _from = d;
    _to = d;
  }

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  Future<void> _pick(bool from) async {
    final today = context.storeRead.today;
    final picked = await showDatePicker(
      context: context,
      currentDate: today,
      initialDate: from ? _from : _to,
      firstDate: today,
      lastDate: today.add(const Duration(days: 90)),
      selectableDayPredicate: (d) => d.weekday <= 5,
    );
    if (picked == null || !mounted) return;
    setState(() {
      if (from) {
        _from = picked;
        if (_to.isBefore(_from)) _to = _from;
      } else {
        _to = picked;
      }
    });
  }

  void _send() {
    final s = context.storeRead;
    final err = s.askChildLeave(studentId: widget.studentId, from: _from, to: _to, reason: _reason, note: _note.text);
    if (err != null) return setState(() => _err = err);
    final sec = s.section(s.student(widget.studentId).sectionId);
    final who = s.rollCallTaker(sec.id);
    Navigator.pop(context);
    toast(context, who == sec.classFacilitatorId ? 'Sent to ${s.person(who).name}, the class facilitator.' : 'Sent to ${s.person(who).name}, standing in for the class facilitator.');
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final st = s.student(widget.studentId);
    final sec = s.sectionOf(st);
    return ProtoPage(
      title: 'Ask for leave',
      stage: 2,
      bottom: FilledButton(key: const ValueKey('send-child-leave'), onPressed: _send, child: const Text('Send to the class facilitator')),
      children: [
        Muted('${st.name} · ${sec.label}'),
        Row(
          children: [
            Expanded(
              child: DateBox(key: const ValueKey('child-leave-from'), label: 'First day', date: _from, onTap: () => _pick(true)),
            ),
            const SizedBox(width: 10),
            Expanded(
              child: DateBox(key: const ValueKey('child-leave-to'), label: 'Last day', date: _to, onTap: () => _pick(false)),
            ),
          ],
        ),
        const Text('Reason', style: TextStyle(fontWeight: FontWeight.w600, fontSize: 14)),
        Wrap(
          spacing: 8,
          children: [for (final r in ChildLeaveReason.values) ChoiceChip(label: Text(r.label), selected: _reason == r, onSelected: (_) => setState(() => _reason = r))],
        ),
        Field(
          key: const ValueKey('child-leave-note'),
          label: _reason == ChildLeaveReason.other ? 'Note' : 'Note (optional)',
          controller: _note,
          maxLines: 2,
          hint: 'For example: fever since last night',
        ),
        if (_err != null) Note(_err!, tone: Tone.bad),
        Note(
          '${s.person(s.rollCallTaker(sec.id)).name}${s.rollCallTaker(sec.id) == sec.classFacilitatorId ? '' : ', standing in for the class facilitator,'} accepts or declines it, and you are told. Accepted leave shows as On leave, so no absence alert is sent.',
        ),
      ],
    );
  }
}
