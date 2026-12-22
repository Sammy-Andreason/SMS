import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import 'family_store.dart';
import 'family_widgets.dart';

/// The signed-in student looking at their own work, rather than a parent.
bool _isStudentView(ProtoStore s, String studentId) => s.meAsStudent?.id == studentId;

/// Status text and tone for one piece of work.
(String, Tone) workStatus(ProtoStore s, Assignment a, Submission sub) {
  if (s.isMarked(sub)) {
    if (sub.mark != null && a.maxMark != null) return ('Marked: ${sub.mark} out of ${a.maxMark}', Tone.good);
    return ('Checked by the facilitator', Tone.good);
  }
  switch (sub.status) {
    case SubStatus.inPerson:
      return ('Bringing it to school', Tone.info);
    case SubStatus.ticked:
      return ('Done, ticked ${fmtDay(sub.at!)}', Tone.good);
    case SubStatus.submitted:
      return s.isLate(a, sub) ? ('Handed in late, waiting for a mark', Tone.warn) : ('Handed in, waiting for a mark', Tone.info);
    case SubStatus.notYet:
      if (a.handIn == HandIn.inClass) return ('Checked in class, ${dueLabel(s, a.due).toLowerCase()}', Tone.mute);
      if (s.isOverdueWork(a, sub)) return ('Late, was due ${fmtDay(a.due)}', Tone.bad);
      final today = sameDay(a.due, s.now);
      return (dueLabel(s, a.due), today ? Tone.warn : Tone.mute);
  }
}

class AssignmentCard extends StatelessWidget {
  const AssignmentCard({super.key, required this.assignment, required this.studentId});
  final Assignment assignment;
  final String studentId;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final a = assignment;
    final sub = s.submission(a.id, studentId);
    final (text, tone) = workStatus(s, a, sub);
    final by = s.personOrNull(a.facilitatorId)?.name ?? 'Facilitator';
    return ProtoCard(
      accent: tone == Tone.bad ? AppColors.bad : null,
      onTap: () => push(context, AssignmentScreen(assignmentId: a.id, studentId: studentId)),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Expanded(child: CardTitle(a.title)),
              const SizedBox(width: 8),
              Muted(a.handIn == HandIn.photo ? 'Photo' : (a.handIn == HandIn.tick ? 'Tick' : 'In class'), size: 12),
            ],
          ),
          Muted('${a.subject} · $by', maxLines: 1),
          const SizedBox(height: 8),
          PillWrap([Pill(text, tone: tone)]),
        ],
      ),
    );
  }
}

enum WorkView { upcoming, overdue, done }

/// The view picked on the Work section, per child. Kept outside State: sections are
/// rebuilt on every switch.
final _pickedView = Expando<Map<String, WorkView>>('workView');

/// The work list for one student in three views: Upcoming, Overdue, Done.
List<Widget> workList(BuildContext context, Student st) {
  final s = context.store;
  if (s.familyAssignmentsFor(st.sectionId).isEmpty) return [const EmptyState('No homework set yet', message: 'New homework comes with the class diary.', icon: Icons.menu_book_outlined)];
  final v = s.workViews(st.id);
  final map = _pickedView[s] ??= {};
  final view = map[st.id] ?? WorkView.upcoming;
  final list = switch (view) {
    WorkView.upcoming => v.upcoming,
    WorkView.overdue => v.overdue,
    WorkView.done => v.done,
  };
  Widget seg(WorkView w, String label, int n) => Text('$label $n', key: ValueKey('work-view-${w.name}'));
  return [
    const SectionHeader('Homework to hand in'),
    SegmentedButton<WorkView>(
      showSelectedIcon: false,
      segments: [
        ButtonSegment(value: WorkView.upcoming, label: seg(WorkView.upcoming, 'Upcoming', v.upcoming.length)),
        ButtonSegment(
          value: WorkView.overdue,
          label: seg(WorkView.overdue, 'Overdue', v.overdue.length),
          icon: v.overdue.isEmpty ? null : const Icon(Icons.error_outline, size: 18, color: AppColors.bad),
        ),
        ButtonSegment(value: WorkView.done, label: seg(WorkView.done, 'Done', v.done.length)),
      ],
      selected: {view},
      onSelectionChanged: (x) {
        map[st.id] = x.first;
        context.storeRead.commit();
      },
    ),
    if (list.isEmpty)
      switch (view) {
        WorkView.upcoming => const EmptyState('Nothing coming up', message: 'New homework comes with the class diary.', icon: Icons.event_available_outlined, compact: true),
        WorkView.overdue => const EmptyState('Nothing overdue', message: 'Well done.', icon: Icons.task_alt, compact: true),
        WorkView.done => const EmptyState('Nothing handed in yet', icon: Icons.inventory_2_outlined, compact: true),
      },
    for (final a in list) AssignmentCard(assignment: a, studentId: st.id),
  ];
}

