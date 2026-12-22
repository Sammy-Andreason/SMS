import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import 'facilitator_store.dart';
import 'student_sheet.dart';

/// Checks a typed mark. Returns an error, or null when empty or valid.
String? markError(String text, int outOf) {
  final t = text.trim();
  if (t.isEmpty) return null;
  final v = int.tryParse(t);
  if (v == null) return 'Whole numbers only.';
  if (v < 0 || v > outOf) return 'Between 0 and $outOf.';
  return null;
}

/// The Homework view of the class diary: what I set that is handed in,
/// grouped by class, and what is waiting to be marked.
class HomeworkView extends StatelessWidget {
  const HomeworkView({super.key});
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final mine = s.myAssignments;
    final toMark = mine.fold(0, (a, w) => a + s.toMarkCount(w));
    final dueSoon = mine.where((a) => !a.due.isBefore(s.now) && a.due.isBefore(s.today.add(const Duration(days: 7)))).length;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      spacing: 12,
      children: [
        const Muted('Homework is normally written with the class, under Today. Use the button for bigger work, such as a project.', size: 12),
        OutlinedButton.icon(
          key: const ValueKey('new-assignment'),
          onPressed: s.myTeachingSections.isEmpty ? null : () => push(context, const HomeworkFormScreen()),
          icon: const Icon(Icons.add),
          label: const Text('Set a project or other homework'),
        ),
        StatRow([
          StatTile(value: '${mine.length}', label: 'Set by me'),
          StatTile(value: '$toMark', label: 'To mark', tone: toMark > 0 ? Tone.accent : null),
          StatTile(value: '$dueSoon', label: 'Due this week'),
        ]),
        if (mine.isEmpty) const EmptyState('No homework to hand in yet', icon: Icons.menu_book_outlined),
        for (final sec in s.myTeachingSections)
          if (mine.any((a) => a.sectionId == sec.id)) ...[
            SectionHeader(sec.label),
            ListCard([for (final a in mine.where((a) => a.sectionId == sec.id)) AssignmentRow(a)]),
          ],
      ],
    );
  }
}

class AssignmentRow extends StatelessWidget {
  const AssignmentRow(this.a, {super.key});
  final Assignment a;
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final subs = s.submissionsFor(a);
    final inCount = subs.where((x) => x.status != SubStatus.notYet).length;
    final toMark = subs.where(s.needsMarking).length;
    return RowTile(
      title: a.title,
      subtitle: '${a.subject} · due ${fmtDayTime(a.due)}\n${a.handIn.label} · $inCount of ${subs.length} in',
      trailing: toMark > 0 ? Pill('$toMark to mark', tone: Tone.accent) : (a.due.isBefore(s.now) ? const Pill('Closed') : const Pill('Open', tone: Tone.info)),
      onTap: () => push(context, AssignmentScreen(a.id)),
    );
  }
}

// ---- tracker -------------------------------------------------------------------

enum _Filter { all, toMark, notYet }

class AssignmentScreen extends StatefulWidget {
  const AssignmentScreen(this.id, {super.key});
  final String id;
  @override
  State<AssignmentScreen> createState() => _AssignmentScreenState();
}

class _AssignmentScreenState extends State<AssignmentScreen> {
  _Filter _filter = _Filter.all;
  final Map<String, TextEditingController> _marks = {};
  final Map<String, String?> _errors = {};
  final Map<String, bool> _checked = {};

  @override
  void dispose() {
    for (final c in _marks.values) {
      c.dispose();
    }
    super.dispose();
  }

  TextEditingController _ctl(Submission sub) => _marks.putIfAbsent(sub.studentId, () => TextEditingController(text: sub.mark?.toString() ?? ''));

