import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import 'facilitator_store.dart';
import 'student_sheet.dart';
import 'work_tab.dart' show HomeworkFormScreen, HomeworkView;

/// The last [n] school days up to today, newest first.
List<DateTime> recentSchoolDays(DateTime today, [int n = 5]) {
  final out = <DateTime>[];
  for (var d = dateOnly(today); out.length < n; d = d.subtract(const Duration(days: 1))) {
    if (d.weekday <= 5) out.add(d);
  }
  return out;
}

enum DiaryView { today, homework, byClass }

/// Class diary: the one place to write a class up. "Today" lists my periods;
/// a tap opens the diary for that class, homework included. "Homework" shows
/// what was handed in and what to mark. "By class" shows a section's lines
/// for a day, private notes, and the class facilitator's sign-off list.
class DiaryTab extends StatefulWidget {
  const DiaryTab({super.key, this.start = DiaryView.today});
  final DiaryView start;
  @override
  State<DiaryTab> createState() => _DiaryTabState();
}

class _DiaryTabState extends State<DiaryTab> {
  String? _sectionId;
  DateTime? _day;
  late DiaryView _view = widget.start;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final toggle = SegmentedButton<DiaryView>(
      segments: const [
        ButtonSegment(
          value: DiaryView.today,
          label: Text('Today', key: ValueKey('diary-view-periods')),
        ),
        ButtonSegment(
          value: DiaryView.homework,
          label: Text('Homework', key: ValueKey('diary-view-homework')),
        ),
        ButtonSegment(
          value: DiaryView.byClass,
          label: Text('By class', key: ValueKey('diary-view-day')),
        ),
      ],
      selected: {_view},
      showSelectedIcon: false,
      onSelectionChanged: (v) => setState(() => _view = v.first),
    );
    if (_view == DiaryView.today) return TabBody(children: [toggle, const _MyPeriods()]);
    if (_view == DiaryView.homework) return TabBody(children: [toggle, const HomeworkView()]);
    // My classes, and any class I cover a period in today.
    final sections = [...s.myTeachingSections, ...s.myCoveredSections];
    if (sections.isEmpty) return const TabBody(children: [EmptyState('You have no classes this year')]);
    if (!sections.any((x) => x.id == _sectionId)) _sectionId = sections.first.id;
    _day ??= s.today;
    final sec = s.section(_sectionId!);
    final key = dayKey(_day!);
    final isToday = sameDay(_day!, s.now);
    final lines = s.diaryForSection(sec.id, key).where(s.canSeeDiaryLine).toList();
    final bySubject = <String, List<DiaryEntry>>{};
    for (final e in lines) {
      bySubject.putIfAbsent(e.subject, () => []).add(e);
    }
    final release = fmtTime(s.releaseTime(_day!));
    final released = s.diaryReleased(key);
    // A covered class: lines go under the subject I cover there.
    final covered = s.coveredSubject(sec.id);
    final subject = s.subjectsICanUse(sec.id).isEmpty ? covered : null;

