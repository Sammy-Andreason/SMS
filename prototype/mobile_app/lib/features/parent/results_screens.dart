import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import 'family_store.dart';
import 'family_widgets.dart';

Tone gradeTone(double pct) => pct >= 80 ? Tone.good : (pct >= 60 ? Tone.accent : (pct >= 50 ? Tone.warn : Tone.bad));

/// The term shown on the Results section, per student. Kept outside State: sections
/// are rebuilt on every switch.
final _pickedTerm = Expando<Map<String, String>>('pickedTerm');

/// Unit tests and class tests marked so far in a term whose report card is not
/// out yet. Exam marks wait for the principal.
List<Widget> _testsSoFar(ProtoStore s, Student st) {
  final rows = <(Assessment, String, int)>[];
  for (final t in s.terms.where((t) => t.open && !s.resultsOut(st.sectionId, t.id))) {
    for (final sj in s.subjectsFor(st.sectionId)) {
      for (final a in [...s.assessmentsFor(t.id).where((a) => a.kind == AssessmentKind.unitTest), ...s.classTestsFor(st.sectionId, sj, t.id)]) {
        final m = s.markBook.mark(st.id, sj, a.id);
        if (m != null) rows.add((a, sj, m));
      }
    }
  }
  if (rows.isEmpty) return const [];
  return [
    const SectionHeader('Tests this term', subtitle: 'Marked so far'),
    ListCard([
      for (final (a, sj, m) in rows)
        RowTile(
          title: s.assessmentName(a, st.sectionId),
          subtitle: '$sj${a.date == null ? '' : ' · ${fmtDay(a.date!)}'}',
          trailing: Pill('$m out of ${a.outOf}', tone: gradeTone(m / a.outOf * 100)),
        ),
    ]),
  ];
}