  void _saveInClass(Assignment a, List<Submission> subs) {
    final s = context.storeRead;
    var bad = 0;
    final changes = <String, int?>{};
    for (final sub in subs) {
      if (a.maxMark != null) {
        final text = _ctl(sub).text.trim();
        final err = markError(text, a.maxMark!);
        _errors[sub.studentId] = err;
        if (err != null) {
          bad++;
          continue;
        }
        final v = text.isEmpty ? null : int.parse(text);
        if (v != null && v != sub.mark) changes[sub.studentId] = v;
      } else if ((_checked[sub.studentId] ?? false) && sub.markedAt == null) {
        changes[sub.studentId] = null;
      }
    }
    setState(() {});
    if (bad > 0) {
      toast(context, 'Fix ${plural(bad, 'mark')} first.');
      return;
    }
    if (changes.isEmpty) {
      toast(context, 'Nothing new to save.');
      return;
    }
    if (!needOnline(context)) return;
    for (final e in changes.entries) {
      s.markWork(a.id, e.key, mark: e.value);
    }
    toast(context, 'Saved ${plural(changes.length, 'student')}. Families are told.');
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final a = s.assignment(widget.id);
    final subs = s.submissionsFor(a);
    final handedIn = subs.where((x) => x.status != SubStatus.notYet).length;
    final late = subs.where((x) => s.isLate(a, x)).length;
    final inClass = a.handIn == HandIn.inClass;
    final shown = switch (_filter) {
      _Filter.all => subs,
      _Filter.toMark => subs.where(s.needsMarking).toList(),
      _Filter.notYet => subs.where((x) => x.status == SubStatus.notYet).toList(),
    };

    return ProtoPage(
      title: a.title,
      stage: 3,
      bottom: inClass ? FilledButton(key: const ValueKey('save-in-class'), onPressed: () => _saveInClass(a, subs), child: const Text('Save marks')) : null,
      children: [
        ProtoCard(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Eyebrow('${s.section(a.sectionId).label} · ${a.subject}'),
              const SizedBox(height: 6),
              Text(a.instructions),
              const SizedBox(height: 8),
              KV('Due', fmtDayTime(a.due)),
              KV('Hand in', a.handIn.label),
              if (a.maxMark != null) KV('Marked out of', '${a.maxMark}'),
              if (a.attachment != null)
                Padding(
                  padding: const EdgeInsets.only(top: 6),
                  child: Row(
                    children: [
                      const Icon(Icons.attach_file, size: 18, color: AppColors.muted),
                      const SizedBox(width: 6),
                      Expanded(child: Text(a.attachment!, overflow: TextOverflow.ellipsis)),
                    ],
                  ),
                ),
            ],
          ),
        ),
        StatRow([
          StatTile(value: '$handedIn', label: inClass ? 'Checked' : 'Handed in', tone: Tone.good),
          StatTile(value: '${subs.length - handedIn}', label: 'Not yet', tone: subs.length > handedIn ? Tone.warn : null),
          StatTile(value: '$late', label: 'Late', tone: late > 0 ? Tone.bad : null),
        ]),
        if (inClass) ...[
          Note(a.maxMark != null ? 'Checked in class: type each mark out of ${a.maxMark} and save.' : 'Checked in class: tick each student whose work you have seen, then save.'),
          ListCard([
            for (final sub in subs)
              Padding(
                key: ValueKey('ic-${sub.studentId}'),
                padding: const EdgeInsets.fromLTRB(14, 6, 10, 6),
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Expanded(
                      child: Padding(
                        padding: const EdgeInsets.only(top: 10),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [StudentName(s.student(sub.studentId)), if (sub.markedAt != null) Muted('Saved ${fmtDayTime(sub.markedAt!)}', size: 12)],
                        ),
                      ),
                    ),
                    if (a.maxMark != null)
                      SizedBox(
                        width: 96,
                        child: TextField(
                          key: ValueKey('ic-mark-${sub.studentId}'),
                          controller: _ctl(sub),
                          keyboardType: TextInputType.number,
                          textAlign: TextAlign.center,
                          decoration: InputDecoration(suffixText: '/${a.maxMark}', errorText: _errors[sub.studentId], errorMaxLines: 2),
                        ),
                      )
                    else
                      Checkbox(value: sub.markedAt != null || (_checked[sub.studentId] ?? false), onChanged: sub.markedAt != null ? null : (v) => setState(() => _checked[sub.studentId] = v ?? false)),
                  ],
                ),
              ),
          ]),
        ] else ...[
          Wrap(
            spacing: 8,
            children: [
              for (final f in _Filter.values)
                ChoiceChip(
                  label: Text(switch (f) {
                    _Filter.all => 'All',
                    _Filter.toMark => 'To mark',
                    _Filter.notYet => 'Not yet',
                  }),
                  selected: _filter == f,
                  onSelected: (_) => setState(() => _filter = f),
                ),
            ],
          ),
          if (shown.isEmpty) const EmptyState('No one here'),
          if (shown.isNotEmpty)
            ListCard([
              for (final sub in shown)
                RowTile(
                  key: ValueKey('sub-${sub.studentId}'),
                  title: s.student(sub.studentId).name,
                  subtitle: sub.status == SubStatus.notYet
                      ? 'Not handed in'
                      : '${sub.status == SubStatus.ticked ? 'Ticked done' : 'Handed in'} ${fmtDayTime(sub.at!)}${s.isLate(a, sub) ? ' · late' : ''}',
                  trailing: _statusPill(s, a, sub),
                  onTap: () => push(context, SubmissionScreen(assignmentId: a.id, studentId: sub.studentId)),
                ),
            ]),
        ],
      ],
    );
  }

  Widget _statusPill(ProtoStore s, Assignment a, Submission sub) {
    if (sub.markedAt != null) return Pill(sub.mark != null && a.maxMark != null ? '${sub.mark}/${a.maxMark}' : 'Checked', tone: Tone.good);
    if (sub.status == SubStatus.notYet) return const Pill('Not yet');
    if (s.isLate(a, sub)) return const Pill('Late', tone: Tone.bad);
    return const Pill('To mark', tone: Tone.accent);
  }
}