/// The receipt shown after handing in: what, when, on time or late, and
/// what was attached.
Future<void> showHandedInReceipt(BuildContext context, String assignmentId, String studentId) => showSheet(
  context: context,
  isScrollControlled: true,
  builder: (c) {
    final s = c.store;
    final a = s.assignment(assignmentId);
    final sub = s.submission(assignmentId, studentId);
    final late = s.isLate(a, sub);
    final by = s.personOrNull(sub.byId)?.name;
    final title = switch (sub.status) {
      SubStatus.ticked => 'Marked as done',
      SubStatus.inPerson => 'Bringing it to school',
      _ => 'Handed in',
    };
    final attached = [if (sub.photos > 0) plural(sub.photos, 'photo'), ...sub.files];
    return SafeArea(
      key: const ValueKey('handed-in-receipt'),
      child: SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(20, 0, 20, 16),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Center(
              child: Container(
                width: 56,
                height: 56,
                decoration: BoxDecoration(color: late ? AppColors.warnSoft : AppColors.goodSoft, shape: BoxShape.circle),
                child: Icon(sub.status == SubStatus.inPerson ? Icons.backpack_outlined : Icons.check_rounded, size: 32, color: late ? AppColors.warn : AppColors.good),
              ),
            ),
            const SizedBox(height: 12),
            Text(title, textAlign: TextAlign.center, style: display(AppType.xl)),
            const SizedBox(height: 4),
            Text(
              a.title,
              textAlign: TextAlign.center,
              style: const TextStyle(fontWeight: FontWeight.w600),
            ),
            const SizedBox(height: 16),
            ProtoCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  KV('Subject', a.subject),
                  if (sub.at != null) KV('Sent', fmtDayTime(sub.at!)),
                  if (by != null) KV('Sent by', by),
                  if (sub.status == SubStatus.submitted) KV('Attached', attached.join(', ')),
                  if (sub.note != null) KV('Note', sub.note!),
                  const SizedBox(height: 6),
                  Align(
                    alignment: Alignment.centerLeft,
                    child: sub.status == SubStatus.inPerson ? const Pill('The facilitator checks it in class', tone: Tone.info) : Pill(late ? 'Late' : 'On time', tone: late ? Tone.warn : Tone.good),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 10),
            Muted('${s.personOrNull(a.facilitatorId)?.name ?? 'The facilitator'} can see it now. You can undo until it is marked.', size: AppType.xs),
            const SizedBox(height: 14),
            FilledButton(key: const ValueKey('receipt-done'), onPressed: () => Navigator.pop(c), child: const Text('Done')),
          ],
        ),
      ),
    );
  },
);

/// One piece of work: the brief, how to hand it in, and the mark.
class AssignmentScreen extends StatefulWidget {
  const AssignmentScreen({super.key, required this.assignmentId, required this.studentId});
  final String assignmentId;
  final String studentId;

  @override
  State<AssignmentScreen> createState() => _AssignmentScreenState();
}

class _AssignmentScreenState extends State<AssignmentScreen> {
  int _photos = 0;
  final List<String> _files = [];
  bool _ticked = false;
  final _note = TextEditingController();

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  void _send(SubStatus status) {
    if (!needOnline(context)) return;
    final s = context.storeRead;
    s.handIn(widget.assignmentId, widget.studentId, status: status, photos: _photos, files: _files, note: _note.text);
    setState(() {
      _photos = 0;
      _files.clear();
      _ticked = false;
      _note.clear();
    });
    showHandedInReceipt(context, widget.assignmentId, widget.studentId);
  }

