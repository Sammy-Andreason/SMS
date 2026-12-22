import 'package:flutter/material.dart';

import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/widgets.dart';
import '../discipline/discipline_screens.dart' show DisciplineScreen, FacilitatorDisciplineScreen, disciplineStage;
import '../facilitator/attendance_tab.dart' show AttendanceTab;
import '../facilitator/diary_tab.dart' show DiaryTab, DiaryView;
import '../facilitator/facilitator_store.dart';
import '../facilitator/marks_tab.dart' show MarksTab;
import '../facilitator/today_tab.dart' show TodayTab;
import '../librarian/books_tab.dart' show BooksTab;
import '../librarian/library_data.dart';
import '../librarian/overdue_tab.dart' show OverdueTab;
import '../librarian/scan_tab.dart' show ScanTab;
import '../parent/admissions_screens.dart' show AdmissionsScreen;
import '../parent/family_store.dart';
import '../parent/family_widgets.dart';
import '../parent/fees_screens.dart' show feesTab;
import '../parent/guardian_screens.dart' show GuardiansScreen;
import '../parent/more_screens.dart' show AttendanceScreen, LibraryScreen, ProgramsScreen, TimetableScreen, libraryList, timetableView;
import '../parent/parent_home.dart' show ParentHomeTab;
import '../parent/results_screens.dart' show resultsList;
import '../parent/work_screens.dart' show diarySection, workList;
import '../principal/approvals_tab.dart' show ApprovalsTab;
import '../principal/reports_tab.dart' show ReportsTab;
import '../principal/today_tab.dart' show PrincipalTodayTab;
import '../staff/appraisal_tab.dart' show MyAppraisalTab;
import '../staff/attendance_tab.dart' show MyAttendanceTab;
import '../staff/leave_tab.dart' show MyLeaveTab;
import '../staff/my_library_screen.dart' show MyLibraryScreen;
import '../staff/payslips_tab.dart' show MyPayslipsTab;
import '../student/student_home.dart' show ForSelf, StudentHomeTab, notLinkedYet;

/// One Home button and the screen it opens. A [body] is a list shown under
/// the section's own app bar. With [page], [build] returns a whole page (a
/// [ProtoPage]) that takes the section's title, and the child pill when
/// [perChild].
class SectionDef {
  const SectionDef(this.label, this.icon, this.stage, this.build, {this.page = false, this.perChild = false, this.badge});
  final String label;
  final IconData icon;
  final int stage;
  final WidgetBuilder build;
  final bool page;
  final bool perChild;

  /// The count on the button, or 0. The same counts the old tabs showed.
  final int Function(ProtoStore s)? badge;
}

