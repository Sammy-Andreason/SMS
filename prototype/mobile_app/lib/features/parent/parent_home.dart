import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import '../discipline/discipline_screens.dart';
import '../shell/sections.dart';
import 'admissions_screens.dart';
import 'family_store.dart';
import 'family_widgets.dart';
import 'guardian_screens.dart';
import 'more_screens.dart';
import 'results_screens.dart';
import 'work_screens.dart';

Tone markTone(Mark? m) => switch (m) {
  null => Tone.mute,
  Mark.present => Tone.good,
  Mark.absent => Tone.bad,
  Mark.leave => Tone.warn,
};

/// Today's attendance pills for a child: the mark, and when they left early.
List<Widget> todayPills(ProtoStore s, Student st) {
  final m = s.dayMark(st.id, s.todayKey);
  final left = s.rollMark(st.id, s.todayKey)?.leftAtPeriod;
  return [Pill(markLabel(m), tone: markTone(m)), if (left != null) Pill('Left after period $left', tone: Tone.info)];
}

/// Overview: each child with today's attendance, and what needs the parent.
class ParentHomeTab extends StatelessWidget {
  const ParentHomeTab({super.key});

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final kids = s.myChildren;
    final todos = _todos(context);
    return TabBody(
      children: [
        if (kids.isEmpty) noChildrenYet,
        for (final k in kids) _ChildCard(student: k),
        if (kids.isNotEmpty) ...[
          SectionHeader('Needs your attention', subtitle: todos.isEmpty ? null : plural(todos.length, 'thing')),
          if (todos.isEmpty) const Note('All done. Nothing needs you right now.', tone: Tone.good, icon: Icons.check_circle_outline) else ...todos,
          if (!s.diaryReleased(s.todayKey)) Muted('Today\'s class diary arrives at ${fmtTime(s.releaseTime(s.today))}.', size: 12),
        ],
      ],
    );
  }

  List<Widget> _todos(BuildContext context) {
    final s = context.store;
    final out = <Widget>[];
    for (final k in s.myChildren) {
      final name = firstName(k.name);
      final unsigned = s.unsignedDiaryDays(k.id);
      if (unsigned.isNotEmpty) {
        out.add(
          _Todo(
            icon: Icons.edit_note_outlined,
            tone: Tone.warn,
            title: 'Diary not signed: ${k.name}',
            body: unsigned.map((d) => fmtDay(parseDayKey(d))).join(', '),
            onTap: () => push(context, DiaryDayScreen(studentId: k.id, day: unsigned.first)),
          ),
        );
      }
      final unread = s.disciplineFor(k.id).where((d) => d.acknowledgedAt == null).toList();
      if (unread.isNotEmpty) {
        out.add(
          _Todo(
            icon: Icons.gavel_outlined,
            tone: unread.any((d) => d.severity == Severity.serious) ? Tone.bad : Tone.warn,
            title: 'Discipline note: ${k.name}',
            body: '${unread.first.category}, ${fmtDay(unread.first.date)}. Please read it.',
            onTap: () => push(context, DisciplineDetailScreen(recordId: unread.first.id)),
          ),
        );
      }
      final overdue = s.overdueBy(k.id);
      if (overdue > 0) {
        final items = s.feesFor(k.id).where((f) => f.owed > 0 && f.due.isBefore(s.today)).map((f) => f.label).join(', ');
        out.add(
          _Todo(
            icon: Icons.account_balance_wallet_outlined,
            tone: Tone.bad,
            title: 'Fees overdue: ${nu(overdue)}',
            body: '${k.name} · $items',
            onTap: () => openSection(context, HomeSection.parentFees, childId: k.id),
          ),
        );
      }
      for (final a in s.workDueOrLate(k.id)) {
        final late = s.isOverdueWork(a, s.submission(a.id, k.id));
        out.add(
          _Todo(
            icon: Icons.menu_book_outlined,
            tone: late ? Tone.bad : Tone.warn,
            title: late ? 'Late work: ${a.title}' : 'Due today: ${a.title}',
            body: '$name · ${a.subject} · ${a.handIn.label.toLowerCase()}${late ? ', was due ${fmtDay(a.due)}' : ''}',
            onTap: () => push(context, AssignmentScreen(assignmentId: a.id, studentId: k.id)),
          ),
        );
      }
      final books = s.overdueLoansOf(k.id);
      if (books.isNotEmpty) {
        out.add(
          _Todo(
            icon: Icons.local_library_outlined,
            tone: Tone.warn,
            title: 'Library book overdue',
            body: '$name · ${books.map(s.bookTitle).join(', ')}',
            onTap: () => push(context, LibraryScreen(studentId: k.id)),
          ),
        );
      }
    }
    for (final a in s.myApplications.where((a) => a.status == AppStatus.documentsMissing)) {
      final missing = a.docs.entries.where((e) => !e.value).map((e) => e.key.toLowerCase()).join(', ');
      out.add(
        _Todo(
          icon: Icons.how_to_reg_outlined,
          tone: Tone.warn,
          title: 'Admission: documents missing',
          body: '${a.childName} · add $missing',
          onTap: () => push(context, ApplicationScreen(appId: a.id)),
        ),
      );
    }
    return out;
  }
}