  Future<void> _undo() async {
    final ok = await confirmSheet(context, title: 'Undo hand in?', body: 'The facilitator will see it as not handed in until you send it again.', confirm: 'Undo');
    if (!ok || !mounted) return;
    if (!needOnline(context)) return;
    context.storeRead.undoHandIn(widget.assignmentId, widget.studentId);
    toast(context, 'Undone. You can hand it in again.');
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final a = s.assignment(widget.assignmentId);
    final st = s.student(widget.studentId);
    final sub = s.submission(a.id, st.id);
    final by = s.personOrNull(a.facilitatorId)?.name ?? 'the facilitator';
    final student = _isStudentView(s, st.id);
    final who = student ? 'I' : firstName(st.name);
    final marked = s.isMarked(sub);
    final handed = s.isHandedIn(sub);

    Widget? bottom;
    final body = <Widget>[
      ProtoCard(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Eyebrow('${a.subject} · $by'),
            const SizedBox(height: 6),
            Text(a.instructions, style: const TextStyle(fontSize: 16)),
            const SizedBox(height: 10),
            PillWrap([
              Pill(dueLabel(s, a.due), tone: Tone.mute, icon: Icons.schedule),
              Pill(a.handIn.label, tone: Tone.accent),
              if (a.attachment != null) Pill(a.attachment!, tone: Tone.info, icon: Icons.attach_file),
              if (a.maxMark != null) Pill('Out of ${a.maxMark}', tone: Tone.mute),
            ]),
            if (!student) ...[const SizedBox(height: 8), Muted('For ${st.name}, ${s.sectionOf(st).label}', size: 12)],
          ],
        ),
      ),
    ];

    if (marked) {
      body.addAll([
        ProtoCard(
          accent: AppColors.good,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  const Expanded(child: Muted('Mark')),
                  if (sub.at != null) Pill(s.isLate(a, sub) ? 'Late' : 'On time', tone: s.isLate(a, sub) ? Tone.warn : Tone.good),
                ],
              ),
              if (sub.mark != null)
                Text.rich(
                  TextSpan(
                    children: [
                      TextSpan(text: '${sub.mark}', style: display(28)),
                      TextSpan(
                        text: a.maxMark == null ? '' : '  out of ${a.maxMark}',
                        style: const TextStyle(color: AppColors.muted, fontSize: 16),
                      ),
                    ],
                  ),
                )
              else
                const Text('Checked', style: TextStyle(fontWeight: FontWeight.w700)),
              if (sub.comment != null) Padding(padding: const EdgeInsets.only(top: 6), child: Text('"${sub.comment}"')),
            ],
          ),
        ),
        ..._handedInDetails(s, a, sub),
      ]);
    } else if (handed) {
      body.addAll([
        Note(
          switch (sub.status) {
            SubStatus.ticked => 'Marked as done, ${fmtDayTime(sub.at!)}. $by can see it.${sub.note == null ? '' : '\nNote: "${sub.note}"'}',
            SubStatus.inPerson => 'Bringing it to school. $by will check it in class and enter the mark.',
            _ => 'Handed in ${fmtDayTime(sub.at!)}${s.isLate(a, sub) ? ', late' : ', on time'}. Waiting for $by to mark it.',
          },
          tone: s.isLate(a, sub) ? Tone.warn : Tone.good,
          icon: Icons.check_circle_outline,
        ),
        ..._handedInDetails(s, a, sub),
        Align(
          alignment: Alignment.centerLeft,
          child: OutlinedButton.icon(onPressed: _undo, icon: const Icon(Icons.undo), label: Text(sub.status == SubStatus.ticked ? 'Undo, not done yet' : 'Undo hand in')),
        ),
        const Muted('You can undo until the facilitator marks it.', size: 12),
      ]);
    } else {
      if (s.isOverdueWork(a, sub)) {
        body.add(Note('This was due ${fmtDayTime(a.due)}. You can still hand it in. It will show as late.', tone: Tone.bad, icon: Icons.warning_amber_rounded));
      }
      switch (a.handIn) {
        case HandIn.inClass:
          body.add(const Note('Nothing to hand in. The facilitator checks it in class and enters the mark.', icon: Icons.co_present_outlined));
        case HandIn.tick:
          body.addAll([
            ProtoCard(
              padding: EdgeInsets.zero,
              child: CheckboxListTile(
                key: const Key('tick-done'),
                value: _ticked,
                onChanged: (v) => setState(() => _ticked = v ?? false),
                controlAffinity: ListTileControlAffinity.leading,
                title: Text(student ? 'I have done it' : '$who has done it'),
              ),
            ),
            Field(key: const Key('tick-note'), label: 'Note to the facilitator (optional)', controller: _note, maxLines: 2, hint: 'For example: read The Magic Drum, liked the ending.'),
            const Muted('Marking it done tells the facilitator it is finished. It is not a mark.', size: 12),
          ]);
          bottom = FilledButton(onPressed: _ticked ? () => _send(SubStatus.ticked) : null, child: const Text('Mark as done'));
        case HandIn.photo:
          body.addAll([
            if (_photos == 0 && _files.isEmpty)
              const PhotoPlaceholder(label: 'No photo yet', width: double.infinity, height: 80)
            else
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  for (var i = 0; i < _photos; i++) PhotoPlaceholder(label: 'Photo ${i + 1}', width: 84, height: 90),
                  for (final f in _files) PhotoPlaceholder(label: f, width: 84, height: 90, icon: Icons.description_outlined),
                ],
              ),
            Row(
              children: [
                Expanded(
                  child: OutlinedButton.icon(onPressed: () => setState(() => _photos++), icon: const Icon(Icons.photo_camera_outlined), label: const Text('Take photo')),
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: OutlinedButton.icon(
                    onPressed: () => setState(() => _files.add('scan_${_files.length + 1}.pdf')),
                    icon: const Icon(Icons.upload_file_outlined),
                    label: const Text('Choose file'),
                  ),
                ),
              ],
            ),
            const Muted('Photos are made smaller on the phone before upload, to save data.', size: 12),
            Center(
              child: TextButton(onPressed: () => _send(SubStatus.inPerson), child: Text(student ? 'It is on paper, I will bring it to school' : 'It is on paper, we will bring it to school')),
            ),
          ]);
          final n = _photos + _files.length;
          bottom = FilledButton(onPressed: n == 0 ? null : () => _send(SubStatus.submitted), child: Text(n == 0 ? 'Hand in' : 'Hand in ${plural(n, 'item')}'));
      }
    }

    return ProtoPage(title: a.title, stage: 3, bottom: bottom, children: body);
  }

  List<Widget> _handedInDetails(ProtoStore s, Assignment a, Submission sub) {
    if (sub.photos == 0 && sub.files.isEmpty && sub.at == null) return const [];
    final by = s.personOrNull(sub.byId)?.name;
    return [
      if (sub.photos > 0 || sub.files.isNotEmpty) ...[
        const Eyebrow('What was handed in'),
        Wrap(
          spacing: 8,
          runSpacing: 8,
          children: [
            for (var i = 0; i < sub.photos; i++) PhotoPlaceholder(label: 'Photo ${i + 1}', width: 84, height: 90),
            for (final f in sub.files) PhotoPlaceholder(label: f, width: 84, height: 90, icon: Icons.description_outlined),
          ],
        ),
      ],
      if (sub.at != null) Muted('${by == null ? 'Sent' : 'Sent by $by'} · ${fmtDayTime(sub.at!)}', size: 12),
    ];
  }
}

