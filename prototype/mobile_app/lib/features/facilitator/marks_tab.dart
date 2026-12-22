import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import 'facilitator_store.dart';
import 'student_sheet.dart';
import 'work_tab.dart' show markError;

/// Marks section: the open term's marks and rubric levels per section and subject,
/// class performance, and sending results to the principal.
class MarksTab extends StatefulWidget {
  const MarksTab({super.key});
  @override
  State<MarksTab> createState() => _MarksTabState();
}

class _MarksTabState extends State<MarksTab> {
  String? _sectionId;
  String? _subject;
  String? _assessmentId;
  bool _rubric = false;
  final Map<String, TextEditingController> _ctl = {};
  final Map<String, String?> _err = {};

  @override
  void dispose() {
    for (final c in _ctl.values) {
      c.dispose();
    }
    super.dispose();
  }

  String _k(String studentId) => '$_sectionId|$_subject|$_assessmentId|$studentId';

  TextEditingController _field(ProtoStore s, String studentId) =>
      _ctl.putIfAbsent(_k(studentId), () => TextEditingController(text: s.markBook.mark(studentId, _subject!, _assessmentId!)?.toString() ?? ''));

  void _save(ProtoStore s, Assessment a, List<Student> students) {
    var bad = 0, changed = 0;
    final values = <String, int?>{};
    for (final st in students) {
      final text = _field(s, st.id).text.trim();
      final err = markError(text, a.outOf);
      _err[_k(st.id)] = err;
      if (err != null) {
        bad++;
        continue;
      }
      values[st.id] = text.isEmpty ? null : int.parse(text);
    }
    setState(() {});
    if (bad > 0) {
      toast(context, 'Fix ${plural(bad, 'mark')} first. Nothing was saved.');
      return;
    }
    if (!needOnline(context)) return;
    for (final e in values.entries) {
      if (s.markBook.mark(e.key, _subject!, a.id) != e.value) changed++;
      s.markBook.setMark(e.key, _subject!, a.id, e.value);
    }
    s.commit();
    toast(context, changed == 0 ? 'No changes.' : 'Saved ${plural(changed, 'mark')}.');
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final sections = s.myTeachingSections;
    if (sections.isEmpty) return const TabBody(children: [EmptyState('You have no classes this year')]);
    final term = s.currentTerm;
    final assessments = s.assessmentsFor(term.id);
    _sectionId ??= sections.first.id;
    final sec = s.section(_sectionId!);
    final subjects = s.subjectsTaught(s.meId!, sec.id).isEmpty ? s.subjectsICanUse(sec.id) : s.subjectsTaught(s.meId!, sec.id);
    if (_subject == null || !subjects.contains(_subject)) _subject = subjects.firstOrNull;
    final tests = _subject == null ? const <Assessment>[] : s.classTestsFor(sec.id, _subject!, term.id);
    final all = [...assessments, ...tests];
    final a = all.where((x) => x.id == _assessmentId).firstOrNull ?? all.first;
    _assessmentId = a.id;
    final isClassTest = a.kind == AssessmentKind.classTest;
    final students = s.studentsIn(sec.id);
    final approval = s.resultsApprovalFor(sec.id, term.id);
    final sent = approval != null && approval.returnedNote == null;
    // Class tests are the facilitator's own and never go for approval.
    final locked = sent && (_rubric || !isClassTest);

    final children = <Widget>[
      SectionHeader(term.label, subtitle: sent ? 'Sent for approval: marks are locked' : 'Open for marks'),
      Row(
        children: [
          Expanded(
            child: Picker<String>(
              key: ValueKey('mk-sec-$_sectionId'),
              label: 'Class',
              value: sec.id,
              items: {for (final x in sections) x.id: x.label},
              onChanged: (v) => setState(() => _sectionId = v),
            ),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Picker<String>(
              key: ValueKey('mk-subj-$_sectionId-$_subject'),
              label: 'Subject',
              value: _subject,
              items: {for (final sj in subjects) sj: sj},
              onChanged: (v) => setState(() => _subject = v),
            ),
          ),
        ],
      ),
      Wrap(
        spacing: 8,
        children: [
          ChoiceChip(label: const Text('Marks'), selected: !_rubric, onSelected: (_) => setState(() => _rubric = false)),
          ChoiceChip(label: Text(s.rubric.name), selected: _rubric, onSelected: (_) => setState(() => _rubric = true)),
        ],
      ),
    ];

    if (_subject == null) {
      children.add(const EmptyState('No subjects to mark in this class'));
    } else if (!_rubric) {
      final entered = students.where((st) => s.markBook.mark(st.id, _subject!, a.id) != null).length;
      children.addAll([
        Wrap(
          spacing: 8,
          runSpacing: 4,
          children: [
            for (final x in all)
              ChoiceChip(key: ValueKey('mk-test-${x.id}'), label: Text(s.assessmentName(x, sec.id)), selected: x.id == a.id, onSelected: (_) => setState(() => _assessmentId = x.id)),
            ActionChip(
              key: const ValueKey('add-class-test'),
              avatar: const Icon(Icons.add, size: 18),
              label: const Text('Class test'),
              onPressed: () async {
                final made = await push<Assessment>(context, NewClassTestScreen(sectionId: sec.id, subject: _subject!));
                if (made != null && mounted) setState(() => _assessmentId = made.id);
              },
            ),
          ],
        ),
        Muted('$entered of ${students.length} entered · out of ${a.outOf}${a.date == null ? '' : ' · ${fmtDay(a.date!)}'}'),
        if (isClassTest)
          Muted('Your own test. Families see each mark once you save it. It does not count toward the report card.', size: 12)
        else if (a.kind == AssessmentKind.unitTest)
          const Muted('Families see each mark once you save it. It also goes on the report card.', size: 12)
        else
          const Muted('Families see exam marks on the report card, after the principal approves.', size: 12),
        if (locked) const Note('These marks are with the principal. They open again if the results are returned.', tone: Tone.warn, icon: Icons.lock_outline),
        ListCard([
          for (final st in students)
            Padding(
              key: ValueKey('mk-row-${st.id}'),
              padding: const EdgeInsets.fromLTRB(14, 6, 10, 6),
              child: Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Expanded(
                    child: InkWell(
                      onTap: () => showStudentSheet(context, st),
                      child: Padding(padding: const EdgeInsets.only(top: 10), child: StudentName(st)),
                    ),
                  ),
                  SizedBox(
                    width: 104,
                    child: TextField(
                      key: ValueKey('mark-${st.id}'),
                      controller: _field(s, st.id),
                      enabled: !locked,
                      keyboardType: TextInputType.number,
                      textAlign: TextAlign.center,
                      textInputAction: TextInputAction.next,
                      decoration: InputDecoration(suffixText: '/${a.outOf}', errorText: _err[_k(st.id)], errorMaxLines: 2),
                    ),
                  ),
                ],
              ),
            ),
        ]),
        FilledButton(key: const ValueKey('save-marks'), onPressed: locked ? null : () => _save(s, a, students), child: const Text('Save marks')),
        if (isClassTest)
          TextButton.icon(
            key: const ValueKey('remove-class-test'),
            onPressed: () async {
              final ok = await confirmSheet(
                context,
                title: 'Remove ${a.name}?',
                body: entered == 0 ? 'No marks are entered for it.' : 'The ${plural(entered, 'mark')} entered for it are removed too, and families no longer see them.',
                confirm: 'Remove',
                danger: true,
              );
              if (!ok || !context.mounted || !needOnline(context)) return;
              s.removeClassTest(a);
            },
            icon: const Icon(Icons.delete_outline),
            label: const Text('Remove this class test'),
          ),
      ]);
    } else {
      children.addAll([
        Muted('Tap a student to set a level for each criterion: ${s.rubric.levels.join(', ')}.'),
        ListCard([
          for (final st in students)
            Builder(
              builder: (_) {
                final done = s.rubric.criteria.where((c) => s.markBook.level(st.id, _subject!, term.id, c) != null).length;
                return RowTile(
                  key: ValueKey('rb-${st.id}'),
                  title: st.name,
                  subtitle: done == 0
                      ? 'Not graded yet'
                      : s.rubric.criteria
                            .map((c) {
                              final l = s.markBook.level(st.id, _subject!, term.id, c);
                              return '${c.substring(0, 3)}: ${l == null ? '-' : s.rubric.levels[l]}';
                            })
                            .join(' · '),
                  trailing: Pill('$done/${s.rubric.criteria.length}', tone: done == s.rubric.criteria.length ? Tone.good : Tone.mute),
                  onTap: locked ? null : () => showRubricSheet(context, sectionId: sec.id, subject: _subject!, termId: term.id, studentId: st.id),
                );
              },
            ),
        ]),
      ]);
    }

    children.addAll([
      const SizedBox(height: 4),
      _ResultsCard(sectionId: sec.id, term: term),
      ListCard([
        RowTile(
          leading: const Icon(Icons.insights_outlined, color: AppColors.accent),
          title: 'Class performance',
          subtitle: 'Subject averages and students falling behind',
          onTap: () => push(context, const PerformanceScreen()),
        ),
      ]),
    ]);
    return TabBody(children: children);
  }
}