// ---- one submission ------------------------------------------------------------

class SubmissionScreen extends StatefulWidget {
  const SubmissionScreen({super.key, required this.assignmentId, required this.studentId});
  final String assignmentId;
  final String studentId;
  @override
  State<SubmissionScreen> createState() => _SubmissionScreenState();
}

class _SubmissionScreenState extends State<SubmissionScreen> {
  late final TextEditingController _mark;
  late final TextEditingController _comment;
  String? _markErr;

  @override
  void initState() {
    super.initState();
    final sub = context.storeRead.submission(widget.assignmentId, widget.studentId);
    _mark = TextEditingController(text: sub.mark?.toString() ?? '');
    _comment = TextEditingController(text: sub.comment ?? '');
  }

  @override
  void dispose() {
    _mark.dispose();
    _comment.dispose();
    super.dispose();
  }

  void _save(Assignment a) {
    final s = context.storeRead;
    String? err;
    int? value;
    if (a.maxMark != null) {
      err = _mark.text.trim().isEmpty ? 'Enter a mark out of ${a.maxMark}.' : markError(_mark.text, a.maxMark!);
      if (err == null) value = int.parse(_mark.text.trim());
    }
    setState(() => _markErr = err);
    if (err != null) return;
    if (!needOnline(context)) return;
    s.markWork(a.id, widget.studentId, mark: value, comment: _comment.text);
    toast(context, 'Saved. ${firstName(s.student(widget.studentId).name)} and the family can see it.');
    Navigator.pop(context);
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final a = s.assignment(widget.assignmentId);
    final st = s.student(widget.studentId);
    final sub = s.submission(a.id, st.id);
    final late = s.isLate(a, sub);
    return ProtoPage(
      title: st.name,
      stage: 3,
      actions: [IconButton(tooltip: 'Student info', onPressed: () => showStudentSheet(context, st), icon: const Icon(Icons.info_outline))],
      bottom: FilledButton(key: const ValueKey('save-submission-mark'), onPressed: () => _save(a), child: Text(sub.markedAt == null ? 'Save mark' : 'Update mark')),
      children: [
        StudentName(st),
        Muted('${a.title} · ${a.subject}'),
        if (sub.status == SubStatus.notYet)
          Note(a.handIn == HandIn.inClass ? 'Checked in class. Enter the mark below.' : 'Not handed in yet. You can still mark it if you saw the work in person.', tone: Tone.warn)
        else
          Wrap(
            spacing: 6,
            runSpacing: 6,
            children: [
              Pill(sub.status == SubStatus.ticked ? 'Ticked done' : (sub.status == SubStatus.inPerson ? 'Checked in class' : 'Handed in'), tone: Tone.good),
              Pill(late ? 'Late' : 'On time', tone: late ? Tone.bad : Tone.good),
            ],
          ),
        if (sub.at != null) KV('When', fmtDayTime(sub.at!)),
        if (sub.byId != null) KV('By', s.personOrNull(sub.byId)?.name ?? ''),
        if (sub.photos > 0) Wrap(spacing: 8, runSpacing: 8, children: [for (var i = 0; i < sub.photos; i++) PhotoPlaceholder(label: 'Photo ${i + 1}')]),
        for (final f in sub.files)
          ProtoCard(
            onTap: () => toast(context, 'Opening $f'),
            padding: const EdgeInsets.all(10),
            child: Row(
              children: [
                const Icon(Icons.description_outlined, color: AppColors.accent),
                const SizedBox(width: 8),
                Expanded(child: Text(f, overflow: TextOverflow.ellipsis)),
              ],
            ),
          ),
        if (sub.note != null) Note('Note from home: "${sub.note}"', icon: Icons.chat_bubble_outline),
        const SectionHeader('Your mark'),
        if (a.maxMark != null)
          Field(key: const ValueKey('submission-mark'), label: 'Mark out of ${a.maxMark}', controller: _mark, keyboard: TextInputType.number, error: _markErr)
        else
          const Muted('No mark for this work. Save to show it as checked, with an optional comment.'),
        Field(key: const ValueKey('submission-comment'), label: 'Comment (optional)', controller: _comment, maxLines: 3, hint: 'Neat working. Check question 7 again.'),
        if (sub.markedAt != null) Muted('Last saved ${fmtDayTime(sub.markedAt!)}', size: 12),
      ],
    );
  }
}

