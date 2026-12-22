import 'package:flutter/material.dart';

import '../discipline/discipline_screens.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import '../parent/child_leave_screens.dart';
import '../parent/family_store.dart';
import '../parent/family_widgets.dart';
import '../parent/more_screens.dart';
import '../parent/work_screens.dart';
import '../shell/sections.dart';

/// The student's Today: today's mark and classes, work due, marks, books,
/// leave asked by their parents, programs and the discipline record.
class StudentHomeTab extends StatelessWidget {
  const StudentHomeTab({super.key});

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final st = s.meAsStudent;
    if (st == null) return const TabBody(children: [notLinkedYet]);
    final sec = s.sectionOf(st);
    final classes = s.today.weekday <= 5 ? s.timetableForSectionOn(sec.id, s.today.weekday) : <TimetableSlot>[];
    final soon = s.today.add(const Duration(days: 4));
    final due = s.familyAssignmentsFor(sec.id).where((a) {
      final sub = s.submission(a.id, st.id);
      return !s.isHandedIn(sub) && !s.isMarked(sub) && a.due.isBefore(soon);
    }).toList();
    final marked = s.familyAssignmentsFor(sec.id).where((a) => s.isMarked(s.submission(a.id, st.id))).toList()
      ..sort((a, b) => s.submission(b.id, st.id).markedAt!.compareTo(s.submission(a.id, st.id).markedAt!));
    final loans = s.loansOf(st.id);
    final programs = s.programsOf(st.id);
    final mark = s.dayMark(st.id, s.todayKey);

    return TabBody(
      children: [
        Muted('${fmtDate(s.now)} · Class ${sec.label}'),
        if (mark != null)
          PillWrap([Pill(mark == Mark.present ? 'Marked present today' : (mark == Mark.absent ? 'Marked absent today' : 'On leave today'), tone: mark == Mark.present ? Tone.good : Tone.warn)]),
        SectionHeader('Today\'s classes', action: 'Timetable', onAction: () => openSection(context, HomeSection.studentTimetable)),
        if (classes.isEmpty)
          const Muted('No classes today.')
        else
          ProtoCard(
            padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 8),
            child: Column(
              children: [
                for (final t in classes)
                  Padding(
                    padding: const EdgeInsets.symmetric(vertical: 4),
                    child: Row(
                      children: [
                        SizedBox(width: 48, child: Muted(ProtoStore.periodTimes[(t.period - 1).clamp(0, ProtoStore.periodTimes.length - 1)], size: 12)),
                        Expanded(
                          child: Text(t.subject, style: const TextStyle(fontWeight: FontWeight.w600)),
                        ),
                        Flexible(child: Muted(s.slotFacilitatorName(t), size: 12, maxLines: 1)),
                      ],
                    ),
                  ),
              ],
            ),
          ),
        SectionHeader('Work due', action: 'All work', onAction: () => openSection(context, HomeSection.studentWork)),
        if (due.isEmpty)
          const EmptyState('Nothing due soon', message: 'No work is due in the next few days.', icon: Icons.menu_book_outlined)
        else
          for (final a in due) AssignmentCard(assignment: a, studentId: st.id),
        if (marked.isNotEmpty) ...[
          const SectionHeader('Latest marks'),
          ListCard([
            for (final a in marked.take(3))
              Builder(
                builder: (_) {
                  final sub = s.submission(a.id, st.id);
                  return RowTile(
                    title: a.title,
                    subtitle: '${a.subject}${sub.comment == null ? '' : ' · "${sub.comment}"'}',
                    trailing: Pill(sub.mark != null && a.maxMark != null ? '${sub.mark}/${a.maxMark}' : 'Checked', tone: Tone.good),
                    onTap: () => push(context, AssignmentScreen(assignmentId: a.id, studentId: st.id)),
                  );
                },
              ),
          ]),
        ],
        SectionHeader('Library books', action: loans.isEmpty ? null : 'See all', onAction: () => openSection(context, HomeSection.studentLibrary)),
        if (loans.isEmpty)
          const Muted('No books borrowed.')
        else
          ListCard([
            for (final l in loans)
              RowTile(
                title: s.bookTitle(l),
                subtitle: l.due.isBefore(s.today) ? 'Overdue, was due ${fmtDay(l.due)}' : 'Due back ${fmtDay(l.due)}',
                trailing: l.due.isBefore(s.today) ? const Pill('Overdue', tone: Tone.bad) : null,
              ),
          ]),
        ...childLeaveList(context, st.id, title: 'Leave asked by your parents'),
        if (programs.isNotEmpty) ...[const SectionHeader('My enrichment programs'), for (final p in programs) ProgramCard(program: p, studentId: st.id)],
        ListCard([
          RowTile(
            leading: const Icon(Icons.gavel_outlined, color: AppColors.accent),
            title: 'Discipline record',
            subtitle: s.disciplineFor(st.id).isEmpty ? 'Nothing on the record' : plural(s.disciplineFor(st.id).length, 'note'),
            onTap: () => push(context, DisciplineScreen(studentId: st.id)),
          ),
        ]),
        const Muted('Your parents get the same news in their app.', size: 12),
      ],
    );
  }
}

/// Builds a section body for the signed-in student.
class ForSelf extends StatelessWidget {
  const ForSelf({super.key, required this.builder});
  final List<Widget> Function(BuildContext context, Student self) builder;

  @override
  Widget build(BuildContext context) {
    final st = context.store.meAsStudent;
    if (st == null) return const TabBody(children: [notLinkedYet]);
    return TabBody(children: builder(context, st));
  }
}

const notLinkedYet = EmptyState('Not linked yet', message: 'Your student record is not linked to this login yet. Ask the school office.');
