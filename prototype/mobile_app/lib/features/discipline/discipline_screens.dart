import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import '../facilitator/facilitator_store.dart';

// The discipline record. Not in the PRD yet: added at the owner's request on
// 2026-12-06. Shown with the class diary's stage (3) until it is scheduled.
const disciplineStage = 3;

/// A child's discipline record, as the family sees it. Parents acknowledge
/// each note, with an optional reply; a student with a login reads only.
class DisciplineScreen extends StatelessWidget {
  const DisciplineScreen({super.key, required this.studentId});
  final String studentId;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final st = s.student(studentId);
    final list = s.disciplineFor(studentId);
    final toRead = list.where((d) => d.acknowledgedAt == null).length;
    return ProtoPage(
      title: 'Discipline record',
      stage: disciplineStage,
      children: [
        Muted('${st.name} · ${s.sectionOf(st).label} · this school year'),
        if (list.isEmpty)
          const EmptyState('Nothing on the record', message: 'Well done!', icon: Icons.sentiment_satisfied_alt_outlined)
        else ...[
          StatRow([
            StatTile(value: '${list.length}', label: 'Notes this year'),
            StatTile(value: '${list.where((d) => d.severity == Severity.serious).length}', label: 'Serious', tone: Tone.bad),
            StatTile(value: '$toRead', label: 'Not yet read', tone: toRead > 0 ? Tone.warn : null),
          ]),
          for (final d in list)
            DisciplineCard(
              record: d,
              onTap: () => push(context, DisciplineDetailScreen(recordId: d.id)),
            ),
        ],
        const Muted('The class facilitator or the principal can tell you more. Call the school office if you want to talk about a note.', size: 12),
      ],
    );
  }
}

class DisciplineCard extends StatelessWidget {
  const DisciplineCard({super.key, required this.record, this.onTap, this.showStudent = false});
  final DisciplineRecord record;
  final VoidCallback? onTap;
  final bool showStudent;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final d = record;
    final serious = d.severity == Severity.serious;
    final st = s.student(d.studentId);
    return ProtoCard(
      onTap: onTap,
      accent: serious ? AppColors.bad : null,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(showStudent ? '${st.name} · ${s.sectionOf(st).label}' : d.category, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 16)),
              ),
              Muted(fmtDay(d.date), size: 12),
            ],
          ),
          if (showStudent) Muted(d.category, size: 14),
          const SizedBox(height: 4),
          Text(d.description, maxLines: 3, overflow: TextOverflow.ellipsis),
          const SizedBox(height: 8),
          Wrap(
            spacing: 6,
            runSpacing: 6,
            children: [
              Pill(serious ? 'Serious' : 'Minor', tone: serious ? Tone.bad : Tone.mute),
              Pill(d.action, tone: Tone.info),
              d.acknowledgedAt == null ? const Pill('Not yet read by parents', tone: Tone.warn) : const Pill('Read by parents', tone: Tone.good, icon: Icons.check),
            ],
          ),
        ],
      ),
    );
  }
}

class DisciplineDetailScreen extends StatefulWidget {
  const DisciplineDetailScreen({super.key, required this.recordId});
  final String recordId;
  @override
  State<DisciplineDetailScreen> createState() => _DisciplineDetailScreenState();
}

class _DisciplineDetailScreenState extends State<DisciplineDetailScreen> {
  final _reply = TextEditingController();