/// Results for one student: the term's subjects, links to the report card and
/// progress, and a note for terms not out yet.
List<Widget> resultsList(BuildContext context, Student st) {
  final s = context.store;
  final self = s.meAsStudent?.id == st.id;
  final name = self ? 'Your' : '${firstName(st.name)}\'s';
  final terms = s.resultTerms(st.id);
  final withheld = s.withheldTerms(st.id);
  final isElc = s.sectionOf(st).cls == 'ELC';

  final waiting = [for (final t in withheld) Note('${t.label} results are not out yet. They appear here once the principal approves them.', icon: Icons.hourglass_top)];
  final later = Muted('The ${s.examShortName(s.currentTerm.id, st.sectionId).toLowerCase()} report card comes out after the exam, once the principal approves it.', size: 12);

  if (isElc) {
    return [
      EmptyState(
        'ELC has no marks or grades',
        message: '$name class facilitator shares how ${self ? 'you are' : 'your child is'} growing in the class diary and at parent meetings.',
        icon: Icons.emoji_nature_outlined,
      ),
    ];
  }
  if (terms.isEmpty) {
    return [...waiting, ..._testsSoFar(s, st), const EmptyState('No report cards yet', message: 'Report cards appear here once the school publishes them.', icon: Icons.insights_outlined), later];
  }

  final map = _pickedTerm[s] ??= {};
  final term = terms.where((t) => t.id == map[st.id]).firstOrNull ?? terms.last;
  final subjects = s.subjectsFor(st.sectionId).where((sj) => s.subjectPercent(st.id, sj, term.id) != null).toList();
  final pct = s.termPercent(st.id, term.id)!;
  final remark = s.markBook.remarks['${st.id}|${term.id}'];
  final classFac = s.personOrNull(s.sectionOf(st).classFacilitatorId)?.name ?? 'Class facilitator';

  return [
    ...waiting,
    ..._testsSoFar(s, st),
    if (terms.length > 1)
      SizedBox(
        height: 40,
        child: ListView(
          scrollDirection: Axis.horizontal,
          children: [
            for (final t in terms.reversed)
              Padding(
                padding: const EdgeInsets.only(right: 8),
                child: ChoiceChip(
                  label: Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Text(t.label),
                      if (s.reportCardIsNew(st.id, t.id)) ...[
                        const SizedBox(width: 6),
                        Container(
                          width: 8,
                          height: 8,
                          decoration: const BoxDecoration(color: AppColors.bad, shape: BoxShape.circle),
                        ),
                      ],
                    ],
                  ),
                  selected: t.id == term.id,
                  showCheckmark: false,
                  onSelected: (_) {
                    map[st.id] = t.id;
                    context.storeRead.commit();
                  },
                ),
              ),
          ],
        ),
      ),
    StatRow([StatTile(value: '${pct.round()}%', label: 'Overall, ${term.label}', tone: gradeTone(pct)), StatTile(value: ProtoStore.grade(pct), label: 'Grade')]),
    Row(
      children: [
        Expanded(
          child: FilledButton.icon(
            key: const Key('open-report-card'),
            onPressed: () => push(context, ReportCardScreen(studentId: st.id, termId: term.id)),
            icon: const Icon(Icons.description_outlined),
            label: const Text('Report card'),
          ),
        ),
        const SizedBox(width: 8),
        Expanded(
          child: OutlinedButton.icon(
            onPressed: () => push(context, ProgressScreen(studentId: st.id)),
            icon: const Icon(Icons.trending_up),
            label: const Text('Progress'),
          ),
        ),
      ],
    ),
    SectionHeader('Report cards', subtitle: plural(terms.length, 'term')),
    ListCard([
      for (final t in terms.reversed)
        RowTile(
          key: ValueKey('report-card-${t.id}'),
          leading: const Icon(Icons.description_outlined, color: AppColors.accent),
          title: s.reportName(t.id, st.sectionId),
          subtitle: '${s.termPercent(st.id, t.id)!.round()}%, grade ${ProtoStore.grade(s.termPercent(st.id, t.id)!)}',
          trailing: s.reportCardIsNew(st.id, t.id) ? const Pill('New', tone: Tone.accent) : const Icon(Icons.chevron_right, color: AppColors.muted),
          onTap: () => push(context, ReportCardScreen(studentId: st.id, termId: t.id)),
        ),
    ]),
    SectionHeader('Subjects', subtitle: 'Tap a subject for marks and learning skills'),
    ListCard([
      for (final sj in subjects)
        Builder(
          builder: (c) {
            final p = s.subjectPercent(st.id, sj, term.id)!;
            return RowTile(
              title: sj,
              subtitle: '${p.round()}%',
              trailing: Pill(ProtoStore.grade(p), tone: gradeTone(p)),
              onTap: () => push(context, SubjectResultScreen(studentId: st.id, termId: term.id, subject: sj)),
            );
          },
        ),
    ]),
    if (remark != null)
      ProtoCard(
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [Eyebrow('Remark · $classFac'), const SizedBox(height: 4), Text(remark)]),
      ),
    later,
  ];
}

/// One subject in one term: each assessment and the rubric levels.
class SubjectResultScreen extends StatelessWidget {
  const SubjectResultScreen({super.key, required this.studentId, required this.termId, required this.subject});
  final String studentId;
  final String termId;
  final String subject;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final st = s.student(studentId);
    final t = s.term(termId);
    final pct = s.subjectPercent(studentId, subject, termId);
    return ProtoPage(
      title: subject,
      stage: 4,
      children: [
        Muted('${st.name} · ${t.label}'),
        if (pct != null) StatRow([StatTile(value: '${pct.round()}%', label: 'Subject total', tone: gradeTone(pct)), StatTile(value: ProtoStore.grade(pct), label: 'Grade')]),
        const SectionHeader('Marks'),
        ProtoCard(
          child: Column(
            children: [
              for (final a in s.assessmentsFor(termId))
                KV(s.assessmentName(a, st.sectionId), s.markBook.mark(studentId, subject, a.id) == null ? 'Not marked' : '${s.markBook.mark(studentId, subject, a.id)} out of ${a.outOf}'),
            ],
          ),
        ),
        if (s.classTestsFor(st.sectionId, subject, termId).where((a) => s.markBook.mark(studentId, subject, a.id) != null).toList() case final tests when tests.isNotEmpty) ...[
          const SectionHeader('Class tests', subtitle: 'Not counted in the subject total'),
          ProtoCard(child: Column(children: [for (final a in tests) KV(a.name, '${s.markBook.mark(studentId, subject, a.id)} out of ${a.outOf}')])),
        ],
        SectionHeader(s.rubric.name),
        RubricCard(studentId: studentId, subject: subject, termId: termId),
      ],
    );
  }
}

