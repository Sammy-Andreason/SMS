import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';

/// Queries and actions the parent and student screens need on top of the core
/// store. Actions change data and then call [ProtoStore.commit].
extension FamilyStore on ProtoStore {
  /// The signed-in parent's children at the current school.
  List<Student> get myChildren => meId == null ? const [] : childrenOf(meId!, schoolId);

  /// The signed-in student's own record at the current school, if any.
  Student? get meAsStudent => meId == null || schoolId == null ? null : studentSelf(meId!, schoolId!);

  // ---- diary ----------------------------------------------------------------
  /// Diary days a family can see: released, up to today, newest first.
  List<String> releasedDiaryDays(String studentId) {
    final st = student(studentId);
    return diaryDays(st.sectionId).where((d) => d.compareTo(todayKey) <= 0 && diaryReleased(d) && diaryFor(studentId, d).isNotEmpty).toList();
  }

  /// Released diary days nobody has signed yet, newest first.
  List<String> unsignedDiaryDays(String studentId) => releasedDiaryDays(studentId).where((d) => signature(studentId, d) == null).toList();

  // ---- work -------------------------------------------------------------------
  bool isMarked(Submission s) => s.markedAt != null;
  bool isHandedIn(Submission s) => s.status != SubStatus.notYet;

  /// Work still to hand in that is due today or already late.
  List<Assignment> workDueOrLate(String studentId) {
    final st = student(studentId);
    final endOfToday = today.add(const Duration(days: 1));
    return familyAssignmentsFor(st.sectionId).where((a) {
      if (a.handIn == HandIn.inClass) return false;
      final s = submission(a.id, studentId);
      return !isHandedIn(s) && !isMarked(s) && a.due.isBefore(endOfToday);
    }).toList();
  }

  bool isOverdueWork(Assignment a, Submission s) => !isHandedIn(s) && !isMarked(s) && a.handIn != HandIn.inClass && now.isAfter(a.due);

  /// A child's work in three views. Done is handed in, ticked, brought to
  /// school or marked. Overdue is still to hand in after the due time.
  /// Upcoming is the rest, including work checked in class not marked yet.
  /// Every piece of work is in exactly one view.
  ({List<Assignment> upcoming, List<Assignment> overdue, List<Assignment> done}) workViews(String studentId) {
    final st = student(studentId);
    final up = <Assignment>[], late = <Assignment>[], done = <Assignment>[];
    for (final a in familyAssignmentsFor(st.sectionId)) {
      final s = submission(a.id, studentId);
      if (isMarked(s) || isHandedIn(s)) {
        done.add(a);
      } else if (isOverdueWork(a, s)) {
        late.add(a);
      } else {
        up.add(a);
      }
    }
    done.sort((a, b) => b.due.compareTo(a.due));
    return (upcoming: up, overdue: late, done: done);
  }

  // ---- what needs a parent, per child ------------------------------------------------
  /// Overdue fees, work due today or late, diary days to sign, new report
  /// cards, and unread notices about this child.
  ({int fees, int work, int diary, int reports, int unread}) attentionFor(String studentId) => (
    fees: feesFor(studentId).where((f) => f.owed > 0 && f.due.isBefore(today)).length,
    work: workDueOrLate(studentId).length,
    diary: unsignedDiaryDays(studentId).length,
    reports: newReportCards(studentId),
    unread: myNotifications().where((n) => !n.read && n.studentId == studentId).length,
  );

  int attentionCount(String studentId) {
    final a = attentionFor(studentId);
    return a.fees + a.work + a.diary + a.reports + a.unread;
  }

  // ---- fees --------------------------------------------------------------------
  int paidBy(String studentId) => feesFor(studentId).fold(0, (a, f) => a + f.paid);
  List<Receipt> receiptsFor(String studentId) => receipts.where((r) => r.studentId == studentId).toList()..sort((a, b) => b.date.compareTo(a.date));

  // ---- library -------------------------------------------------------------------
  List<Loan> overdueLoansOf(String studentId) => loansOf(studentId).where((l) => l.due.isBefore(today)).toList();
  String bookTitle(Loan l) => bookByAccession(l.accession)?.title ?? 'Book ${l.accession}';

  // ---- attendance -------------------------------------------------------------------
  /// The first day the section had a roll call this year (the term start, as
  /// far as the prototype knows: terms carry no dates).
  DateTime termStartFor(String sectionId) {
    final days = rollCalls.where((r) => r.sectionId == sectionId).map((r) => r.day).toList()..sort();
    return days.isEmpty ? today : parseDayKey(days.first);
  }

  // ---- leave asked by parents ------------------------------------------------------------
  /// A child's leave requests, newest first.
  List<ChildLeave> childLeavesFor(String studentId) => childLeaves.where((l) => l.studentId == studentId).toList()..sort((a, b) => b.at.compareTo(a.at));