// ---- create --------------------------------------------------------------------

/// The one homework form. Opened from a period in the class diary, the class
/// and subject are known and the filled form goes back to the diary. Opened
/// from the Homework view, it is sent on its own.
class HomeworkFormScreen extends StatefulWidget {
  const HomeworkFormScreen({super.key, this.sectionId, this.subject, this.initial, this.started = false});
  final String? sectionId;
  final String? subject;
  final HomeworkDraft? initial;

  /// A family has handed in already: how it is handed in and marked stays.
  final bool started;
  @override
  State<HomeworkFormScreen> createState() => _HomeworkFormScreenState();
}

class _HomeworkFormScreenState extends State<HomeworkFormScreen> {
  final _title = TextEditingController();
  final _text = TextEditingController();
  final _max = TextEditingController();
  String? _sectionId;
  String? _subject;
  HandIn? _handIn;
  String? _attachment;
  DateTime? _due;
  final Map<String, String?> _err = {};
  bool get _fromDiary => widget.sectionId != null;

  @override
  void initState() {
    super.initState();
    _sectionId = widget.sectionId;
    _subject = widget.subject;
    final d = widget.initial;
    if (d == null) return;
    _title.text = d.title;
    _text.text = d.instructions;
    _max.text = d.maxMark?.toString() ?? '';
    _handIn = d.how;
    _attachment = d.attachment;
    _due = d.due;
  }

  @override
  void dispose() {
    _title.dispose();
    _text.dispose();
    _max.dispose();
    super.dispose();
  }

  Future<void> _pickDue() async {
    final s = context.storeRead;
    final d = await showDatePicker(context: context, initialDate: _due!, firstDate: s.today, lastDate: s.today.add(const Duration(days: 120)));
    if (d == null || !mounted) return;
    final t = await showTimePicker(context: context, initialTime: TimeOfDay.fromDateTime(_due!));
    if (!mounted) return;
    setState(() => _due = DateTime(d.year, d.month, d.day, t?.hour ?? _due!.hour, t?.minute ?? _due!.minute));
  }