    return TabBody(
      children: [
        toggle,
        Picker<String>(
          key: ValueKey('diary-sec-$_sectionId'),
          label: 'Class',
          value: sec.id,
          items: {for (final x in sections) x.id: '${x.label}${s.isClassFacilitatorOf(x.id) ? ' (my class)' : (s.subjectsICanUse(x.id).isEmpty ? ' (cover today)' : '')}'},
          onChanged: (v) => setState(() => _sectionId = v),
        ),
        SingleChildScrollView(
          scrollDirection: Axis.horizontal,
          child: Row(
            children: [
              for (final d in recentSchoolDays(s.today))
                Padding(
                  padding: const EdgeInsets.only(right: 8),
                  child: ChoiceChip(label: Text(sameDay(d, s.now) ? 'Today' : fmtDay(d)), selected: sameDay(d, _day!), onSelected: (_) => setState(() => _day = d)),
                ),
            ],
          ),
        ),
        if (isToday)
          Note(
            released ? 'Went to parents at $release. Lines you add now go out as an update.' : 'Goes to parents at $release. Lines added after that go out as an update.',
            icon: Icons.schedule_outlined,
          )
        else
          const Muted('Past days can be read here. New lines go on today\'s diary.'),
        if (isToday && (subject != null || s.subjectsICanUse(sec.id).isNotEmpty))
          Row(
            children: [
              Expanded(
                child: FilledButton.icon(
                  key: const ValueKey('add-diary-line'),
                  onPressed: () => push(context, DiaryLineScreen(sectionId: sec.id, subject: subject)),
                  icon: const Icon(Icons.add),
                  label: const Text('Add a line'),
                ),
              ),
              const SizedBox(width: 8),
              Expanded(
                child: OutlinedButton.icon(
                  key: const ValueKey('add-private-note'),
                  onPressed: () => push(context, DiaryLineScreen(sectionId: sec.id, private: true, subject: subject)),
                  icon: const Icon(Icons.lock_outline),
                  label: const Text('Private note'),
                ),
              ),
            ],
          ),
        SectionHeader('${sec.label}, ${fmtDay(_day!)}', subtitle: plural(lines.length, 'line')),
        if (bySubject.isEmpty) const EmptyState('Nothing written for this day yet', icon: Icons.edit_note_outlined),
        for (final e in bySubject.entries) _SubjectCard(subject: e.key, lines: e.value),
        if (s.isClassFacilitatorOf(sec.id)) _SignOff(sectionId: sec.id, day: _day!, onPickDay: (d) => setState(() => _day = d)),
      ],
    );
  }
}

/// Today's periods from my timetable, covers included. Each one opens the
/// diary for that class.
class _MyPeriods extends StatelessWidget {
  const _MyPeriods();
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final slots = s.timetableForFacilitator(s.meId!, s.today);
    if (slots.isEmpty) return const EmptyState('No periods today', icon: Icons.event_available_outlined);
    final done = slots.where((t) => s.periodDiaryWritten(t.sectionId, t.period)).length;
    final release = fmtTime(s.releaseTime(s.now));
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Note(
          s.diaryReleased(s.todayKey)
              ? 'Today\'s diary went to parents at $release. What you write now goes out as an update.'
              : 'Write what you taught in each class. It all goes to parents at $release.',
          icon: Icons.schedule_outlined,
        ),
        const SizedBox(height: 4),
        SectionHeader('${dayName(s.now)} ${fmtDate(s.now)}', subtitle: '$done of ${slots.length} written'),
        const SizedBox(height: 8),
        ListCard([
          for (final t in slots)
            Builder(
              builder: (_) {
                final written = s.periodDiaryWritten(t.sectionId, t.period);
                return RowTile(
                  key: ValueKey('diary-period-${t.sectionId}-${t.period}'),
                  leading: SizedBox(
                    width: 48,
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          ProtoStore.periodTimes[t.period - 1],
                          style: const TextStyle(fontWeight: FontWeight.w700, fontSize: AppType.sm),
                        ),
                        Text('P${t.period}', style: const TextStyle(fontSize: 12, color: AppColors.muted)),
                      ],
                    ),
                  ),
                  title: s.section(t.sectionId).label,
                  subtitle: t.subject,
                  trailing: Pill(written ? 'Written' : 'Not written', tone: written ? Tone.good : Tone.warn, icon: written ? Icons.check : null),
                  onTap: () => push(context, PeriodDiaryScreen(sectionId: t.sectionId, period: t.period, subject: FacilitatorStore.plainSubject(t.subject))),
                );
              },
            ),
        ]),
      ],
    );
  }
}

/// The diary for one of today's periods: what was taught, and optionally
/// homework and a note to parents.
class PeriodDiaryScreen extends StatefulWidget {
  const PeriodDiaryScreen({super.key, required this.sectionId, required this.period, required this.subject});
  final String sectionId;
  final int period;
  final String subject;
  @override
  State<PeriodDiaryScreen> createState() => _PeriodDiaryScreenState();
}

class _PeriodDiaryScreenState extends State<PeriodDiaryScreen> {
  final _taught = TextEditingController();
  final _note = TextEditingController();
  String? _taughtErr, _noteErr;
  bool _filled = false;

  /// The homework as filled in on its form. It goes out with the diary.
  HomeworkDraft? _homework;