/// Rubric marking for a class in one sheet: a level per criterion (saved at
/// once), a comment, and "Save and next" to the next student not fully marked.
Future<void> showRubricSheet(BuildContext context, {required String sectionId, required String subject, required String termId, required String studentId}) => showSheet(
  context: context,
  isScrollControlled: true,
  builder: (_) => _RubricSheet(sectionId: sectionId, subject: subject, termId: termId, studentId: studentId),
);

class _RubricSheet extends StatefulWidget {
  const _RubricSheet({required this.sectionId, required this.subject, required this.termId, required this.studentId});
  final String sectionId;
  final String subject;
  final String termId;
  final String studentId;
  @override
  State<_RubricSheet> createState() => _RubricSheetState();
}

class _RubricSheetState extends State<_RubricSheet> {
  late String _studentId = widget.studentId;
  late final _comment = TextEditingController(text: context.storeRead.markBook.rubricComment(_studentId, widget.subject, widget.termId));

  @override
  void dispose() {
    _comment.dispose();
    super.dispose();
  }

  bool _done(ProtoStore s, String studentId) => s.rubric.criteria.every((c) => s.markBook.level(studentId, widget.subject, widget.termId, c) != null);

  /// The next student after this one, in class order, not fully marked.
  Student? _next(ProtoStore s) {
    final list = s.studentsIn(widget.sectionId);
    final i = list.indexWhere((x) => x.id == _studentId);
    for (var k = 1; k < list.length; k++) {
      final st = list[(i + k) % list.length];
      if (!_done(s, st.id)) return st;
    }
    return null;
  }

