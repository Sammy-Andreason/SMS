import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';

enum PeriodState { past, now, later }

/// Facilitator queries and actions on the shared store. Everything here is
/// scoped to the signed-in person at the selected school.
extension FacilitatorStore on ProtoStore {
  bool _here(Section s) => s.schoolId == schoolId;

  /// Sections where I am the class facilitator, at this school.
  List<Section> get myClassSections => classSectionsOf(meId!).where(_here).toList();

  /// Sections whose morning roll call I take today: my class sections, and
  /// a class I stand in for while its class facilitator is on leave.
  List<Section> get myRollCallSections => sections.where((x) => _here(x) && (x.classFacilitatorId == meId || rollCallTaker(x.id) == meId)).toList();

  /// Classes I cover a period in today, that I do not teach otherwise.
  List<Section> get myCoveredSections {
    final teach = myTeachingSections.map((x) => x.id).toSet();
    final subs = substitutions.where((x) => x.day == todayKey && x.coverId == meId && !teach.contains(x.sectionId)).toList()..sort((a, b) => a.period.compareTo(b.period));
    // In the order of the day.
    return [for (final id in subs.map((x) => x.sectionId).toSet()) section(id)].where(_here).toList();
  }

  /// The subject I cover in a class today, if I cover one there.
  String? coveredSubject(String sectionId) {
    final sub = substitutions.where((x) => x.day == todayKey && x.coverId == meId && x.sectionId == sectionId).firstOrNull;
    if (sub == null) return null;
    return timetable.firstWhere((t) => t.sectionId == sectionId && t.weekday == now.weekday && t.period == sub.period).subject;
  }

  /// Sections I teach in at this school: my class sections first, then by class.
  List<Section> get myTeachingSections {
    final all = teachingSectionsOf(meId!).where(_here).toList();
    return [...all.where((x) => x.classFacilitatorId == meId), ...all.where((x) => x.classFacilitatorId != meId)];
  }

  bool isClassFacilitatorOf(String sectionId) => section(sectionId).classFacilitatorId == meId;

  /// Subjects I may write for in a section: the ones I teach, or every subject
  /// of the class when I am its class facilitator.
  List<String> subjectsICanUse(String sectionId) {
    final mine = subjectsTaught(meId!, sectionId);
    if (!isClassFacilitatorOf(sectionId)) return mine;
    return {...mine, ...subjectsFor(sectionId)}.toList()..sort();
  }

  /// A cover period's subject reads "Mathematics (cover)"; the record wants the subject.
  static String plainSubject(String s) => s.replaceAll(' (cover)', '');

  /// Who I am covering for in a period today, if it is a cover.
  Substitution? coverFor(String sectionId, int period, DateTime day) =>
      substitutions.where((s) => s.day == dayKey(day) && s.sectionId == sectionId && s.period == period && s.coverId == meId).firstOrNull;

  /// The minute a period starts today.
  DateTime periodStart(int period, [DateTime? day]) {
    final d = day ?? now;
    final p = ProtoStore.periodTimes[period - 1].split(':').map(int.parse).toList();
    return DateTime(d.year, d.month, d.day, p[0], p[1]);
  }

  /// Periods last 45 minutes (the gaps in the bell times are breaks).
  static const periodMinutes = 45;

  DateTime periodEnd(int period, [DateTime? day]) => periodStart(period, day).add(const Duration(minutes: periodMinutes));

  /// Where a period stands against the prototype clock today.
  PeriodState periodState(int period) => now.isBefore(periodStart(period))
      ? PeriodState.later
      : now.isBefore(periodEnd(period))
      ? PeriodState.now
      : PeriodState.past;

  PeriodRecord? periodRecord(String sectionId, int period, [String? day]) => periodRecords.where((p) => p.sectionId == sectionId && p.day == (day ?? todayKey) && p.period == period).firstOrNull;

  // ---- work -------------------------------------------------------------------
  List<Assignment> get myAssignments => assignments.where((a) => a.facilitatorId == meId && section(a.sectionId).schoolId == schoolId).toList()..sort((a, b) => b.due.compareTo(a.due));

  /// One submission per student in the section (created when missing).
  List<Submission> submissionsFor(Assignment a) => [for (final st in studentsIn(a.sectionId)) submission(a.id, st.id)];