  @override
  void dispose() {
    _taught.dispose();
    _note.dispose();
    super.dispose();
  }

  Future<void> _editHomework({required bool started}) async {
    final d = await push<HomeworkDraft>(context, HomeworkFormScreen(sectionId: widget.sectionId, subject: widget.subject, initial: _homework, started: started));
    if (d != null && mounted) setState(() => _homework = d);
  }

  static String? _tooLong(String t) => t.trim().length > 300 ? 'Keep it under 300 characters.' : null;

  void _save() {
    final s = context.storeRead;
    setState(() {
      _taughtErr = _taught.text.trim().isEmpty ? 'Write what you taught in this class.' : _tooLong(_taught.text);
      _noteErr = _tooLong(_note.text);
    });
    if (_taughtErr != null || _noteErr != null) return;
    if (!needOnline(context)) return;
    s.savePeriodDiary(sectionId: widget.sectionId, period: widget.period, subject: widget.subject, taught: _taught.text, homework: _homework, note: _note.text);
    toast(context, s.diaryReleased(s.todayKey) ? 'Saved. It goes to parents now as an update.' : 'Saved. It goes to parents at ${fmtTime(s.releaseTime(s.now))}.');
    Navigator.pop(context);
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final sec = s.section(widget.sectionId);
    final cover = s.coverFor(sec.id, widget.period, s.today);
    final work = s.periodHomework(sec.id, widget.period);
    final started = work != null && s.homeworkStarted(work);
    if (!_filled) {
      final d = s.periodDiary(sec.id, widget.period);
      _taught.text = d.taught;
      _homework = s.periodHomeworkDraft(sec.id, widget.period);
      _note.text = d.note;
      _filled = true;
    }
    return ProtoPage(
      title: 'Class diary',
      stage: 3,
      bottom: FilledButton(key: const ValueKey('save-period-diary'), onPressed: _save, child: const Text('Save the diary')),
      children: [
        Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              '${sec.label} · ${widget.subject}',
              style: const TextStyle(fontWeight: FontWeight.w700, fontSize: AppType.lg),
            ),
            Muted('P${widget.period}, ${ProtoStore.periodTimes[widget.period - 1]} · ${fmtDay(s.now)}${cover != null ? ' · cover for ${s.person(cover.absentId).name}' : ''}'),
          ],
        ),
        Field(key: const ValueKey('period-taught'), label: 'What was taught', controller: _taught, maxLines: 4, error: _taughtErr, hint: 'Adding fractions with the same denominator.'),
        const Text('Homework', style: TextStyle(fontWeight: FontWeight.w600, fontSize: 14)),
        if (_homework == null)
          OutlinedButton.icon(
            key: const ValueKey('period-homework'),
            onPressed: () => _editHomework(started: started),
            icon: const Icon(Icons.add),
            label: const Text('Add homework'),
          )
        else
          ProtoCard(
            key: const ValueKey('period-homework'),
            onTap: () => _editHomework(started: started),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(_homework!.title, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 16)),
                      if (_homework!.instructions.isNotEmpty) Text(_homework!.instructions, maxLines: 2, overflow: TextOverflow.ellipsis),
                      Muted('Due ${fmtDayTime(_homework!.due)} · ${_homework!.how?.label ?? 'Nothing to hand in'}${_homework!.maxMark == null ? '' : ' · out of ${_homework!.maxMark}'}', size: 12),
                      if (_homework!.attachment != null) Muted('Attached: ${_homework!.attachment}', size: 12),
                    ],
                  ),
                ),
                if (started)
                  const Icon(Icons.edit_outlined, size: 20, color: AppColors.muted)
                else
                  IconButton(key: const ValueKey('period-homework-remove'), tooltip: 'Remove homework', onPressed: () => setState(() => _homework = null), icon: const Icon(Icons.close)),
              ],
            ),
          ),
        Field(key: const ValueKey('period-note'), label: 'Note to parents (if any)', controller: _note, maxLines: 3, error: _noteErr, hint: 'Please send a ruler tomorrow.'),
        Muted(
          s.diaryReleased(s.todayKey)
              ? 'Today\'s diary has gone out. This goes to the parents of ${sec.label} now as an update.'
              : 'The parents of ${sec.label} see this with the day\'s diary at ${fmtTime(s.releaseTime(s.now))}.',
        ),
      ],
    );
  }
}