  void _saveAndNext(ProtoStore s) {
    final text = _comment.text.trim();
    if (text != (s.markBook.rubricComment(_studentId, widget.subject, widget.termId) ?? '')) {
      if (!needOnline(context)) return;
      s.markBook.setRubricComment(_studentId, widget.subject, widget.termId, text);
      s.commit();
    }
    final next = _next(s);
    if (next == null) {
      final list = s.studentsIn(widget.sectionId);
      final marked = list.where((x) => _done(s, x.id)).length;
      Navigator.pop(context);
      toast(
        context,
        marked == list.length
            ? 'Everyone in ${s.section(widget.sectionId).label} is marked.'
            : 'Saved. $marked of ${list.length} marked: ${firstName(s.student(_studentId).name)} still needs a level for each criterion.',
      );
      return;
    }
    setState(() {
      _studentId = next.id;
      _comment.text = s.markBook.rubricComment(next.id, widget.subject, widget.termId) ?? '';
    });
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final st = s.student(_studentId);
    final students = s.studentsIn(widget.sectionId);
    final marked = students.where((x) => _done(s, x.id)).length;
    final next = _next(s);
    final mq = MediaQuery.of(context);
    return SafeArea(
      key: const ValueKey('rubric-sheet'),
      child: ConstrainedBox(
        constraints: BoxConstraints(maxHeight: (mq.size.height - mq.padding.top) * .9),
        child: Padding(
          padding: EdgeInsets.only(bottom: mq.viewInsets.bottom),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Flexible(
                child: SingleChildScrollView(
                  padding: const EdgeInsets.fromLTRB(20, 0, 20, 8),
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      Row(
                        children: [
                          Avatar(st.name, size: 40),
                          const SizedBox(width: 12),
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(st.name, style: display(AppType.lg)),
                                Muted('${widget.subject} · ${s.term(widget.termId).label} · ${s.rubric.name}', size: AppType.xs),
                              ],
                            ),
                          ),
                        ],
                      ),
                      const SizedBox(height: 12),
                      Row(
                        children: [
                          Expanded(
                            child: ClipRRect(
                              borderRadius: BorderRadius.circular(AppRadius.full),
                              child: LinearProgressIndicator(value: students.isEmpty ? 0 : marked / students.length, minHeight: 6, backgroundColor: AppColors.surface2, color: AppColors.good),
                            ),
                          ),
                          const SizedBox(width: 10),
                          Text(
                            '$marked of ${students.length} marked',
                            key: const ValueKey('rubric-progress'),
                            style: const TextStyle(fontSize: AppType.xs, color: AppColors.muted, fontWeight: FontWeight.w600),
                          ),
                        ],
                      ),
                      for (var ci = 0; ci < s.rubric.criteria.length; ci++) ...[
                        const SizedBox(height: 14),
                        Text(s.rubric.criteria[ci], style: const TextStyle(fontWeight: FontWeight.w600)),
                        const SizedBox(height: 6),
                        Row(
                          children: [
                            for (var i = 0; i < s.rubric.levels.length; i++) ...[
                              if (i > 0) const SizedBox(width: 6),
                              Expanded(
                                child: _LevelBox(
                                  key: ValueKey('rb-level-$ci-$i'),
                                  label: s.rubric.levels[i],
                                  selected: s.markBook.level(st.id, widget.subject, widget.termId, s.rubric.criteria[ci]) == i,
                                  onTap: () {
                                    if (!needOnline(context)) return;
                                    s.markBook.setLevel(st.id, widget.subject, widget.termId, s.rubric.criteria[ci], i);
                                    s.commit();
                                  },
                                ),
                              ),
                            ],
                          ],
                        ),
                      ],
                      const SizedBox(height: 14),
                      Field(key: const ValueKey('rubric-comment'), label: 'Comment (optional)', controller: _comment, maxLines: 2, hint: 'For example: explains her thinking clearly.'),
                    ],
                  ),
                ),
              ),
              Padding(
                padding: const EdgeInsets.fromLTRB(20, 8, 20, 12),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    FilledButton.icon(
                      key: const ValueKey('rubric-save-next'),
                      onPressed: () => _saveAndNext(s),
                      icon: Icon(next == null ? Icons.check : Icons.arrow_forward),
                      label: Text(next == null ? 'Save and close' : 'Save and next'),
                    ),
                    if (next != null) ...[const SizedBox(height: 4), Center(child: Muted('Next: ${next.name}', size: AppType.xs))],
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// One rubric level to tap: a box that shares the row with the other levels.
class _LevelBox extends StatelessWidget {
  const _LevelBox({super.key, required this.label, required this.selected, required this.onTap});
  final String label;
  final bool selected;
  final VoidCallback onTap;
  @override
  Widget build(BuildContext context) => Material(
    color: selected ? AppColors.accentSoft : AppColors.bg,
    shape: RoundedRectangleBorder(
      borderRadius: BorderRadius.circular(AppRadius.sm),
      side: BorderSide(color: selected ? AppColors.accent : AppColors.line, width: selected ? 1.4 : 1),
    ),
    clipBehavior: Clip.antiAlias,
    child: InkWell(
      onTap: onTap,
      child: Container(
        constraints: const BoxConstraints(minHeight: 48),
        alignment: Alignment.center,
        padding: const EdgeInsets.symmetric(horizontal: 2),
        child: Text(
          label,
          maxLines: 1,
          overflow: TextOverflow.ellipsis,
          style: TextStyle(fontSize: AppType.xs, fontWeight: selected ? FontWeight.w700 : FontWeight.w500, color: selected ? AppColors.accent : AppColors.ink),
        ),
      ),
    ),
  );
}

/// Sending a section's results to the principal. The class facilitator sends
/// them once their own subjects are fully marked.
class _ResultsCard extends StatelessWidget {
  const _ResultsCard({required this.sectionId, required this.term});
  final String sectionId;
  final Term term;
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final sec = s.section(sectionId);
    final approval = s.resultsApprovalFor(sectionId, term.id);
    if (!s.isClassFacilitatorOf(sectionId)) {
      return Note('${s.person(sec.classFacilitatorId).name}, the class facilitator of ${sec.label}, sends its results to the principal.');
    }
    final missing = s.missingMarks(sectionId, term.id);
    final expected = s.expectedMarks(sectionId, term.id);
    final Widget status;
    if (approval != null && approval.approved) {
      status = const Pill('Approved by the principal', tone: Tone.good, icon: Icons.check);
    } else if (approval != null && approval.returnedNote == null) {
      status = Pill('Waiting for the principal since ${fmtDay(approval.at)}', tone: Tone.warn, icon: Icons.hourglass_empty);
    } else {
      status = Pill(missing == 0 ? 'Ready to send' : '$missing of $expected marks missing', tone: missing == 0 ? Tone.good : Tone.mute);
    }
    final canSend = missing == 0 && (approval == null || approval.returnedNote != null);
    return ProtoCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text('${sec.label}: ${s.reportName(term.id, sectionId)}', style: const TextStyle(fontWeight: FontWeight.w700)),
          const SizedBox(height: 6),
          status,
          if (approval?.returnedNote != null) ...[const SizedBox(height: 8), Note('Returned: ${approval!.returnedNote}', tone: Tone.warn)],
          const SizedBox(height: 6),
          const Muted('Send when every unit test and exam mark for your subjects is in. Class tests are not needed. Once approved, marks are locked and report cards go out.', size: 12),
          if (approval == null || approval.returnedNote != null) ...[
            const SizedBox(height: 10),
            SizedBox(
              width: double.infinity,
              child: FilledButton(
                key: const ValueKey('submit-results'),
                onPressed: !canSend
                    ? null
                    : () async {
                        final ok = await confirmSheet(
                          context,
                          title: 'Send ${sec.label} results?',
                          body: 'The principal reviews them. Marks are locked until they approve or return them.',
                          confirm: 'Send for approval',
                        );
                        if (!ok || !context.mounted || !needOnline(context)) return;
                        s.submitResults(sectionId, term.id);
                        toast(context, 'Sent to the principal for approval.');
                      },
                child: const Text('Send for approval'),
              ),
            ),
          ],
        ],
      ),
    );
  }
}