// ---- class diary ---------------------------------------------------------------

/// Today's diary status and recent days, for the Work section.
List<Widget> diarySection(BuildContext context, Student st, {int limit = 4}) {
  final s = context.store;
  final days = s.releasedDiaryDays(st.id);
  final todayHasLines = s.diaryFor(st.id, s.todayKey).isNotEmpty;
  final released = s.diaryReleased(s.todayKey);
  final student = _isStudentView(s, st.id);
  return [
    SectionHeader(
      'Classes and diary',
      subtitle: 'Each class, what was taught and the homework',
      action: days.length > limit ? 'All days' : null,
      onAction: () => push(context, DiaryScreen(studentId: st.id)),
    ),
    if (!released && s.classesOn(st.sectionId, s.today).isNotEmpty)
      ListCard([
        RowTile(
          leading: const Icon(Icons.schedule, color: AppColors.accent),
          title: 'Today\'s classes',
          subtitle:
              '${plural(s.classesOn(st.sectionId, s.today).length, 'class', 'classes')}. What was taught arrives at ${fmtTime(s.releaseTime(s.today))}.${todayHasLines ? ' Facilitators are writing it now.' : ''}',
          onTap: () => push(context, DiaryDayScreen(studentId: st.id, day: s.todayKey)),
        ),
      ]),
    if (days.isEmpty) const Muted('No diary days yet.') else ListCard([for (final d in days.take(limit)) _DiaryDayRow(studentId: st.id, day: d, student: student)]),
  ];
}