  /// Handed in and not yet looked at by the facilitator.
  bool needsMarking(Submission s) => (s.status == SubStatus.submitted || s.status == SubStatus.ticked) && s.markedAt == null;

  int toMarkCount(Assignment a) => submissionsFor(a).where(needsMarking).length;

  // ---- diary --------------------------------------------------------------------
  static const remindTitle = 'Please sign the class diary';

  /// "Remind the rest" may be sent once per section and day.
  bool remindedToday(String sectionId, String day) {
    final label = '${fmtDay(parseDayKey(day))} diary for ${section(sectionId).label}';
    return notifications.any((n) => n.title == remindTitle && n.body.contains(label) && sameDay(n.at, now));
  }

  /// Private notes are seen by their author and the class facilitator.
  bool canSeeDiaryLine(DiaryEntry e) => e.forStudentId == null || e.facilitatorId == meId || isClassFacilitatorOf(e.sectionId);

  /// What is written for one of today's periods: the public lines of each
  /// kind, joined. Lines stamped later than the prototype clock do not count.
  ({String taught, String homework, String note}) periodDiary(String sectionId, int period) {
    final lines = diaryForSection(sectionId, todayKey).where((e) => e.period == period && e.forStudentId == null);
    String of(DiaryKind k) => lines.where((e) => e.kind == k).map((e) => e.text).join('\n');
    return (taught: of(DiaryKind.classwork), homework: of(DiaryKind.homework), note: of(DiaryKind.note));
  }

  /// A period's diary is written once it says what was taught.
  bool periodDiaryWritten(String sectionId, int period) => periodDiary(sectionId, period).taught.isNotEmpty;

  /// Saves the diary for one of today's periods: what was taught, and
  /// optionally homework and a note to parents. Saving again replaces the
  /// period's lines, so a period never shows two "Taught" lines.
  void savePeriodDiary({required String sectionId, required int period, required String subject, required String taught, HomeworkDraft? homework, String note = ''}) {
    final old = periodHomework(sectionId, period);
    // Homework a family has handed in stays in the diary, even if it was cleared.
    if (old != null && homework == null && homeworkStarted(old)) homework = periodHomeworkDraft(sectionId, period);
    final assignmentId = _saveHomework(old, sectionId: sectionId, subject: subject, draft: homework);
    diary.removeWhere((e) => e.sectionId == sectionId && e.day == todayKey && e.period == period && e.forStudentId == null);
    final texts = {DiaryKind.classwork: taught.trim(), DiaryKind.homework: homework?.line ?? '', DiaryKind.note: note.trim()};
    for (final e in texts.entries.where((e) => e.value.isNotEmpty)) {
      diary.add(
        DiaryEntry(
          id: newId('d'),
          sectionId: sectionId,
          day: todayKey,
          subject: subject,
          facilitatorId: meId!,
          kind: e.key,
          text: e.value,
          at: now,
          period: period,
          assignmentId: e.key == DiaryKind.homework ? assignmentId : null,
          homework: e.key == DiaryKind.homework && assignmentId == null ? homework : null,
        ),
      );
    }
    // After the release time, the period goes out as one update.
    if (diaryReleased(todayKey)) {
      sendDiaryUpdate(sectionId, '$subject: ${taught.trim()}${homework == null ? '' : ' Homework: ${homework.title}.'}');
    }
    commit();
  }

  /// The hand-in behind a period's homework today, or null when there is none.
  Assignment? periodHomework(String sectionId, int period) {
    final id = diaryForSection(sectionId, todayKey).where((e) => e.period == period && e.assignmentId != null).firstOrNull?.assignmentId;
    return id == null ? null : assignments.where((a) => a.id == id).firstOrNull;
  }

  /// The homework written for one of today's periods, ready for the form.
  HomeworkDraft? periodHomeworkDraft(String sectionId, int period) {
    final a = periodHomework(sectionId, period);
    if (a != null) return HomeworkDraft(title: a.title, instructions: a.instructions == a.title ? '' : a.instructions, attachment: a.attachment, due: a.due, how: a.handIn, maxMark: a.maxMark);
    final e = diaryForSection(sectionId, todayKey).where((e) => e.period == period && e.kind == DiaryKind.homework && e.forStudentId == null).firstOrNull;
    return e == null ? null : e.homework ?? HomeworkDraft(title: e.text, due: nextSchoolMorning);
  }