  /// Asks the class facilitator for leave. Today or later; the note is
  /// needed for "Other". Returns an error, or null when sent.
  String? askChildLeave({required String studentId, required DateTime from, required DateTime to, required ChildLeaveReason reason, String? note}) {
    if (!online) return 'You are offline. Asking for leave needs a connection.';
    var f = dateOnly(from), t = dateOnly(to);
    if (f.isBefore(today)) return 'Leave can start today or later.';
    if (t.isBefore(f)) return 'The last day is before the first day.';
    // Leave is for school days: a weekend at either end is left out.
    while (f.weekday > 5 && !f.isAfter(t)) {
      f = f.add(const Duration(days: 1));
    }
    while (t.weekday > 5 && !t.isBefore(f)) {
      t = t.subtract(const Duration(days: 1));
    }
    if (t.isBefore(f)) return 'Those days are a weekend. Pick at least one school day.';
    final n = note?.trim() ?? '';
    if (reason == ChildLeaveReason.other && n.isEmpty) return 'Say why in the note.';
    final st = student(studentId);
    final clash = childLeaves.where((l) => l.studentId == studentId && l.status != ChildLeaveStatus.declined && !l.from.isAfter(t) && !l.to.isBefore(f)).firstOrNull;
    if (clash != null) return 'You already asked leave for ${fmtRange(clash.from, clash.to)}.';
    final l = ChildLeave(id: newId('cl'), studentId: studentId, byId: meId!, from: f, to: t, reason: reason, note: n.isEmpty ? null : n, at: now);
    childLeaves.add(l);
    final sec = section(st.sectionId);
    // The class facilitator answers; while they are on leave, whoever stands in.
    final who = rollCallTaker(sec.id);
    final asFacilitator = rolesAt(who, st.schoolId).contains(Role.facilitator);
    notify(
      [who],
      schoolId: st.schoolId,
      title: 'Leave asked for ${st.name}',
      body: '${me.name} asks leave for ${st.name} (${sec.label}), ${fmtRange(f, t)}. ${l.why}.',
      kind: 'leave',
      target: asFacilitator ? const NotifTarget(HomeSection.facilitatorAttendance) : const NotifTarget(HomeSection.principalToday),
      studentId: st.id,
    );
    commit();
    return null;
  }

  // ---- parents on the record -----------------------------------------------------------
  /// Father, mother or guardian: what the record says, guardian if unknown.
  Relation relationOf(Student st, String personId) => st.relations[personId] ?? Relation.guardian;

  /// Places still free on a child's record, leaving out one already asked for.
  List<Relation> freeRelations(String studentId) {
    final st = student(studentId);
    final used = {for (final id in st.guardianIds) relationOf(st, id), ?waitingGuardianRequest(studentId)?.relation};
    return Relation.values.where((r) => !used.contains(r)).toList();
  }

  GuardianRequest? waitingGuardianRequest(String studentId) => guardianRequests.where((r) => r.studentId == studentId && r.status == GuardianRequestStatus.waiting).lastOrNull;

  /// Asks the school office to add a parent. Returns an error, or null when sent.
  String? askAddGuardian({required String studentId, required Relation relation, required String name, required String phone, required String email}) {
    if (!online) return 'You are offline. This needs a connection.';
    final st = student(studentId);
    if (waitingGuardianRequest(studentId) != null) return 'You already asked. Wait for the school to answer.';
    if (!freeRelations(studentId).contains(relation)) return '${st.name} already has a ${relation.label.toLowerCase()} on the record.';
    if (name.trim().isEmpty) return 'Enter their name.';
    if (!isBhutanMobile(phone)) return 'Enter a Bhutanese mobile number: 8 digits starting 16, 17 or 77.';
    if (!isEmail(email)) return 'Enter their email. Sign-in codes are sent by email only.';
    // A student's own login is never a parent.
    if ([findByContact(email), findByContact(phone)].any((p) => p != null && isStudentLogin(p.id))) return 'That email or phone cannot be used for a parent. Enter the parent\'s own.';
    final known = findByContact(email) ?? findByContact(phone);
    if (known != null && st.guardianIds.contains(known.id)) return '${known.name} is already linked to ${st.name}.';
    guardianRequests.add(
      GuardianRequest(id: newId('gr'), studentId: studentId, byId: meId!, relation: relation, name: name.trim(), phone: normaliseContact(phone), email: normaliseContact(email), at: now),
    );
    commit();
    return null;
  }

  // ---- results ------------------------------------------------------------------------
  /// Terms whose results this family can see and that have marks.
  List<Term> resultTerms(String studentId) {
    final st = student(studentId);
    return termsOut(st.sectionId).where((t) => termPercent(studentId, t.id) != null).toList();
  }