class _SubjectCard extends StatelessWidget {
  const _SubjectCard({required this.subject, required this.lines});
  final String subject;
  final List<DiaryEntry> lines;
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    return ProtoCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Eyebrow(subject),
          for (final e in lines)
            Padding(
              padding: const EdgeInsets.only(top: 8),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Wrap(
                    spacing: 6,
                    runSpacing: 4,
                    children: [
                      Pill(e.kind.label, tone: e.kind == DiaryKind.homework ? Tone.accent : (e.kind == DiaryKind.note ? Tone.info : Tone.mute)),
                      if (e.forStudentId != null) Pill('Private, for ${firstName(s.student(e.forStudentId!).name)}\'s family', tone: Tone.warn, icon: Icons.lock_outline),
                    ],
                  ),
                  const SizedBox(height: 4),
                  Text(e.text),
                  Muted('${s.person(e.facilitatorId).name} · ${fmtTime(e.at)}', size: 12),
                ],
              ),
            ),
        ],
      ),
    );
  }
}

/// Who has signed a day's diary, their replies, who has not, and one reminder a day.
class _SignOff extends StatelessWidget {
  const _SignOff({required this.sectionId, required this.day, required this.onPickDay});
  final String sectionId;
  final DateTime day;
  final ValueChanged<DateTime> onPickDay;
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final key = dayKey(day);
    final students = s.studentsIn(sectionId);
    final signed = students.where((x) => s.signature(x.id, key) != null).toList();
    final unsigned = students.where((x) => s.signature(x.id, key) == null).toList();
    final header = SectionHeader('Signed by parents', subtitle: '${signed.length} of ${students.length} for ${fmtDay(day)}');
    if (!s.diaryReleased(key)) {
      final last = recentSchoolDays(s.today).firstWhere((d) => s.diaryReleased(dayKey(d)), orElse: () => day);
      return Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          header,
          const SizedBox(height: 8),
          Note('Parents can sign once the diary goes out at ${fmtTime(s.releaseTime(day))}.'),
          if (!sameDay(last, day)) TextButton(onPressed: () => onPickDay(last), child: Text('See ${fmtDay(last)}')),
        ],
      );
    }
    final reminded = s.remindedToday(sectionId, key);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        header,
        const SizedBox(height: 8),
        if (unsigned.isNotEmpty) ...[
          ProtoCard(
            accent: AppColors.warn,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text('Not signed (${unsigned.length})', style: const TextStyle(fontWeight: FontWeight.w700)),
                const SizedBox(height: 6),
                Wrap(
                  spacing: 6,
                  runSpacing: 6,
                  children: [for (final st in unsigned) ActionChip(label: Text(st.name), onPressed: () => showStudentSheet(context, st))],
                ),
                const SizedBox(height: 8),
                SizedBox(
                  width: double.infinity,
                  child: OutlinedButton.icon(
                    key: const ValueKey('remind-unsigned'),
                    onPressed: reminded
                        ? null
                        : () {
                            if (!needOnline(context)) return;
                            s.remindUnsigned(sectionId, key);
                            toast(context, 'Reminder sent to ${plural(unsigned.length, 'family', 'families')}.');
                          },
                    icon: const Icon(Icons.notifications_active_outlined),
                    label: Text(reminded ? 'Reminded today' : 'Remind the rest'),
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: 12),
        ],
        if (signed.isEmpty)
          const Muted('No one has signed yet.')
        else
          ListCard([
            for (final st in signed)
              Builder(
                builder: (_) {
                  final g = s.signature(st.id, key)!;
                  return RowTile(
                    title: st.name,
                    subtitle: '${s.person(g.byId).name} · ${fmtDayTime(g.at)}${g.reply != null ? '\n"${g.reply}"' : ''}',
                    trailing: const Icon(Icons.check_circle, color: AppColors.good, size: 20),
                  );
                },
              ),
          ]),
      ],
    );
  }
}

