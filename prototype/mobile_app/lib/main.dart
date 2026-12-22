import 'package:flutter/material.dart';

import 'core/models.dart';
import 'core/store.dart';
import 'core/theme.dart';
import 'core/widgets.dart';
import 'core/sample_data.dart';
import 'features/auth/prototype_controls.dart';
import 'features/auth/sign_in_screen.dart';
import 'features/discipline/discipline_screens.dart';
import 'features/facilitator/facilitator_store.dart';
import 'features/facilitator/marks_tab.dart';
import 'features/parent/child_leave_screens.dart';
import 'features/parent/family_store.dart';
import 'features/parent/family_widgets.dart';
import 'features/parent/work_screens.dart';
import 'features/shell/home_shell.dart';

/// For screenshots: `--dart-define=AS=p-pema --dart-define=SECTION=parentFees`
/// opens the app already signed in, with that Home section open (the names
/// are [HomeSection]'s). `CLOCK=09:40` sets the prototype clock (today stays
/// Mon 8 Mar 2027). `OPEN=<name>` opens one of [screenshotOpens], signed in as
/// its person unless `AS` is given.
void main() {
  final store = ProtoStore();
  const open = String.fromEnvironment('OPEN');
  final preset = screenshotOpens.where((o) => o.open == open).firstOrNull;
  const clock = String.fromEnvironment('CLOCK');
  if (clock.isNotEmpty) setClock(store, clock);
  const as = String.fromEnvironment('AS');
  if (as.isNotEmpty) {
    store.signIn(as);
    const section = String.fromEnvironment('SECTION');
    if (section.isNotEmpty) store.goSection(HomeSection.values.byName(section));
  }
  if (preset != null) prepareScreenshot(store, preset, signIn: as.isEmpty);
  runApp(PrototypeApp(store: store));
  if (open.isNotEmpty) {
    Future.delayed(const Duration(seconds: 2), () => openForScreenshot(store, open));
  }
}

void setClock(ProtoStore s, String hhmm) {
  final hm = hhmm.split(':').map(int.parse).toList();
  s.setNow(DateTime(s.now.year, s.now.month, s.now.day, hm[0], hm[1]));
}

/// A screen to open for a screenshot: who is signed in (none for the
/// sign-in screens), the Home section under it (none for Home itself), and at
/// what time.
typedef ScreenshotOpen = ({String open, String? as, HomeSection? section, String? clock});

/// Every `OPEN=` value. The README lists them.
const screenshotOpens = <ScreenshotOpen>[
  (open: 'diary', as: pPema, section: HomeSection.parentWork, clock: null), // a diary day for Karma Yeshi
  (open: 'discipline', as: pPema, section: HomeSection.parentDiscipline, clock: null), // Karma Yeshi's discipline record
  (open: 'inbox', as: pPema, section: null, clock: null), // the Notifications tab
  (open: 'settings', as: pKarma, section: null, clock: null), // the Settings tab
  (open: 'children', as: pPema, section: HomeSection.parentFees, clock: null), // the child sheet
  (open: 'receipt', as: pTandin, section: HomeSection.studentWork, clock: null), // Tandin hands in her poster
  (open: 'rubric', as: pKarma, section: HomeSection.facilitatorMarks, clock: null), // the first class's rubric sheet
  (open: 'no-email', as: null, section: null, clock: null), // Kinley's phone: no email on file
  (open: 'controls-office', as: null, section: null, clock: null), // controls: applications and programs
  (open: 'controls-guardian', as: null, section: null, clock: null), // controls: Pema's request with Kinley's phone
  (open: 'library', as: pKarma, section: HomeSection.staffLibrary, clock: null), // My library books
  (open: 'ask-leave', as: pPema, section: HomeSection.parentAttendance, clock: null), // Ask for leave for Karma Yeshi
  (open: 'leave-asked', as: pKarma, section: HomeSection.facilitatorAttendance, clock: null), // Leave asked by parents in III A's roll call
  (open: 'guardians', as: pPema, section: HomeSection.parentGuardians, clock: null), // Tashi's parents and guardians
  (open: 'cover-diary', as: pRinzin, section: HomeSection.facilitatorDiary, clock: null), // Rinzin's Diary with his cover line
  (open: 'timeline', as: pRinzin, section: HomeSection.facilitatorToday, clock: '09:40'), // P1 taken, P2 to take
];