class _DiaryDayRow extends StatelessWidget {
  const _DiaryDayRow({required this.studentId, required this.day, required this.student});
  final String studentId;
  final String day;
  final bool student;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final lines = s.diaryFor(studentId, day);
    final g = s.signature(studentId, day);
    final private = lines.any((e) => e.forStudentId != null);
    final isToday = day == s.todayKey;
    return RowTile(
      title: isToday ? 'Today, ${fmtDay(parseDayKey(day))}' : fmtDay(parseDayKey(day)),
      subtitle:
          '${plural(s.classesOn(s.student(studentId).sectionId, parseDayKey(day)).length, 'class', 'classes')}, ${plural(lines.where((e) => e.kind == DiaryKind.homework).length, 'homework', 'homework')}${private ? ', a note for you' : ''}',
      trailing: g != null
          ? Pill('Signed ${fmtTime(g.at)}', tone: Tone.good)
          : student
          ? null
          : Pill('Not signed', tone: isToday ? Tone.warn : Tone.bad),
      onTap: () => push(context, DiaryDayScreen(studentId: studentId, day: day)),
    );
  }
}

/// Every released diary day for a child.
class DiaryScreen extends StatelessWidget {
  const DiaryScreen({super.key, required this.studentId});
  final String studentId;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final st = s.student(studentId);
    final days = s.releasedDiaryDays(studentId);
    final student = _isStudentView(s, studentId);
    return ProtoPage(
      title: 'Classes and diary',
      stage: 3,
      children: [
        Muted('${st.name} · ${s.sectionOf(st).label}'),
        if (days.isEmpty) const EmptyState('No diary days yet', icon: Icons.edit_note_outlined) else ListCard([for (final d in days) _DiaryDayRow(studentId: studentId, day: d, student: student)]),
        if (!student) const Muted('Days not signed stay here, and you can sign them late. The class facilitator sees who has signed.', size: 12),
      ],
    );
  }
}

/// One day of the class diary: lines by subject, a private note on top, and
/// the signature (parents only; students read).
class DiaryDayScreen extends StatefulWidget {
  const DiaryDayScreen({super.key, required this.studentId, required this.day});
  final String studentId;
  final String day;

  @override
  State<DiaryDayScreen> createState() => _DiaryDayScreenState();
}

class _DiaryDayScreenState extends State<DiaryDayScreen> {
  final _reply = TextEditingController();

  @override
  void dispose() {
    _reply.dispose();
    super.dispose();
  }

  void _sign() {
    if (!needOnline(context)) return;
    context.storeRead.signDiary(widget.studentId, widget.day, reply: _reply.text);
    _reply.clear();
    toast(context, 'Signed. The facilitator can see it.');
  }

  Future<void> _undo() async {
    final ok = await confirmSheet(context, title: 'Undo signature?', body: 'The diary will show as not signed again.', confirm: 'Undo signature');
    if (!ok || !mounted || !needOnline(context)) return;
    context.storeRead.undoSignature(widget.studentId, widget.day);
    toast(context, 'Signature undone.');
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final st = s.student(widget.studentId);
    final date = parseDayKey(widget.day);
    final student = _isStudentView(s, st.id);
    final released = s.diaryReleased(widget.day);
    final lines = s.diaryFor(st.id, widget.day);
    final private = lines.where((e) => e.forStudentId != null).toList();
    final byClass = s.diaryByClass(st.id, widget.day);
    final g = s.signature(st.id, widget.day);

    if (!released) {
      // Before the release time: the day's classes, without what was taught yet.
      return ProtoPage(
        title: 'Classes, ${fmtDay(date)}',
        stage: 3,
        children: [
          Muted('${st.name} · ${s.sectionOf(st).label} · ${fmtDate(date)}'),
          Note('What was taught and the homework arrive at ${fmtTime(s.releaseTime(date))} with the class diary.', icon: Icons.schedule),
          for (final c in byClass)
            if (c.slot != null) ClassDiaryCard(slot: c.slot!, entries: const [], pending: true),
        ],
      );
    }

    Widget? bottom;
    final children = <Widget>[
      Muted('${st.name} · ${s.sectionOf(st).label} · ${fmtDate(date)}'),
      for (final e in private)
        ProtoCard(
          accent: AppColors.warn,
          color: AppColors.warnSoft,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Eyebrow('${student ? 'For you and your family' : 'For you'} · ${s.personOrNull(e.facilitatorId)?.name ?? e.subject}', color: AppColors.warn),
              const SizedBox(height: 4),
              Text(e.text),
            ],
          ),
        ),
      if (byClass.isEmpty) const EmptyState('No classes or diary entries for this day', icon: Icons.edit_note_outlined),
      for (final c in byClass) c.slot == null ? ClassDiaryCard.other(entries: c.entries) : ClassDiaryCard(slot: c.slot!, entries: c.entries),
    ];

    if (student) {
      children.add(Muted(g == null ? 'Your parents sign the diary in their app.' : 'Signed by ${s.personOrNull(g.byId)?.name ?? 'your family'}, ${fmtDayTime(g.at)}.', size: 12));
    } else if (g != null) {
      children.addAll([
        Note('Signed by ${s.personOrNull(g.byId)?.name ?? 'you'} · ${fmtDayTime(g.at)}${g.reply == null ? '' : '\nYour reply: "${g.reply}"'}', tone: Tone.good, icon: Icons.check_circle_outline),
        if (s.canUndoSignature(g))
          Align(
            alignment: Alignment.centerLeft,
            child: OutlinedButton.icon(onPressed: _undo, icon: const Icon(Icons.undo), label: const Text('Undo signature')),
          )
        else
          const Muted('A signature can only be undone on the day it was made.', size: 12),
      ]);
    } else {
      children.addAll([
        if (widget.day != s.todayKey) const Note('This day was not signed. You can still sign it now.', tone: Tone.warn),
        Field(key: const Key('diary-reply'), label: 'Reply to the facilitator (optional)', controller: _reply, maxLines: 2, hint: 'For example: found the book, it was at home.'),
      ]);
      bottom = FilledButton(key: const Key('diary-sign'), onPressed: _sign, child: Text(widget.day == s.todayKey ? 'I have read today\'s diary · Sign' : 'I have read it · Sign'));
    }

    return ProtoPage(title: 'Classes and diary, ${fmtDay(date)}', stage: 3, bottom: bottom, children: children);
  }
}