SectionDef sectionDef(HomeSection x) => switch (x) {
  HomeSection.parentOverview => SectionDef('Overview', Icons.dashboard_outlined, 2, (_) => const ParentHomeTab()),
  HomeSection.parentFees => SectionDef('Fees', Icons.account_balance_wallet_outlined, 2, (_) => const ForPickedChild(builder: feesTab), badge: _feesOverdue),
  HomeSection.parentWork => SectionDef('Class diary', Icons.menu_book_outlined, 3, (_) => ForPickedChild(builder: (c, st) => [...diarySection(c, st), ...workList(c, st)]), badge: _parentWork),
  HomeSection.parentResults => SectionDef(
    'Results',
    Icons.insights_outlined,
    4,
    (_) => const ForPickedChild(builder: resultsList),
    badge: (s) => s.myChildren.fold(0, (n, k) => n + s.newReportCards(k.id)),
  ),
  HomeSection.parentAttendance => _child('Attendance', Icons.fact_check_outlined, 2, (k) => AttendanceScreen(studentId: k.id)),
  HomeSection.parentTimetable => _child('Timetable', Icons.calendar_view_week_outlined, 3, (k) => TimetableScreen(sectionId: k.sectionId)),
  HomeSection.parentLibrary => _child('Library books', Icons.local_library_outlined, 5, (k) => LibraryScreen(studentId: k.id)),
  HomeSection.parentPrograms => _child('Enrichment', Icons.palette_outlined, 5, (k) => ProgramsScreen(studentId: k.id)),
  HomeSection.parentGuardians => _child('Parents and guardians', Icons.family_restroom_outlined, 2, (k) => GuardiansScreen(studentId: k.id)),
  HomeSection.parentDiscipline => _child('Discipline', Icons.gavel_outlined, disciplineStage, (k) => DisciplineScreen(studentId: k.id)),
  HomeSection.parentAdmissions => SectionDef('Admissions', Icons.how_to_reg_outlined, 5, (_) => const AdmissionsScreen(), page: true),
  HomeSection.studentToday => SectionDef('Today', Icons.today_outlined, 2, (_) => const StudentHomeTab()),
  HomeSection.studentWork => SectionDef(
    'Class diary',
    Icons.menu_book_outlined,
    3,
    (_) => ForSelf(builder: (c, st) => [...workList(c, st), ...diarySection(c, st)]),
    badge: (s) => s.meAsStudent == null ? 0 : s.workDueOrLate(s.meAsStudent!.id).length,
  ),
  HomeSection.studentTimetable => SectionDef('Timetable', Icons.calendar_view_week_outlined, 3, (_) => ForSelf(builder: (c, st) => timetableView(c, st.sectionId))),
  HomeSection.studentResults => SectionDef(
    'Results',
    Icons.insights_outlined,
    4,
    (_) => const ForSelf(builder: resultsList),
    badge: (s) => s.meAsStudent == null ? 0 : s.newReportCards(s.meAsStudent!.id),
  ),
  HomeSection.studentLibrary => SectionDef('Library books', Icons.local_library_outlined, 5, (_) => ForSelf(builder: (c, st) => libraryList(c, st.id))),
  HomeSection.studentDiscipline => SectionDef('Discipline', Icons.gavel_outlined, disciplineStage, (c) {
    final me = c.store.meAsStudent;
    return me == null ? const ProtoPage(title: 'Discipline', stage: disciplineStage, children: [notLinkedYet]) : DisciplineScreen(studentId: me.id);
  }, page: true),
  HomeSection.facilitatorToday => SectionDef('Today', Icons.today_outlined, 2, (_) => const TodayTab()),
  HomeSection.facilitatorAttendance => SectionDef(
    'Attendance',
    Icons.fact_check_outlined,
    2,
    (_) => const AttendanceTab(),
    badge: (s) => s.myClassSections.where((x) => s.rollCall(x.id, s.todayKey) == null).length,
  ),
  HomeSection.facilitatorDiary => SectionDef('Class diary', Icons.menu_book_outlined, 3, (_) => const DiaryTab(), badge: _toMark),
  HomeSection.facilitatorWork => SectionDef('Class diary', Icons.menu_book_outlined, 3, (_) => const DiaryTab(start: DiaryView.homework), badge: _toMark),
  HomeSection.facilitatorMarks => SectionDef('Marks', Icons.grading_outlined, 4, (_) => const MarksTab()),
  HomeSection.facilitatorDiscipline => SectionDef('Discipline', Icons.gavel_outlined, disciplineStage, (_) => const FacilitatorDisciplineScreen(), page: true),
  HomeSection.principalToday => SectionDef('Today', Icons.today_outlined, 2, (_) => const PrincipalTodayTab()),
  HomeSection.principalApprovals => SectionDef('Approvals', Icons.task_alt_outlined, 2, (_) => const ApprovalsTab(), badge: (s) => s.pendingApprovalsCount(s.schoolId!)),
  HomeSection.principalReports => SectionDef('Reports', Icons.bar_chart_outlined, 2, (_) => const ReportsTab()),
  HomeSection.librarianScan => SectionDef('Scan', Icons.qr_code_scanner_outlined, 5, (_) => const ScanTab()),
  HomeSection.librarianOverdue => SectionDef('Overdue', Icons.schedule_outlined, 5, (_) => const OverdueTab(), badge: (s) => s.overdueHere().where((l) => l.remindedAt == null).length),
  HomeSection.librarianBooks => SectionDef('Books', Icons.menu_book_outlined, 5, (_) => const BooksTab()),
  HomeSection.staffCheckIn => SectionDef('Check in', Icons.how_to_reg_outlined, 2, (_) => const MyAttendanceTab()),
  HomeSection.staffLeave => SectionDef('Leave', Icons.event_busy_outlined, 2, (_) => const MyLeaveTab()),
  HomeSection.staffPayslips => SectionDef('Payslips', Icons.receipt_long_outlined, 6, (_) => const MyPayslipsTab()),
  HomeSection.staffAppraisal => SectionDef('Appraisal', Icons.star_outline, 5, (_) => const MyAppraisalTab()),
  HomeSection.staffLibrary => SectionDef('My library books', Icons.local_library_outlined, 5, (_) => const MyLibraryScreen(), page: true),
};