class _Todo extends StatelessWidget {
  const _Todo({required this.icon, required this.tone, required this.title, required this.body, required this.onTap});
  final IconData icon;
  final Tone tone;
  final String title;
  final String body;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) => ProtoCard(
    accent: tone.fg,
    onTap: onTap,
    child: Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Container(
          width: 34,
          height: 34,
          decoration: BoxDecoration(color: tone.bg, shape: BoxShape.circle),
          child: Icon(icon, size: 18, color: tone.fg),
        ),
        const SizedBox(width: 12),
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(title, style: const TextStyle(fontWeight: FontWeight.w700)),
              Muted(body, maxLines: 2),
            ],
          ),
        ),
        const Icon(Icons.chevron_right, color: AppColors.muted),
      ],
    ),
  );
}

class _ChildCard extends StatelessWidget {
  const _ChildCard({required this.student});
  final Student student;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final st = student;
    final sec = s.sectionOf(st);
    final classFac = s.personOrNull(sec.classFacilitatorId)?.name;
    return ProtoCard(
      onTap: () => push(context, ChildScreen(studentId: st.id)),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Avatar(st.name, size: 42),
              const SizedBox(width: 12),
              Expanded(
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [CardTitle(st.name), Muted('Class ${sec.label}${classFac == null ? '' : ' · $classFac'}', maxLines: 1)]),
              ),
              const Icon(Icons.chevron_right, color: AppColors.muted),
            ],
          ),
          const SizedBox(height: 10),
          PillWrap(todayPills(s, st)),
        ],
      ),
    );
  }
}

/// Everything about one child on one page.
class ChildScreen extends StatelessWidget {
  const ChildScreen({super.key, required this.studentId});
  final String studentId;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final st = s.student(studentId);
    final sec = s.sectionOf(st);
    final classFac = s.personOrNull(sec.classFacilitatorId)?.name ?? 'Not set';
    final monthStart = DateTime(s.today.year, s.today.month);
    final m = s.attendanceSummary(st.id, monthStart, s.today);
    final terms = s.resultTerms(st.id);
    final lastPct = terms.isEmpty ? null : s.termPercent(st.id, terms.last.id);
    final todo = s.familyAssignmentsFor(st.sectionId).where((a) => !s.isHandedIn(s.submission(a.id, st.id)) && !s.isMarked(s.submission(a.id, st.id)) && a.handIn != HandIn.inClass).length;

    void open(HomeSection x) => openSection(context, x, childId: st.id);

    return ProtoPage(
      title: st.name,
      stage: 2,
      children: [
        Row(
          children: [
            Avatar(st.name, size: 56),
            const SizedBox(width: 14),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(st.name, style: display(18)),
                  Muted('Class ${sec.label} · ${st.admNo}'),
                ],
              ),
            ),
          ],
        ),
        PillWrap(todayPills(s, st)),
        ProtoCard(child: Column(children: [KV('School', s.schoolById(st.schoolId).name), KV('Class facilitator', classFac), KV('Date of birth', fmtDate(st.dob))])),
        StatRow([
          StatTile(
            value: m.days == 0 ? '-' : '${(m.present / m.days * 100).round()}%',
            label: 'Present in ${monthShort(s.today.month)}',
            onTap: () => push(context, AttendanceScreen(studentId: st.id)),
          ),
          StatTile(value: nu(s.owedBy(st.id), symbol: false), label: 'Nu. owed', tone: s.overdueBy(st.id) > 0 ? Tone.bad : null, onTap: () => open(HomeSection.parentFees)),
        ]),
        ListCard([
          RowTile(
            leading: const Icon(Icons.menu_book_outlined, color: AppColors.accent),
            title: 'Class diary and homework',
            subtitle: todo == 0 ? 'Nothing to hand in' : '$todo to do',
            onTap: () => open(HomeSection.parentWork),
          ),
          RowTile(
            leading: const Icon(Icons.insights_outlined, color: AppColors.accent),
            title: 'Results',
            subtitle: lastPct == null ? 'No results yet' : '${terms.last.label}: ${lastPct.round()}%, grade ${ProtoStore.grade(lastPct)}',
            onTap: () => open(HomeSection.parentResults),
          ),
          RowTile(
            leading: const Icon(Icons.fact_check_outlined, color: AppColors.accent),
            title: 'Attendance',
            onTap: () => push(context, AttendanceScreen(studentId: st.id)),
          ),
          RowTile(
            leading: const Icon(Icons.calendar_view_week_outlined, color: AppColors.accent),
            title: 'Timetable',
            onTap: () => push(context, TimetableScreen(sectionId: st.sectionId)),
          ),
          RowTile(
            leading: const Icon(Icons.local_library_outlined, color: AppColors.accent),
            title: 'Library books',
            subtitle: plural(s.loansOf(st.id).length, 'book'),
            onTap: () => push(context, LibraryScreen(studentId: st.id)),
          ),
          RowTile(
            leading: const Icon(Icons.palette_outlined, color: AppColors.accent),
            title: 'Enrichment programs',
            onTap: () => push(context, ProgramsScreen(studentId: st.id)),
          ),
          RowTile(
            key: const ValueKey('parents-guardians'),
            leading: const Icon(Icons.family_restroom_outlined, color: AppColors.accent),
            title: 'Parents and guardians',
            subtitle: s.waitingGuardianRequest(st.id) != null ? 'Waiting for the school to add a parent' : '${plural(st.guardianIds.length, 'parent')} on the record',
            onTap: () => push(context, GuardiansScreen(studentId: st.id)),
          ),
        ]),
        if (terms.isNotEmpty)
          OutlinedButton.icon(
            onPressed: () => push(context, ProgressScreen(studentId: st.id)),
            icon: const Icon(Icons.trending_up),
            label: const Text('Progress over time'),
          ),
      ],
    );
  }
}