/// Signs in as the preset's person and sets up the data the screen shows.
void prepareScreenshot(ProtoStore s, ScreenshotOpen o, {bool signIn = true}) {
  if (signIn && o.clock != null) setClock(s, o.clock!);
  switch (o.open) {
    case 'controls-office' || 'controls-guardian':
      s.signIn(pPema);
      s.askAddGuardian(studentId: 'st-tashi', relation: Relation.guardian, name: 'Kinley Wangchuk', phone: '77302245', email: 'kinley.w@gmail.com');
      s.signOut();
    case 'leave-asked':
      s.signIn(pPema);
      s.askChildLeave(studentId: 'st-karmay', from: s.today, to: s.today, reason: ChildLeaveReason.sick, note: 'Fever since last night');
    case 'cover-diary':
      s.signIn(pRinzin);
      final first = s.timetableForFacilitator(pRinzin, s.today).first;
      s.addDiaryEntry(
        sectionId: first.sectionId,
        subject: FacilitatorStore.plainSubject(first.subject),
        kind: DiaryKind.homework,
        text: 'Read page 12 of the Dzongkha reader aloud.',
        period: first.period,
      );
    case 'timeline':
      s.signIn(pRinzin);
      final p1 = s.timetableForFacilitator(pRinzin, s.today).firstWhere((t) => t.period == 1);
      s.savePeriod(sectionId: p1.sectionId, period: 1, subject: FacilitatorStore.plainSubject(p1.subject), absentIds: {s.studentsIn(p1.sectionId).first.id}, leftIds: const {});
  }
  if (!signIn) return;
  if (o.as == null) {
    s.signOut();
    return;
  }
  s.signIn(o.as!);
  if (o.open == 'guardians') pickChild(s, 'st-tashi'); // Tashi's parents and guardians
  if (o.section != null) s.goSection(o.section!);
}

/// Opens the screen named by `OPEN=` on top of what is showing.
void openForScreenshot(ProtoStore s, String open) {
  final nav = _navKey.currentState!;
  final ctx = nav.overlay!.context;
  void page(Widget p) => nav.push(ProtoRoute(ctx, builder: (_) => p));
  switch (open) {
    case 'diary':
      page(const DiaryDayScreen(studentId: 'st-karmay', day: '2027-03-05'));
    case 'discipline':
      page(const DisciplineScreen(studentId: 'st-karmay'));
    case 'inbox':
      s.goShellTab(ShellTab.notifications);
    case 'settings':
      s.goShellTab(ShellTab.settings);
    case 'children':
      showChildSheet(ctx);
    case 'receipt':
      final me = s.meAsStudent!;
      s.handIn('a-water', me.id, status: SubStatus.submitted, photos: 2, files: const ['poster_notes.pdf']);
      page(AssignmentScreen(assignmentId: 'a-water', studentId: me.id));
      Future.delayed(const Duration(milliseconds: 600), () {
        if (nav.mounted) showHandedInReceipt(nav.overlay!.context, 'a-water', me.id);
      });
    case 'rubric':
      final sec = s.myTeachingSections.first;
      final subject = s.subjectsTaught(s.meId!, sec.id).first;
      final term = s.currentTerm.id;
      final kids = s.studentsIn(sec.id);
      // Two students already marked, so the progress line has something to show.
      for (final st in kids.take(2)) {
        for (final c in s.rubric.criteria) {
          s.markBook.setLevel(st.id, subject, term, c, 2);
        }
      }
      s.commit();
      showRubricSheet(ctx, sectionId: sec.id, subject: subject, termId: term, studentId: kids[2].id);
    case 'no-email':
      page(const NoEmailScreen(identifier: '77302245'));
    case 'controls-office':
      openPrototypeControls(ctx);
      _scrollSheetTo(const ValueKey('controls-admissions'));
    case 'controls-guardian':
      openPrototypeControls(ctx);
      _scrollSheetTo(ValueKey('office-guardian-${s.guardianRequests.last.id}'));
    case 'ask-leave':
      page(const AskLeaveScreen(studentId: 'st-karmay'));
  }
}

/// Scrolls the open sheet until the widget with [key] is built, then brings
/// it to the top. The sheet's list builds lazily, so it steps down first.
Future<void> _scrollSheetTo(Key key, [int tries = 40]) async {
  await Future<void>.delayed(const Duration(milliseconds: 500));
  for (var i = 0; i < tries; i++) {
    final ctx = _navKey.currentState?.overlay?.context;
    if (ctx == null) return;
    Element? found;
    ScrollableState? list;
    void visit(Element e) {
      if (found != null) return;
      if (e.widget.key == key) {
        found = e;
        return;
      }
      if (e is StatefulElement && e.state is ScrollableState && (e.state as ScrollableState).axisDirection == AxisDirection.down) list = e.state as ScrollableState;
      e.visitChildren(visit);
    }

    (ctx as Element).visitChildren(visit);
    if (found != null) {
      await Scrollable.ensureVisible(found!, duration: const Duration(milliseconds: 200));
      return;
    }
    final pos = list?.position;
    if (pos == null || pos.pixels >= pos.maxScrollExtent) return;
    pos.jumpTo((pos.pixels + 300).clamp(0, pos.maxScrollExtent));
    await Future<void>.delayed(const Duration(milliseconds: 100));
  }
}

final _navKey = GlobalKey<NavigatorState>();

class PrototypeApp extends StatelessWidget {
  const PrototypeApp({super.key, required this.store});
  final ProtoStore store;

  @override
  Widget build(BuildContext context) => StoreScope(
    store: store,
    child: MaterialApp(navigatorKey: _navKey, title: 'Nazhoen Pelri', debugShowCheckedModeBanner: false, theme: buildTheme(), themeMode: ThemeMode.light, home: const _Root()),
  );
}

class _Root extends StatelessWidget {
  const _Root();
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    if (s.meId == null || s.schoolId == null) return const SignInScreen();
    return const HomeShell();
  }
}