/// A facilitator's own test for one class and subject. As many as they like.
class NewClassTestScreen extends StatefulWidget {
  const NewClassTestScreen({super.key, required this.sectionId, required this.subject});
  final String sectionId;
  final String subject;
  @override
  State<NewClassTestScreen> createState() => _NewClassTestScreenState();
}

class _NewClassTestScreenState extends State<NewClassTestScreen> {
  final _name = TextEditingController();
  final _outOf = TextEditingController(text: '10');
  late DateTime _date = context.storeRead.today;
  String? _nameErr, _outErr;

  @override
  void dispose() {
    _name.dispose();
    _outOf.dispose();
    super.dispose();
  }

  Future<void> _pickDate() async {
    final s = context.storeRead;
    final d = await showDatePicker(context: context, initialDate: _date, firstDate: DateTime(s.today.year), lastDate: s.today.add(const Duration(days: 120)));
    if (d != null && mounted) setState(() => _date = d);
  }

  void _save() {
    final out = int.tryParse(_outOf.text.trim());
    setState(() {
      _nameErr = _name.text.trim().isEmpty ? 'Say what the test is on.' : null;
      _outErr = out == null || out < 1 || out > 100 ? 'A whole number from 1 to 100.' : null;
    });
    if (_nameErr != null || _outErr != null || !needOnline(context)) return;
    final a = context.storeRead.addClassTest(sectionId: widget.sectionId, subject: widget.subject, name: 'Class test: ${_name.text.trim()}', outOf: out!, date: _date);
    Navigator.pop(context, a);
  }