  /// Terms whose results for this section are waiting for the principal.
  List<Term> withheldTerms(String studentId) {
    final st = student(studentId);
    return terms.where((t) => !resultsOut(st.sectionId, t.id) && resultsApprovals.any((r) => r.sectionId == st.sectionId && r.termId == t.id && !r.approved)).toList();
  }

  /// Not opened yet by the signed-in person. Opened is kept per person.
  bool reportCardIsNew(String studentId, String termId) => !reportCardsOpened.contains('$meId|$studentId|$termId');

  int newReportCards(String studentId) => resultTerms(studentId).where((t) => reportCardIsNew(studentId, t.id)).length;

  void openReportCard(String studentId, String termId) {
    if (reportCardsOpened.add('$meId|$studentId|$termId')) commit();
  }

  // ---- programs -------------------------------------------------------------------------
  List<Program> programsOf(String studentId) => programs.where((p) => p.enrolledIds.contains(studentId)).toList();

  /// Programs open to the child's class that the child is not already in.
  List<Program> programsOpenTo(String studentId) {
    final st = student(studentId);
    final cls = section(st.sectionId).cls;
    return programs.where((p) => p.schoolId == st.schoolId && p.classes.contains(cls) && !p.enrolledIds.contains(studentId)).toList();
  }

  bool isFull(Program p) => p.enrolledIds.length >= p.places;

  ProgramRequest? openRequest(String programId, String studentId) =>
      programRequests.where((r) => r.programId == programId && r.studentId == studentId && (r.status == RequestStatus.pending || r.status == RequestStatus.waitlisted)).lastOrNull;

  /// Asks the office for a place. Returns an error, or null when sent.
  String? requestProgramPlace(String programId, String studentId) {
    if (!online) return 'You are offline. Asking for a place needs a connection.';
    if (openRequest(programId, studentId) != null) return 'You already asked for a place. The office will reply soon.';
    final p = programs.firstWhere((x) => x.id == programId);
    if (p.enrolledIds.contains(studentId)) return '${firstName(student(studentId).name)} is already in ${p.name}.';
    programRequests.add(ProgramRequest(id: newId('pq'), programId: programId, studentId: studentId, byId: meId!, at: now));
    commit();
    return null;
  }

  // ---- admissions ---------------------------------------------------------------------------
  List<Application> get myApplications => applications.where((a) => a.parentId == meId && a.schoolId == schoolId).toList()..sort((a, b) => b.at.compareTo(a.at));

  Application application(String id) => applications.firstWhere((a) => a.id == id);

  static List<String> docsNeededFor(String cls) => ['Birth certificate', 'Passport size photo', 'Immunisation card', if (cls != 'ELC' && cls != 'PP') 'Previous report card'];

  /// Uploads a missing document. When nothing is missing any more, the
  /// application goes back to the office.
  void uploadAdmissionDoc(String appId, String doc) {
    final a = application(appId);
    a.docs[doc] = true;
    a.history.add('${fmtDay(now)}: $doc uploaded');
    if (a.status == AppStatus.documentsMissing && a.docs.values.every((v) => v)) {
      a.status = AppStatus.submitted;
      a.history.add('${fmtDay(now)}: All documents in. Waiting for the office.');
    }
    commit();
  }

  Application submitApplication({required String childName, required DateTime dob, required String gender, required String cls, required Map<String, bool> docs, String? previousSchool}) {
    final a = Application(
      id: newId('ap'),
      schoolId: schoolId!,
      parentId: meId!,
      childName: childName.trim(),
      dob: dob,
      gender: gender,
      cls: cls,
      docs: {...docs},
      at: now,
      previousSchool: (previousSchool?.trim().isEmpty ?? true) ? null : previousSchool!.trim(),
    )..history.add('${fmtDay(now)}: Submitted');
    applications.add(a);
    commit();
    return a;
  }
}

/// Which child the parent is looking at. Kept outside widget State (sections are
/// rebuilt on every switch) and tied to the store instance.
final _picked = Expando<String>('pickedChild');

Student? pickedChild(ProtoStore s) {
  final kids = s.myChildren;
  if (kids.isEmpty) return null;
  final id = _picked[s];
  return kids.where((k) => k.id == id).firstOrNull ?? kids.first;
}

void pickChild(ProtoStore s, String id) {
  _picked[s] = id;
  s.commit();
}

/// "Due today, 20:00", "Due tomorrow, 09:00", "Due Thu 11 Mar".
String dueLabel(ProtoStore s, DateTime due) {
  final d = dateOnly(due);
  if (d == s.today) return 'Due today, ${fmtTime(due)}';
  if (d == s.today.add(const Duration(days: 1))) return 'Due tomorrow, ${fmtTime(due)}';
  return 'Due ${fmtDay(due)}';
}

String markLabel(Mark? m) => switch (m) {
  null => 'Roll call not taken yet',
  Mark.present => 'Present today',
  Mark.absent => 'Absent today',
  Mark.leave => 'On leave today',
};