/// One class in the day: period, time, subject and who taught it (or covered),
/// with what was taught, the homework and any note from the class diary.
class ClassDiaryCard extends StatelessWidget {
  const ClassDiaryCard({super.key, required TimetableSlot this.slot, required this.entries, this.pending = false});
  const ClassDiaryCard.other({super.key, required this.entries}) : slot = null, pending = false;
  final TimetableSlot? slot;
  final List<DiaryEntry> entries;
  final bool pending;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final t = slot;
    final kinds = [DiaryKind.classwork, DiaryKind.homework, DiaryKind.note];
    return ProtoCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              if (t != null)
                Container(
                  width: 46,
                  padding: const EdgeInsets.symmetric(vertical: 4),
                  decoration: BoxDecoration(color: AppColors.accentSoft, borderRadius: BorderRadius.circular(AppRadius.sm)),
                  child: Column(
                    children: [
                      Text(
                        'P${t.period}',
                        style: const TextStyle(fontWeight: FontWeight.w800, color: AppColors.accent, fontSize: 14),
                      ),
                      Text(ProtoStore.periodTimes[t.period - 1], style: const TextStyle(color: AppColors.accent, fontSize: 12)),
                    ],
                  ),
                ),
              if (t != null) const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(t?.subject ?? 'Other notes', style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 16)),
                    if (t != null) Muted(s.slotFacilitatorName(t), size: 12),
                  ],
                ),
              ),
            ],
          ),
          if (pending)
            const Padding(padding: EdgeInsets.only(top: 8), child: Muted('Shows after the diary goes out.', size: 12))
          else if (entries.isEmpty)
            const Padding(padding: EdgeInsets.only(top: 8), child: Muted('Nothing written for this class.', size: 12))
          else
            for (final k in kinds)
              for (final e in entries.where((e) => e.kind == k))
                Padding(
                  padding: const EdgeInsets.only(top: 8),
                  child: Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      SizedBox(width: 82, child: Pill(k.label, tone: k == DiaryKind.homework ? Tone.accent : (k == DiaryKind.note ? Tone.warn : Tone.mute))),
                      const SizedBox(width: 8),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(t == null ? '${e.subject}: ${e.text}' : e.text),
                            if (e.assignmentId != null && s.assignments.any((a) => a.id == e.assignmentId))
                              Muted('To hand in by ${fmtDay(s.assignment(e.assignmentId!).due)}. See Homework to hand in.', size: 12),
                            if (e.homework case final h?) Muted('For ${fmtDay(h.due)}. Nothing to hand in.${h.attachment == null ? '' : ' Attached: ${h.attachment}'}', size: 12),
                          ],
                        ),
                      ),
                    ],
                  ),
                ),
        ],
      ),
    );
  }
}