/// Add a line to today's diary, or a private note for one family.
class DiaryLineScreen extends StatefulWidget {
  const DiaryLineScreen({super.key, required this.sectionId, this.private = false, this.subject, this.period});
  final String sectionId;
  final bool private;

  /// Set when opened from a period on Today, so a cover facilitator can
  /// write for the class they are covering.
  final String? subject;
  final int? period;
  @override
  State<DiaryLineScreen> createState() => _DiaryLineScreenState();
}

class _DiaryLineScreenState extends State<DiaryLineScreen> {
  final _text = TextEditingController();
  String? _subject;
  String? _studentId;
  late DiaryKind _kind = widget.private ? DiaryKind.note : DiaryKind.classwork;
  String? _subjectErr, _studentErr, _textErr;

  @override
  void dispose() {
    _text.dispose();
    super.dispose();
  }

  void _save() {
    final s = context.storeRead;
    setState(() {
      _subjectErr = _subject == null ? 'Pick a subject.' : null;
      _studentErr = widget.private && _studentId == null ? 'Pick the student whose family should see this.' : null;
      _textErr = _text.text.trim().isEmpty ? 'Write the line first.' : (_text.text.trim().length > 300 ? 'Keep it under 300 characters.' : null);
    });
    if (_subjectErr != null || _studentErr != null || _textErr != null) return;
    if (!needOnline(context)) return;
    s.addDiaryEntry(
      sectionId: widget.sectionId,
      subject: _subject!,
      kind: _kind,
      text: _text.text,
      forStudentId: widget.private ? _studentId : null,
      period: _subject == widget.subject ? widget.period : null,
    );
    final after = s.diaryReleased(s.todayKey);
    toast(context, after ? 'Added. It goes out now as an update.' : 'Added. It goes to parents at ${fmtTime(s.releaseTime(s.now))}.');
    Navigator.pop(context);
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final sec = s.section(widget.sectionId);
    final subjects = {...s.subjectsICanUse(sec.id), ?widget.subject}.toList()..sort();
    _subject ??= widget.subject ?? s.subjectsTaught(s.meId!, sec.id).firstOrNull ?? (subjects.length == 1 ? subjects.first : null);
    return ProtoPage(
      title: widget.private ? 'Private note' : 'Add a diary line',
      stage: 3,
      bottom: FilledButton(key: const ValueKey('save-diary-line'), onPressed: _save, child: Text(widget.private ? 'Save private note' : 'Add to today\'s diary')),
      children: [
        Muted('${sec.label} · ${fmtDay(s.now)}'),
        if (widget.private) const Note('Only this student\'s family sees a private note. Use it for things like a forgotten book.', icon: Icons.lock_outline),
        if (widget.private)
          Picker<String>(
            key: const ValueKey('diary-student'),
            label: 'Student',
            value: _studentId,
            items: {for (final st in s.studentsIn(sec.id)) st.id: st.name},
            onChanged: (v) => setState(() => _studentId = v),
            error: _studentErr,
          ),
        Picker<String>(
          key: const ValueKey('diary-subject'),
          label: 'Subject',
          value: _subject,
          items: {for (final sj in subjects) sj: sj},
          onChanged: (v) => setState(() => _subject = v),
          error: _subjectErr,
        ),
        Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Text('Kind', style: TextStyle(fontWeight: FontWeight.w600, fontSize: 14)),
            const SizedBox(height: 6),
            Wrap(
              spacing: 8,
              children: [
                for (final k in const [DiaryKind.classwork, DiaryKind.note]) ChoiceChip(label: Text(k.label), selected: _kind == k, onSelected: (_) => setState(() => _kind = k)),
              ],
            ),
          ],
        ),
        Field(
          key: const ValueKey('diary-text'),
          label: 'Text',
          controller: _text,
          maxLines: 4,
          error: _textErr,
          hint: widget.private ? 'Tashi left her water bottle in class.' : 'Practised the 7 times table.',
        ),
        Muted(s.diaryReleased(s.todayKey) ? 'Today\'s diary has gone out. This line goes to parents now as an update.' : 'The day\'s diary goes to parents at ${fmtTime(s.releaseTime(s.now))}.'),
      ],
    );
  }
}