  @override
  void dispose() {
    _reply.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final d = s.discipline.firstWhere((x) => x.id == widget.recordId);
    final st = s.student(d.studentId);
    final isParent = st.guardianIds.contains(s.meId);
    final canAck = isParent && d.acknowledgedAt == null;
    return ProtoPage(
      title: d.category,
      stage: disciplineStage,
      bottom: canAck
          ? FilledButton(
              key: const Key('discipline-ack'),
              onPressed: () {
                if (!needOnline(context)) return;
                context.storeRead.acknowledgeDiscipline(d.id, reply: _reply.text);
                toast(context, 'Thank you. The school can see you have read it.');
              },
              child: const Text('I have read this'),
            )
          : null,
      children: [
        ProtoCard(
          accent: d.severity == Severity.serious ? AppColors.bad : null,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              KV('Student', '${st.name}, ${s.sectionOf(st).label}'),
              KV('Date', fmtDate(d.date)),
              KV('Type', d.category),
              KV('How serious', d.severity == Severity.serious ? 'Serious' : 'Minor'),
              KV('What the school did', d.action),
              KV('Recorded by', s.person(d.recordedById).name),
              const SizedBox(height: 10),
              const Eyebrow('What happened'),
              const SizedBox(height: 4),
              Text(d.description, style: const TextStyle(fontSize: 16)),
            ],
          ),
        ),
        if (d.acknowledgedAt != null)
          Note(
            'Read by ${s.personOrNull(d.acknowledgedById)?.name ?? 'the family'}, ${fmtDayTime(d.acknowledgedAt!)}${d.parentReply == null ? '' : '\nReply: "${d.parentReply}"'}',
            tone: Tone.good,
            icon: Icons.check_circle_outline,
          ),
        if (canAck) Field(key: const Key('discipline-reply'), label: 'Reply to the school (optional)', controller: _reply, maxLines: 3, hint: 'For example: we have talked about it at home.'),
        if (!isParent && st.loginPersonId == s.meId) const Muted('Your parents see this note in their app too.', size: 12),
      ],
    );
  }
}

/// Staff add a note to a student's record. The family, the class facilitator
/// and, for a serious note, the principal are told.
class NewDisciplineScreen extends StatefulWidget {
  const NewDisciplineScreen({super.key, this.studentId});

  /// Null when opened from the facilitator's list: the form then asks for
  /// the class and the student.
  final String? studentId;
  @override
  State<NewDisciplineScreen> createState() => _NewDisciplineScreenState();
}

class _NewDisciplineScreenState extends State<NewDisciplineScreen> {
  String? _category;
  String? _sectionId;
  late String? _studentId = widget.studentId;
  String? _studentErr;
  String _action = ProtoStore.disciplineActions.first;
  Severity _severity = Severity.minor;
  final _text = TextEditingController();
  String? _catErr, _textErr;
  bool _today = true;

  @override
  void dispose() {
    _text.dispose();
    super.dispose();
  }