/// Rubric levels per criterion, as filled dots.
class RubricCard extends StatelessWidget {
  const RubricCard({super.key, required this.studentId, required this.subject, required this.termId});
  final String studentId;
  final String subject;
  final String termId;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final r = s.rubric;
    return ProtoCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          for (final c in r.criteria)
            Builder(
              builder: (_) {
                final lvl = s.markBook.level(studentId, subject, termId, c);
                return Padding(
                  padding: const EdgeInsets.symmetric(vertical: 5),
                  child: Row(
                    children: [
                      Expanded(
                        child: Text(c, style: const TextStyle(fontWeight: FontWeight.w600)),
                      ),
                      for (var i = 0; i < r.levels.length; i++)
                        Container(
                          width: 12,
                          height: 12,
                          margin: const EdgeInsets.only(left: 4),
                          decoration: BoxDecoration(
                            shape: BoxShape.circle,
                            color: lvl != null && i <= lvl ? AppColors.accent : AppColors.surface2,
                            border: Border.all(color: AppColors.line),
                          ),
                        ),
                      const SizedBox(width: 8),
                      SizedBox(
                        width: 92,
                        child: Text(
                          lvl == null ? 'Not graded' : r.levels[lvl],
                          textAlign: TextAlign.right,
                          style: const TextStyle(fontSize: 12, color: AppColors.muted),
                        ),
                      ),
                    ],
                  ),
                );
              },
            ),
          if (s.markBook.rubricComment(studentId, subject, termId) case final c?) Padding(padding: const EdgeInsets.only(top: 6), child: Text('"$c"')),
          const SizedBox(height: 4),
          Muted('Levels: ${r.levels.join(', ')}.', size: 12),
        ],
      ),
    );
  }
}

/// The printable report card, with the school's logo and header. Opening it
/// clears its New badge for the person reading.
class ReportCardScreen extends StatefulWidget {
  const ReportCardScreen({super.key, required this.studentId, required this.termId});
  final String studentId;
  final String termId;

  @override
  State<ReportCardScreen> createState() => _ReportCardScreenState();
}