  /// 09:00 on the next school day: when homework is normally due.
  DateTime get nextSchoolMorning {
    var d = DateTime(today.year, today.month, today.day + 1, 9);
    while (d.weekday > 5) {
      d = DateTime(d.year, d.month, d.day + 1, 9);
    }
    return d;
  }

  /// Once a family has handed in, or a mark is saved, the hand-in cannot be
  /// taken away or changed to another kind.
  bool homeworkStarted(Assignment a) => submissionsFor(a).any((x) => x.status != SubStatus.notYet || x.markedAt != null);

  /// Creates, changes or drops the hand-in behind a homework line. Returns its id.
  String? _saveHomework(Assignment? old, {required String sectionId, required String subject, HomeworkDraft? draft}) {
    final started = old != null && homeworkStarted(old);
    if (draft == null || (draft.how == null && !started)) {
      if (old == null) return null;
      assignments.remove(old);
      submissions.removeWhere((x) => x.assignmentId == old.id);
      return null;
    }
    final text = draft.instructions.isEmpty ? draft.title : draft.instructions;
    if (old != null) {
      old
        ..title = draft.title
        ..instructions = text
        ..attachment = draft.attachment
        ..due = draft.due;
      if (!started) {
        old
          ..handIn = draft.how!
          ..maxMark = draft.maxMark;
      }
      return old.id;
    }
    final a = Assignment(
      id: newId('a'),
      sectionId: sectionId,
      subject: subject,
      facilitatorId: meId!,
      title: draft.title,
      instructions: text,
      due: draft.due,
      handIn: draft.how!,
      setAt: now,
      attachment: draft.attachment,
      maxMark: draft.maxMark,
    );
    createAssignment(a, inDiary: false);
    return a.id;
  }

  // ---- class tests ----------------------------------------------------------------
  Assessment addClassTest({required String sectionId, required String subject, required String name, required int outOf, required DateTime date}) {
    final a = Assessment(id: newId('ct'), termId: currentTerm.id, kind: AssessmentKind.classTest, name: name.trim(), weight: 0, outOf: outOf, sectionId: sectionId, subject: subject, date: date);
    assessments.add(a);
    commit();
    return a;
  }

  void removeClassTest(Assessment a) {
    if (a.kind != AssessmentKind.classTest) return;
    assessments.remove(a);
    markBook.marks.removeWhere((k, _) => k.endsWith('|${a.id}'));
    commit();
  }

  // ---- discipline -----------------------------------------------------------------
  /// Notes I may see: every note on my own class, and the notes I wrote on
  /// students of other classes. Newest first.
  List<DisciplineRecord> get myDisciplineNotes =>
      discipline.where((d) => student(d.studentId).schoolId == schoolId && (d.recordedById == meId || isClassFacilitatorOf(student(d.studentId).sectionId))).toList()
        ..sort((a, b) => b.date.compareTo(a.date));

  // ---- results -------------------------------------------------------------------
  ResultsApproval? resultsApprovalFor(String sectionId, String termId) => resultsApprovals.where((r) => r.sectionId == sectionId && r.termId == termId).lastOrNull;

  /// Students still missing a mark, per assessment, for the subjects I teach in a section.
  int missingMarks(String sectionId, String termId) {
    var n = 0;
    for (final sj in subjectsTaught(meId!, sectionId)) {
      for (final a in assessmentsFor(termId)) {
        for (final st in studentsIn(sectionId)) {
          if (markBook.mark(st.id, sj, a.id) == null) n++;
        }
      }
    }
    return n;
  }

  int expectedMarks(String sectionId, String termId) => subjectsTaught(meId!, sectionId).length * assessmentsFor(termId).length * studentsIn(sectionId).length;