  void _save() {
    setState(() {
      _studentErr = _studentId == null ? 'Pick the student.' : null;
      _catErr = _category == null ? 'Pick what kind of note this is.' : null;
      _textErr = _text.text.trim().length < 10 ? 'Say what happened in a sentence or two. Parents read this.' : null;
    });
    if (_studentErr != null || _catErr != null || _textErr != null || !needOnline(context)) return;
    final s = context.storeRead;
    var date = _today ? s.today : s.today.subtract(const Duration(days: 1));
    while (date.weekday > 5) {
      date = date.subtract(const Duration(days: 1));
    }
    s.recordDiscipline(studentId: _studentId!, date: date, category: _category!, description: _text.text, action: _action, severity: _severity);
    Navigator.pop(context);
    toast(context, 'Saved. The parents are told in the app.');
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final st = _studentId == null ? null : s.student(_studentId!);
    final sections = widget.studentId == null ? s.myTeachingSections : const <Section>[];
    if (widget.studentId == null && sections.isNotEmpty) _sectionId ??= sections.first.id;
    return ProtoPage(
      title: 'Add a discipline note',
      stage: disciplineStage,
      bottom: FilledButton(key: const Key('discipline-save'), onPressed: _save, child: const Text('Save and tell the parents')),
      children: [
        if (widget.studentId != null)
          Muted('${st!.name} · ${s.sectionOf(st).label}')
        else ...[
          Picker<String>(
            key: ValueKey('discipline-class-$_sectionId'),
            label: 'Class',
            value: _sectionId,
            items: {for (final x in sections) x.id: '${x.label}${s.isClassFacilitatorOf(x.id) ? ' (my class)' : ''}'},
            onChanged: (v) => setState(() {
              _sectionId = v;
              _studentId = null;
            }),
          ),
          Picker<String>(
            key: ValueKey('discipline-student-$_sectionId'),
            label: 'Student',
            value: _studentId,
            items: {if (_sectionId != null) for (final x in s.studentsIn(_sectionId!)) x.id: x.name},
            onChanged: (v) => setState(() => _studentId = v),
            error: _studentErr,
          ),
        ],
        SegmentedButton<bool>(
          segments: const [
            ButtonSegment(value: true, label: Text('Today')),
            ButtonSegment(value: false, label: Text('Last school day')),
          ],
          selected: {_today},
          onSelectionChanged: (v) => setState(() => _today = v.first),
        ),
        Picker<String>(
          key: const Key('discipline-category'),
          label: 'What kind of note',
          value: _category,
          items: {for (final c in ProtoStore.disciplineCategories) c: c},
          onChanged: (v) => setState(() => _category = v),
          error: _catErr,
        ),
        Field(key: const Key('discipline-text'), label: 'What happened', controller: _text, maxLines: 4, error: _textErr, hint: 'Facts only, kindly worded. The parents read this.'),
        Picker<String>(label: 'What the school did', value: _action, items: {for (final a in ProtoStore.disciplineActions) a: a}, onChanged: (v) => setState(() => _action = v ?? _action)),
        const Text('How serious', style: TextStyle(fontWeight: FontWeight.w600, fontSize: 14)),
        SegmentedButton<Severity>(
          segments: const [
            ButtonSegment(value: Severity.minor, label: Text('Minor')),
            ButtonSegment(value: Severity.serious, label: Text('Serious')),
          ],
          selected: {_severity},
          onSelectionChanged: (v) => setState(() => _severity = v.first),
        ),
        if (_severity == Severity.serious) const Note('The principal is told about serious notes.', tone: Tone.warn),
      ],
    );
  }
}

/// Every note in the school, newest first, for the principal.
class SchoolDisciplineScreen extends StatefulWidget {
  const SchoolDisciplineScreen({super.key});
  @override
  State<SchoolDisciplineScreen> createState() => _SchoolDisciplineScreenState();
}

class _SchoolDisciplineScreenState extends State<SchoolDisciplineScreen> {
  bool _seriousOnly = false;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final all = s.discipline.where((d) => s.student(d.studentId).schoolId == s.schoolId).toList()..sort((a, b) => b.date.compareTo(a.date));
    final list = _seriousOnly ? all.where((d) => d.severity == Severity.serious).toList() : all;
    final byClass = <String, int>{};
    for (final d in all) {
      final label = s.sectionOf(s.student(d.studentId)).label;
      byClass[label] = (byClass[label] ?? 0) + 1;
    }
    return ProtoPage(
      title: 'Discipline',
      stage: disciplineStage,
      children: [
        StatRow([
          StatTile(value: '${all.length}', label: 'Notes this year'),
          StatTile(value: '${all.where((d) => d.severity == Severity.serious).length}', label: 'Serious', tone: Tone.bad),
          StatTile(value: '${all.where((d) => d.acknowledgedAt == null).length}', label: 'Not read by parents', tone: Tone.warn),
        ]),
        Wrap(spacing: 6, runSpacing: 6, children: [for (final e in byClass.entries) Pill('${e.key}: ${e.value}')]),
        Row(
          children: [FilterChip(label: const Text('Serious only'), selected: _seriousOnly, onSelected: (v) => setState(() => _seriousOnly = v))],
        ),
        if (list.isEmpty) const EmptyState('No notes', icon: Icons.gavel_outlined),
        for (final d in list)
          DisciplineCard(
            record: d,
            showStudent: true,
            onTap: () => push(context, DisciplineDetailScreen(recordId: d.id)),
          ),
      ],
    );
  }
}