class _ReportCardScreenState extends State<ReportCardScreen> {
  String get studentId => widget.studentId;
  String get termId => widget.termId;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) context.storeRead.openReportCard(studentId, termId);
    });
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final st = s.student(studentId);
    final sec = s.sectionOf(st);
    final school = s.schoolById(st.schoolId);
    final t = s.term(termId);
    final subjects = s.subjectsFor(st.sectionId).where((sj) => s.subjectPercent(st.id, sj, termId) != null).toList();
    final pct = s.termPercent(st.id, termId);
    final remark = s.markBook.remarks['${st.id}|$termId'];
    final classFac = s.personOrNull(sec.classFacilitatorId)?.name ?? 'Class facilitator';
    final principal = s.principalAt(st.schoolId)?.name ?? 'Principal';
    final assess = s.assessmentsFor(termId);
    const head = TextStyle(fontSize: 12, fontWeight: FontWeight.w700, color: AppColors.muted);
    const cell = TextStyle(fontSize: 14, fontFeatures: [FontFeature.tabularFigures()]);

    return ProtoPage(
      title: 'Report card',
      stage: 4,
      actions: [IconButton(tooltip: 'Save as PDF', onPressed: () => toast(context, 'Saved to your phone as a PDF.'), icon: const Icon(Icons.download_outlined))],
      padding: const EdgeInsets.fromLTRB(12, 8, 12, 32),
      children: [
        Container(
          decoration: BoxDecoration(
            color: Colors.white,
            border: Border.all(color: AppColors.ink, width: 1.2),
          ),
          padding: const EdgeInsets.all(14),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Row(
                children: [
                  SchoolLogo(size: 52, asset: school.logoAsset),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(school.name, style: display(18)),
                        Muted(school.place, size: 12),
                      ],
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 10),
              Container(height: 3, color: AppColors.brand),
              const SizedBox(height: 10),
              Text(s.reportName(t.id, sec.id), textAlign: TextAlign.center, style: display(16)),
              const SizedBox(height: 10),
              KV('Student', st.name, bold: true),
              KV('Class', sec.label),
              KV('Admission number', st.admNo),
              KV('Class facilitator', classFac),
              const SizedBox(height: 10),
              Table(
                columnWidths: const {0: FlexColumnWidth(2.4), 1: FlexColumnWidth(1), 2: FlexColumnWidth(1), 3: FlexColumnWidth(1), 4: FlexColumnWidth(.9)},
                border: const TableBorder(
                  horizontalInside: BorderSide(color: AppColors.line),
                  top: BorderSide(color: AppColors.ink),
                  bottom: BorderSide(color: AppColors.ink),
                ),
                children: [
                  TableRow(
                    children: [
                      const _Cell('Subject', style: head),
                      _Cell(assess.isNotEmpty ? 'Unit test\n/${assess.first.outOf}' : 'Unit test', style: head, right: true),
                      _Cell(assess.length > 1 ? '${s.examShortName(termId, sec.id)}\n/${assess[1].outOf}' : 'Exam', style: head, right: true),
                      const _Cell('%', style: head, right: true),
                      const _Cell('Grade', style: head, right: true),
                    ],
                  ),
                  for (final sj in subjects)
                    TableRow(
                      children: [
                        _Cell(sj, style: cell),
                        _Cell(assess.isEmpty ? '' : '${s.markBook.mark(st.id, sj, assess.first.id) ?? '-'}', style: cell, right: true),
                        _Cell(assess.length < 2 ? '' : '${s.markBook.mark(st.id, sj, assess[1].id) ?? '-'}', style: cell, right: true),
                        _Cell('${s.subjectPercent(st.id, sj, termId)!.round()}', style: cell, right: true),
                        _Cell(ProtoStore.grade(s.subjectPercent(st.id, sj, termId)!), style: cell.copyWith(fontWeight: FontWeight.w700), right: true),
                      ],
                    ),
                ],
              ),
              const SizedBox(height: 8),
              if (pct != null) KV('Overall', '${pct.toStringAsFixed(1)}%, grade ${ProtoStore.grade(pct)}', bold: true),
              const SizedBox(height: 10),
              Text(s.rubric.name, style: const TextStyle(fontWeight: FontWeight.w700)),
              const SizedBox(height: 4),
              for (final c in s.rubric.criteria) KV(c, _commonLevel(s, st.id, subjects, termId, c)),
              if (remark != null) ...[const SizedBox(height: 10), const Text('Class facilitator\'s remark', style: TextStyle(fontWeight: FontWeight.w700)), const SizedBox(height: 2), Text(remark)],
              const SizedBox(height: 18),
              Row(
                children: [
                  Expanded(
                    child: _Sign(name: classFac, role: 'Class facilitator'),
                  ),
                  const SizedBox(width: 12),
                  Expanded(
                    child: _Sign(name: principal, role: 'Principal'),
                  ),
                ],
              ),
            ],
          ),
        ),
        const Muted('Approved by the principal. Marks are locked.', size: 12),
      ],
    );
  }

  /// The level reached most often across subjects for a criterion.
  static String _commonLevel(ProtoStore s, String studentId, List<String> subjects, String termId, String criterion) {
    final counts = <int, int>{};
    for (final sj in subjects) {
      final l = s.markBook.level(studentId, sj, termId, criterion);
      if (l != null) counts[l] = (counts[l] ?? 0) + 1;
    }
    if (counts.isEmpty) return 'Not graded';
    final best = counts.entries.reduce((a, b) => b.value > a.value || (b.value == a.value && b.key > a.key) ? b : a);
    return s.rubric.levels[best.key];
  }
}