  @override
  Widget build(BuildContext context) => ProtoPage(
    title: 'New class test',
    stage: 4,
    bottom: FilledButton(key: const ValueKey('save-class-test'), onPressed: _save, child: const Text('Add and enter marks')),
    children: [
      Muted('${context.store.section(widget.sectionId).label} · ${widget.subject}'),
      Field(key: const ValueKey('ct-name'), label: 'What is the test on?', controller: _name, error: _nameErr, hint: 'Times tables'),
      Field(key: const ValueKey('ct-out-of'), label: 'Marks out of', controller: _outOf, keyboard: TextInputType.number, error: _outErr),
      const Text('Date', style: TextStyle(fontWeight: FontWeight.w600, fontSize: 14)),
      OutlinedButton.icon(onPressed: _pickDate, icon: const Icon(Icons.event_outlined), label: Text(fmtDay(_date))),
      const Note('Class tests are extra. They help you and the family follow progress and do not count toward the report card.'),
    ],
  );
}

// ---- performance -------------------------------------------------------------------

class PerformanceScreen extends StatefulWidget {
  const PerformanceScreen({super.key});
  @override
  State<PerformanceScreen> createState() => _PerformanceScreenState();
}

class _PerformanceScreenState extends State<PerformanceScreen> {
  String? _sectionId;