/// A facilitator's discipline notes: every note on their own class, and the
/// notes they wrote on students of other classes. They add a note from here.
class FacilitatorDisciplineScreen extends StatefulWidget {
  const FacilitatorDisciplineScreen({super.key});
  @override
  State<FacilitatorDisciplineScreen> createState() => _FacilitatorDisciplineScreenState();
}

class _FacilitatorDisciplineScreenState extends State<FacilitatorDisciplineScreen> {
  String? _sectionId;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final all = s.myDisciplineNotes;
    final list = _sectionId == null ? all : all.where((d) => s.student(d.studentId).sectionId == _sectionId).toList();
    final mine = s.myClassSections.map((x) => x.label).join(', ');
    return ProtoPage(
      title: 'Discipline',
      stage: disciplineStage,
      bottom: FilledButton.icon(
        key: const Key('fac-discipline-add'),
        onPressed: () => push(context, const NewDisciplineScreen()),
        icon: const Icon(Icons.add),
        label: const Text('Add a note'),
      ),
      children: [
        StatRow([
          StatTile(value: '${all.length}', label: 'Notes this year'),
          StatTile(value: '${all.where((d) => d.severity == Severity.serious).length}', label: 'Serious', tone: Tone.bad),
          StatTile(value: '${all.where((d) => d.acknowledgedAt == null).length}', label: 'Not read by parents', tone: Tone.warn),
        ]),
        SingleChildScrollView(
          scrollDirection: Axis.horizontal,
          child: Row(
            children: [
              Padding(
                padding: const EdgeInsets.only(right: 8),
                child: ChoiceChip(label: const Text('All classes'), selected: _sectionId == null, onSelected: (_) => setState(() => _sectionId = null)),
              ),
              for (final x in s.myTeachingSections)
                Padding(
                  padding: const EdgeInsets.only(right: 8),
                  child: ChoiceChip(label: Text(x.label), selected: _sectionId == x.id, onSelected: (_) => setState(() => _sectionId = x.id)),
                ),
            ],
          ),
        ),
        if (list.isEmpty) const EmptyState('No notes', message: 'Notes you add for a student show here.', icon: Icons.gavel_outlined),
        for (final d in list)
          DisciplineCard(
            record: d,
            showStudent: true,
            onTap: () => push(context, DisciplineDetailScreen(recordId: d.id)),
          ),
        Muted(mine.isEmpty ? 'You see the notes you wrote. The class facilitator and the principal see the full record.' : 'You see every note on $mine, and the notes you wrote for other classes.', size: 12),
      ],
    );
  }
}

/// The record inside a staff member's view of one student: the notes they may
/// see, and a button to add one.
class StaffDisciplineSection extends StatelessWidget {
  const StaffDisciplineSection({super.key, required this.student});
  final Student student;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final all = s.disciplineFor(student.id);
    final full = s.canSeeDiscipline(s.meId!, student);
    final visible = full ? all : all.where((d) => d.recordedById == s.meId).toList();
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            const Expanded(child: Eyebrow('Discipline record')),
            TextButton.icon(
              key: const Key('discipline-add'),
              onPressed: () => push(context, NewDisciplineScreen(studentId: student.id)),
              icon: const Icon(Icons.add, size: 18),
              label: const Text('Add a note'),
            ),
          ],
        ),
        if (visible.isEmpty) Muted(full ? 'Nothing on the record.' : 'You have not added any notes. The class facilitator and the principal see the full record.', size: 12),
        for (final d in visible.take(3))
          Padding(
            padding: const EdgeInsets.only(bottom: 6),
            child: DisciplineCard(
              record: d,
              onTap: () => push(context, DisciplineDetailScreen(recordId: d.id)),
            ),
          ),
        if (visible.length > 3) Muted('and ${visible.length - 3} more', size: 12),
      ],
    );
  }
}