class _Cell extends StatelessWidget {
  const _Cell(this.text, {required this.style, this.right = false});
  final String text;
  final TextStyle style;
  final bool right;
  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 6, horizontal: 2),
    child: Text(text, style: style, textAlign: right ? TextAlign.right : TextAlign.left, maxLines: 2, overflow: TextOverflow.ellipsis),
  );
}

class _Sign extends StatelessWidget {
  const _Sign({required this.name, required this.role});
  final String name;
  final String role;
  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.start,
    children: [
      Container(height: 1, color: AppColors.ink),
      const SizedBox(height: 4),
      Text(
        name,
        maxLines: 1,
        overflow: TextOverflow.ellipsis,
        style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600),
      ),
      Muted(role, size: 12),
    ],
  );
}

/// Term percentages per subject across terms, as simple bars.
class ProgressScreen extends StatelessWidget {
  const ProgressScreen({super.key, required this.studentId});
  final String studentId;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final st = s.student(studentId);
    final terms = s.resultTerms(studentId);
    final subjects = s.subjectsFor(st.sectionId).where((sj) => terms.any((t) => s.subjectPercent(studentId, sj, t.id) != null)).toList();
    return ProtoPage(
      title: 'Progress over time',
      stage: 4,
      children: [
        Muted('${st.name} · each bar is one term'),
        if (terms.isEmpty)
          const EmptyState('No results yet to compare', icon: Icons.trending_up)
        else ...[
          ProtoCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const CardTitle('Overall'),
                const SizedBox(height: 6),
                for (final t in terms) _Bar(label: t.label, pct: s.termPercent(studentId, t.id)),
                if (terms.length > 1) ...[const SizedBox(height: 4), _Trend(first: s.termPercent(studentId, terms.first.id), last: s.termPercent(studentId, terms.last.id))],
              ],
            ),
          ),
          for (final sj in subjects)
            ProtoCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  CardTitle(sj),
                  const SizedBox(height: 6),
                  for (final t in terms) _Bar(label: t.label, pct: s.subjectPercent(studentId, sj, t.id)),
                  if (terms.length > 1) ...[const SizedBox(height: 4), _Trend(first: s.subjectPercent(studentId, sj, terms.first.id), last: s.subjectPercent(studentId, sj, terms.last.id))],
                ],
              ),
            ),
        ],
      ],
    );
  }
}

class _Bar extends StatelessWidget {
  const _Bar({required this.label, required this.pct});
  final String label;
  final double? pct;
  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 3),
    child: Row(
      children: [
        SizedBox(
          width: 92,
          child: Text(
            label,
            style: const TextStyle(fontSize: 12, color: AppColors.muted),
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
          ),
        ),
        Expanded(
          child: LayoutBuilder(
            builder: (c, box) => Stack(
              children: [
                Container(
                  height: 14,
                  decoration: BoxDecoration(color: AppColors.surface2, borderRadius: BorderRadius.circular(AppRadius.full)),
                ),
                Container(
                  height: 14,
                  width: box.maxWidth * ((pct ?? 0) / 100).clamp(0, 1),
                  decoration: BoxDecoration(color: pct == null ? AppColors.line : gradeTone(pct!).fg, borderRadius: BorderRadius.circular(AppRadius.full)),
                ),
              ],
            ),
          ),
        ),
        SizedBox(
          width: 44,
          child: Text(
            pct == null ? '-' : '${pct!.round()}%',
            textAlign: TextAlign.right,
            style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600),
          ),
        ),
      ],
    ),
  );
}

class _Trend extends StatelessWidget {
  const _Trend({required this.first, required this.last});
  final double? first;
  final double? last;
  @override
  Widget build(BuildContext context) {
    if (first == null || last == null) return const SizedBox.shrink();
    final d = (last! - first!).round();
    final (text, tone) = d >= 3 ? ('Up $d points', Tone.good) : (d <= -3 ? ('Down ${-d} points, may need support', Tone.warn) : ('Steady', Tone.mute));
    return PillWrap([Pill(text, tone: tone, icon: d >= 3 ? Icons.trending_up : (d <= -3 ? Icons.trending_down : Icons.trending_flat))]);
  }
}