  String _pct(double? p) => p == null ? '-' : '${p.round()}%';

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final sections = s.myTeachingSections;
    final terms = s.approvedTerms;
    if (sections.isEmpty) return const ProtoPage(title: 'Class performance', stage: 4, children: [EmptyState('You have no classes this year')]);
    _sectionId ??= sections.first.id;
    final last = terms.lastOrNull;

    return ProtoPage(
      title: 'Class performance',
      stage: 4,
      children: [
        Muted('Averages from approved terms: ${terms.map((t) => t.label).join(', ')}.'),
        const SectionHeader('My classes'),
        ListCard([
          for (final sec in sections)
            for (final sj in s.subjectsTaught(s.meId!, sec.id))
              Builder(
                builder: (_) {
                  final avgs = [for (final t in terms) s.subjectAverage(sec.id, sj, t.id)];
                  final known = avgs.whereType<double>().toList();
                  final change = known.length >= 2 ? known.last - known[known.length - 2] : null;
                  return RowTile(
                    title: '${sec.label} · $sj',
                    subtitle: known.isEmpty ? 'No marks yet' : [for (var i = 0; i < terms.length; i++) '${terms[i].label}: ${_pct(avgs[i])}'].join('  '),
                    trailing: change == null
                        ? null
                        : Pill('${change >= 0 ? '+' : ''}${change.round()}', tone: change >= 0 ? Tone.good : Tone.bad, icon: change >= 0 ? Icons.trending_up : Icons.trending_down),
                    onTap: () => setState(() => _sectionId = sec.id),
                  );
                },
              ),
        ]),
        SectionHeader('Falling behind', subtitle: last == null ? null : 'Below 50% in ${last.label}, or down 10 points or more'),
        Picker<String>(key: ValueKey('pf-sec-$_sectionId'), label: 'Class', value: _sectionId, items: {for (final x in sections) x.id: x.label}, onChanged: (v) => setState(() => _sectionId = v)),
        Builder(
          builder: (_) {
            final list = s.fallingBehind(_sectionId!);
            if (list.isEmpty) return const Note('No one is falling behind in your subjects here.', tone: Tone.good, icon: Icons.check_circle_outline);
            return ListCard([
              for (final r in list)
                RowTile(
                  title: r.student.name,
                  subtitle: '${r.subject}: ${_pct(r.now)}${r.before != null ? ', was ${_pct(r.before)}' : ''}',
                  trailing: Pill(r.now < 50 ? 'Below 50%' : 'Dropping', tone: r.now < 50 ? Tone.bad : Tone.warn),
                  onTap: () => showStudentSheet(context, r.student),
                ),
            ]);
          },
        ),
      ],
    );
  }
}