  void submitResults(String sectionId, String termId) {
    final sec = section(sectionId);
    resultsApprovals.add(ResultsApproval(id: newId('ra'), sectionId: sectionId, termId: termId, submittedById: meId!, at: now));
    final p = principalAt(sec.schoolId);
    if (p != null) {
      notify(
        [p.id],
        schoolId: sec.schoolId,
        title: 'Results submitted',
        body: '${sec.label} ${term(termId).label} results from ${me.name} are ready for your approval.',
        kind: 'approval',
        target: const NotifTarget(HomeSection.principalApprovals),
      );
    }
    commit();
  }

  /// Class average for a subject in a term, or null with no marks.
  double? subjectAverage(String sectionId, String subject, String termId) {
    final ps = studentsIn(sectionId).map((s) => subjectPercent(s.id, subject, termId)).whereType<double>().toList();
    return ps.isEmpty ? null : ps.reduce((a, b) => a + b) / ps.length;
  }

  /// Students below 50% in the latest approved term, or 10+ points down on the term before.
  List<({Student student, String subject, double now, double? before})> fallingBehind(String sectionId) {
    final terms = approvedTerms;
    if (terms.isEmpty) return [];
    final last = terms.last;
    final prev = terms.length > 1 ? terms[terms.length - 2] : null;
    final out = <({Student student, String subject, double now, double? before})>[];
    for (final sj in subjectsTaught(meId!, sectionId)) {
      for (final st in studentsIn(sectionId)) {
        final p = subjectPercent(st.id, sj, last.id);
        if (p == null) continue;
        final b = prev == null ? null : subjectPercent(st.id, sj, prev.id);
        if (p < 50 || (b != null && b - p >= 10)) out.add((student: st, subject: sj, now: p, before: b));
      }
    }
    out.sort((a, b) => a.now.compareTo(b.now));
    return out;
  }

  // ---- enrichment programs ----------------------------------------------------------
  List<Program> get myPrograms => programs.where((p) => p.instructorId == meId && p.schoolId == schoolId).toList();

  /// Saves a session register. Works offline, like roll call.
  void saveSession(Program p, String day, Map<String, bool> present) {
    p.sessions[day] = {...present};
    if (!online) pending.add(PendingSync(id: newId('q'), label: 'Register, ${p.name}', at: now));
    commit();
  }

  // ---- leave asked by parents ------------------------------------------------------
  /// Requests from parents in a section still waiting for an answer, soonest first.
  List<ChildLeave> leaveAskedFor(String sectionId) =>
      childLeaves.where((l) => l.status == ChildLeaveStatus.asked && student(l.studentId).sectionId == sectionId).toList()..sort((a, b) => a.from.compareTo(b.from));

  /// Accepted requests in a section that cover today or later.
  List<ChildLeave> leaveAcceptedAhead(String sectionId) =>
      childLeaves.where((l) => l.status == ChildLeaveStatus.accepted && !l.to.isBefore(today) && student(l.studentId).sectionId == sectionId).toList()..sort((a, b) => a.from.compareTo(b.from));

  /// The class facilitator answers. The family is told. An accepted request
  /// pre-marks the child On leave in a roll call not taken yet; a roll call
  /// already saved is left as it is.
  void answerChildLeave(String id, {required bool accept}) {
    final l = childLeaves.firstWhere((l) => l.id == id);
    l
      ..status = accept ? ChildLeaveStatus.accepted : ChildLeaveStatus.declined
      ..answeredById = meId
      ..answeredAt = now;
    final st = student(l.studentId);
    final word = accept ? 'accepted' : 'declined';
    notify(
      st.guardianIds,
      schoolId: st.schoolId,
      title: 'Leave $word: ${firstName(st.name)}',
      body: '${me.name} $word leave for ${st.name}, ${fmtRange(l.from, l.to)}.${accept ? '' : ' Call the school office if you need to talk about it.'}',
      kind: 'leave',
      target: const NotifTarget(HomeSection.parentAttendance),
      studentId: st.id,
    );
    if (st.loginPersonId != null) {
      notify(
        [st.loginPersonId!],
        schoolId: st.schoolId,
        title: 'Leave $word',
        body: 'Your leave for ${fmtRange(l.from, l.to)} was $word by ${me.name}.',
        kind: 'leave',
        target: const NotifTarget(HomeSection.studentToday),
        studentId: st.id,
      );
    }
    commit();
  }
}