/// A page about the picked child, rebuilt from scratch when the pick changes.
SectionDef _child(String label, IconData icon, int stage, Widget Function(Student child) page) => SectionDef(
  label,
  icon,
  stage,
  (c) {
    final k = pickedChild(c.store);
    if (k == null) return ProtoPage(title: label, stage: stage, children: const [noChildrenYet]);
    return KeyedSubtree(key: ValueKey('page-${k.id}'), child: page(k));
  },
  page: true,
  perChild: true,
);

int _toMark(ProtoStore s) => s.myAssignments.fold(0, (a, w) => a + s.toMarkCount(w));

/// The Home button a section sits under. Homework is a view of the class
/// diary, not a button of its own; notices still open it directly.
HomeSection homeButtonOf(HomeSection x) => x == HomeSection.facilitatorWork ? HomeSection.facilitatorDiary : x;

int _feesOverdue(ProtoStore s) => s.myChildren.where((k) => s.overdueBy(k.id) > 0).length;

int _parentWork(ProtoStore s) => s.myChildren.fold(0, (n, k) => n + s.workDueOrLate(k.id).length + s.unsignedDiaryDays(k.id).length);

/// Home's groups, in this order, each under its own heading.
const _groupOrder = [Role.principal, Role.facilitator, Role.librarian, Role.parent, Role.student, Role.staff];

String groupHeading(ProtoStore s, Role r, String personId) => switch (r) {
  Role.principal => 'School',
  Role.facilitator => 'My classes',
  Role.librarian => 'Library',
  Role.parent => s.childrenOf(personId, s.schoolId).length == 1 ? 'My child' : 'My children',
  Role.student => 'My school day',
  Role.staff => 'Me',
};

/// The Home buttons of [personId] at the current school, grouped by role.
List<(Role, List<HomeSection>)> homeGroups(ProtoStore s, String personId) {
  final roles = s.rolesAt(personId, s.schoolId!);
  return [
    for (final r in _groupOrder)
      if (roles.contains(r)) (r, HomeSection.values.where((x) => x.role == r && homeButtonOf(x) == x).toList()),
  ];
}

/// The section's app bar title. Where two groups on the person's Home share
/// a label (a facilitator who is also a parent has two "Class diary"), the title
/// says which: the child, or the facilitator's classes.
String sectionTitle(ProtoStore s, HomeSection x) {
  final label = sectionDef(x).label;
  final twin = homeGroups(s, s.meId!).expand((g) => g.$2).any((y) => y != homeButtonOf(x) && sectionDef(y).label == label);
  if (!twin) return label;
  return switch (x.role) {
    Role.parent => '$label: ${pickedChild(s)?.name ?? 'my children'}',
    // One or two classes are named; more would not fit the app bar.
    Role.facilitator => '$label: ${s.myTeachingSections.isEmpty || s.myTeachingSections.length > 2 ? 'my classes' : s.myTeachingSections.map((c) => c.label).join(', ')}',
    _ => '$label: ${x.role.label}',
  };
}

/// Opens [x] on top of the current screen, as a Home button does. With
/// [childId], that child is picked first.
Future<void> openSection(BuildContext context, HomeSection x, {String? childId}) {
  if (childId != null) pickChild(context.storeRead, childId);
  return push(context, SectionScreen(x));
}

/// A Home section as a full screen with a back button and its stage badge.
class SectionScreen extends StatelessWidget {
  const SectionScreen(this.section, {super.key});
  final HomeSection section;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    // Signed out (or the sample data reset) under this screen: it is about to close.
    if (s.meId == null || s.schoolId == null) return const SizedBox.shrink();
    final d = sectionDef(section);
    final title = sectionTitle(s, section);
    final Widget screen = d.page
        ? SectionFrame(
            title: title,
            header: d.perChild && pickedChild(s) != null ? const ChildSwitcher() : null,
            child: Builder(builder: d.build),
          )
        : Scaffold(
            appBar: AppBar(title: Text(title), actions: [StageTag(d.stage), const SizedBox(width: 12)]),
            body: Column(
              children: [
                const OfflineBanner(),
                Expanded(child: Builder(builder: d.build)),
              ],
            ),
          );
    return KeyedSubtree(key: ValueKey('section-${section.name}'), child: screen);
  }
}