  void _save() {
    final s = context.storeRead;
    final maxText = _max.text.trim();
    final max = int.tryParse(maxText);
    final release = s.releaseTime(s.today);
    final released = s.diaryReleased(s.todayKey);
    final sent = released ? 'Sent to families as a diary update.' : 'Saved. It goes to families at ${fmtTime(release)} with the class diary.';
    setState(() {
      _err
        ..clear()
        ..['subject'] = _subject == null ? 'Pick a subject.' : null
        ..['title'] = _title.text.trim().isEmpty ? 'Give the homework a title.' : null
        ..['text'] = _text.text.trim().length > 300 ? 'Keep it under 300 characters.' : null
        ..['due'] = widget.started || _due!.isAfter(released ? s.now : release)
            ? null
            : (released ? 'The due time must be later than now.' : 'Families get this at ${fmtTime(release)}. Pick a later time.')
        ..['max'] = _handIn == null || maxText.isEmpty ? null : (max == null || max < 1 || max > 100 ? 'A whole number from 1 to 100, or leave empty.' : null);
    });
    if (_err.values.any((e) => e != null)) return;
    final draft = HomeworkDraft(title: _title.text.trim(), instructions: _text.text.trim(), attachment: _attachment, due: _due!, how: _handIn, maxMark: _handIn == null ? null : max);
    if (_fromDiary) {
      Navigator.pop(context, draft);
      return;
    }
    if (!needOnline(context)) return;
    if (_handIn == null) {
      s.addDiaryEntry(sectionId: _sectionId!, subject: _subject!, kind: DiaryKind.homework, text: draft.line, homework: draft);
      toast(context, sent);
      Navigator.pop(context);
      return;
    }
    final a = Assignment(
      id: s.newId('a'),
      sectionId: _sectionId!,
      subject: _subject!,
      facilitatorId: s.meId!,
      title: draft.title,
      instructions: draft.instructions.isEmpty ? draft.title : draft.instructions,
      due: _due!,
      handIn: _handIn!,
      setAt: s.now,
      attachment: _attachment,
      maxMark: max,
    );
    s.createAssignment(a);
    toast(context, sent);
    Navigator.pop(context);
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final sections = s.myTeachingSections;
    _sectionId ??= sections.first.id;
    _due ??= s.nextSchoolMorning;
    final subjects = {...s.subjectsICanUse(_sectionId!), ?widget.subject};
    if (_subject != null && !subjects.contains(_subject)) _subject = null;
    _subject ??= s.subjectsTaught(s.meId!, _sectionId!).firstOrNull ?? (subjects.length == 1 ? subjects.first : null);

    return ProtoPage(
      title: 'Homework',
      stage: 3,
      bottom: FilledButton(key: const ValueKey('send-assignment'), onPressed: _save, child: Text(_fromDiary || !s.diaryReleased(s.todayKey) ? 'Add to the diary' : 'Send to families')),
      children: [
        if (_fromDiary)
          Muted('${s.section(_sectionId!).label} · $_subject')
        else ...[
          Picker<String>(key: ValueKey('na-sec-$_sectionId'), label: 'Class', value: _sectionId, items: {for (final x in sections) x.id: x.label}, onChanged: (v) => setState(() => _sectionId = v)),
          Picker<String>(
            key: ValueKey('na-subj-$_sectionId'),
            label: 'Subject',
            value: _subject,
            items: {for (final sj in subjects) sj: sj},
            onChanged: (v) => setState(() => _subject = v),
            error: _err['subject'],
          ),
        ],
        Field(key: const ValueKey('na-title'), label: 'Title', controller: _title, error: _err['title'], hint: 'Fractions worksheet 2'),
        Field(key: const ValueKey('na-text'), label: 'Instructions (optional)', controller: _text, maxLines: 4, error: _err['text'], hint: 'Complete the worksheet. Show your working.'),
        Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Text('Attachment (optional)', style: TextStyle(fontWeight: FontWeight.w600, fontSize: 14)),
            const SizedBox(height: 6),
            if (_attachment == null)
              OutlinedButton.icon(
                onPressed: () => setState(() => _attachment = 'worksheet_${_title.text.trim().isEmpty ? 'new' : _title.text.trim().split(' ').first.toLowerCase()}.pdf'),
                icon: const Icon(Icons.attach_file),
                label: const Text('Attach a file'),
              )
            else
              ProtoCard(
                padding: const EdgeInsets.fromLTRB(12, 4, 4, 4),
                child: Row(
                  children: [
                    const Icon(Icons.description_outlined, color: AppColors.accent),
                    const SizedBox(width: 8),
                    Expanded(child: Text(_attachment!, overflow: TextOverflow.ellipsis)),
                    IconButton(tooltip: 'Remove', onPressed: () => setState(() => _attachment = null), icon: const Icon(Icons.close)),
                  ],
                ),
              ),
          ],
        ),
        Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Text('Due', style: TextStyle(fontWeight: FontWeight.w600, fontSize: 14)),
            const SizedBox(height: 6),
            OutlinedButton.icon(onPressed: _pickDue, icon: const Icon(Icons.event_outlined), label: Text(fmtDayTime(_due!))),
            if (_err['due'] != null)
              Padding(
                padding: const EdgeInsets.only(top: 4),
                child: Text(_err['due']!, style: const TextStyle(color: AppColors.bad, fontSize: 12)),
              ),
          ],
        ),
        Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Text('How it is handed in', style: TextStyle(fontWeight: FontWeight.w600, fontSize: 14)),
            const SizedBox(height: 6),
            Wrap(
              spacing: 8,
              runSpacing: 4,
              children: [
                for (final h in <HandIn?>[null, ...HandIn.values])
                  ChoiceChip(
                    key: ValueKey('na-handin-${h?.name ?? 'none'}'),
                    label: Text(h?.label ?? 'Nothing to hand in'),
                    selected: _handIn == h,
                    onSelected: widget.started ? null : (_) => setState(() => _handIn = h),
                  ),
              ],
            ),
            const SizedBox(height: 4),
            Muted(
              widget.started
                  ? 'Some families have handed in, so this cannot change now.'
                  : switch (_handIn) {
                      null => 'Families read it in the class diary. Nothing comes back to you.',
                      HandIn.photo => 'The student or a parent sends a photo or a file.',
                      HandIn.tick => 'The parent or student ticks it off, with an optional note. No upload.',
                      HandIn.inClass => 'You check it at school and enter marks here.',
                    },
              size: 12,
            ),
          ],
        ),
        if (_handIn != null && !widget.started) Field(key: const ValueKey('na-max'), label: 'Mark out of (optional)', controller: _max, keyboard: TextInputType.number, error: _err['max'], hint: '10'),
      ],
    );
  }
}
