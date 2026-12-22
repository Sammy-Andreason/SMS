import 'package:flutter/widgets.dart';

import 'format.dart';
import 'models.dart';
import 'sample_data.dart';

/// The one shared, in-memory store. Every persona reads and changes the same
/// data, so what a facilitator does shows up when you switch to the parent.
///
/// Feature folders may add their own queries and actions as Dart extensions on
/// [ProtoStore]; an action changes fields and then calls [commit].
class ProtoStore extends ChangeNotifier {
  ProtoStore() {
    reset();
  }

  // ---- data -------------------------------------------------------------
  late List<School> schools;
  late List<Person> people;
  late List<Section> sections;
  late List<Student> students;
  late List<String> subjects;
  late List<RollCall> rollCalls;
  late List<PeriodRecord> periodRecords;
  late List<PendingSync> pending;
  late List<TimetableSlot> timetable;
  late List<Substitution> substitutions;
  late List<FeeItem> fees;
  late List<PaymentClaim> claims;
  late List<Receipt> receipts;
  late List<Assignment> assignments;
  late List<Submission> submissions;
  late List<DiaryEntry> diary;
  late List<DiarySignature> signatures;
  late List<Term> terms;
  late List<Assessment> assessments;
  late Rubric rubric;
  late MarkBook markBook;
  late List<ResultsApproval> resultsApprovals;
  late List<Book> books;
  late List<Loan> loans;
  late List<Program> programs;
  late List<ProgramRequest> programRequests;
  late List<Application> applications;
  late List<StaffDay> staffDays;
  late List<LeaveType> leaveTypes;
  late List<LeaveRequest> leaveRequests;
  late List<Payslip> payslips;
  late List<Appraisal> appraisals;
  late List<Bill> bills;
  late List<AppNotification> notifications;
  late List<DisciplineRecord> discipline;
  late List<ChildLeave> childLeaves;
  late List<GuardianRequest> guardianRequests;

  /// Report cards each person has opened: '$personId|$studentId|$termId'.
  late Set<String> reportCardsOpened;

  /// The principal's last roll-call reminder.
  RollCallReminder? rollCallReminder;

  // ---- session and prototype controls ------------------------------------
  String? meId;
  String? schoolId;
  bool online = true;

  /// The bottom tab showing: Home, Notifications or Settings.
  ShellTab shellTab = ShellTab.home;

  /// The prototype's clock. Morning by default; switch to the afternoon in the
  /// prototype controls to see the class diary go out at 15:30.
  late DateTime now;

  int _seq = 1000;
  String newId(String prefix) => '$prefix${_seq++}';

  /// Absence alerts already sent: '$studentId|$day'. Once per student per day.
  final Set<String> _absenceAlerted = {};

  /// A roll call's marks as last sent, kept while it is changed offline:
  /// '$sectionId|$day' to marks. Syncing compares against these.
  final Map<String, Map<String, Mark>> _lastSent = {};

  /// The day's diary notices, taken back when the clock is moved to before
  /// the release time.
  final Set<String> _dayDiaryNotices = {};

  void reset() {
    _dayDiaryNotices.clear();
    _absenceAlerted.clear();
    _lastSent.clear();
    seed(this);
    meId = null;
    schoolId = null;
    online = true;
    pending = [];
    shellTab = ShellTab.home;
    _opening = null;
    notifyListeners();
  }

  /// Call after changing any data.
  void commit() => notifyListeners();

  DateTime get today => dateOnly(now);
  String get todayKey => dayKey(now);

  void setAfternoon(bool afternoon) {
    setNow(DateTime(now.year, now.month, now.day, afternoon ? 16 : 8, afternoon ? 10 : 20));
  }

  /// Moves the clock. Passing the release time sends the day's class diary.
  void setNow(DateTime t) {
    now = t;
    _sendDayDiary();
    commit();
  }

  bool get isAfternoon => now.hour >= 12;

  // ---- lookups ------------------------------------------------------------
  Person person(String id) => people.firstWhere((p) => p.id == id);
  Person? personOrNull(String? id) => id == null ? null : people.where((p) => p.id == id).firstOrNull;
  Student student(String id) => students.firstWhere((s) => s.id == id);
  Section section(String id) => sections.firstWhere((s) => s.id == id);
  School schoolById(String id) => schools.firstWhere((s) => s.id == id);

  Person get me => person(meId!);
  School get school => schoolById(schoolId!);

  Section sectionOf(Student s) => section(s.sectionId);
  List<Student> studentsIn(String sectionId) => students.where((s) => s.sectionId == sectionId).toList()..sort((a, b) => a.name.compareTo(b.name));

  /// The person behind a contact, if the school has it on a record.
  Person? findByContact(String contact) {
    final c = normaliseContact(contact);
    return people.where((p) => (p.email != null && p.email!.toLowerCase() == c) || (p.phone != null && normaliseContact(p.phone!) == c)).firstOrNull;
  }

  // ---- roles ----------------------------------------------------------------
  /// A parent role exists only while a child at that school is linked; a
  /// student role only when the school gave the student a login.
  Set<Role> rolesAt(String personId, String schoolId) {
    final p = person(personId);
    final out = <Role>{...?p.roles[schoolId]};
    if (students.any((s) => s.schoolId == schoolId && s.guardianIds.contains(personId))) out.add(Role.parent);
    if (students.any((s) => s.schoolId == schoolId && s.loginPersonId == personId)) out.add(Role.student);
    return out;
  }

  List<Role> orderedRolesAt(String personId, String schoolId) {
    final r = rolesAt(personId, schoolId);
    return Role.values.where(r.contains).toList();
  }

  /// Schools the person can use. A school with no linked child and no other
  /// role is never offered.
  List<School> schoolsFor(String personId) => schools.where((s) => rolesAt(personId, s.id).isNotEmpty).toList();

  bool isStaffAt(String personId, String schoolId) => rolesAt(personId, schoolId).contains(Role.staff);

  void signIn(String personId) {
    meId = personId;
    final list = schoolsFor(personId);
    schoolId = list.isEmpty ? null : list.first.id;
    shellTab = ShellTab.home;
    _opening = null;
    commit();
  }

  void signOut() {
    meId = null;
    schoolId = null;
    _opening = null;
    commit();
  }

  void selectSchool(String id) {
    schoolId = id;
    commit();
  }

  void goShellTab(ShellTab t) {
    shellTab = t;
    commit();
  }

  NotifTarget? _opening;

  /// Asks the shell to go back to its first screen and open [target]'s
  /// section (and screen) on top. Ignored when the person does not hold the
  /// section's role here. The shell takes it with [takeOpening].
  void open(NotifTarget target) {
    if (meId == null || schoolId == null || !rolesAt(meId!, schoolId!).contains(target.role)) return;
    _opening = target;
    commit();
  }

  /// Opens [section] from the shell, as a Home button would.
  void goSection(HomeSection section) => open(NotifTarget(section));

  bool get hasOpening => _opening != null;

  NotifTarget? takeOpening() {
    final t = _opening;
    _opening = null;
    return t;
  }

  // ---- people at school -----------------------------------------------------
  List<Student> childrenOf(String personId, [String? atSchool]) =>
      students.where((s) => s.guardianIds.contains(personId) && (atSchool == null || s.schoolId == atSchool)).toList()..sort((a, b) => a.name.compareTo(b.name));

  Student? studentSelf(String personId, String atSchool) => students.where((s) => s.loginPersonId == personId && s.schoolId == atSchool).firstOrNull;

  List<Person> staffAt(String atSchool) => people.where((p) => p.roles[atSchool]?.contains(Role.staff) ?? false).toList()..sort((a, b) => a.name.compareTo(b.name));

  List<Person> facilitatorsAt(String atSchool) => people.where((p) => p.roles[atSchool]?.contains(Role.facilitator) ?? false).toList()..sort((a, b) => a.name.compareTo(b.name));

  Person? principalAt(String atSchool) => people.where((p) => p.roles[atSchool]?.contains(Role.principal) ?? false).firstOrNull;

  /// The guardians of a student, plus the student if they have a login. The
  /// PRD rule: both are told about anything concerning the student.
  List<String> familyOf(String studentId) {
    final s = student(studentId);
    return [...s.guardianIds, ?s.loginPersonId];
  }

  /// Sections where this person is the class facilitator.
  List<Section> classSectionsOf(String personId) => sections.where((s) => s.classFacilitatorId == personId).toList();

  /// Sections this person teaches in (timetable), class sections first.
  List<Section> teachingSectionsOf(String personId) {
    final ids = <String>{...classSectionsOf(personId).map((s) => s.id), ...timetable.where((t) => t.facilitatorId == personId).map((t) => t.sectionId)};
    final list = ids.map(section).toList();
    list.sort((a, b) => _clsOrder(a.cls).compareTo(_clsOrder(b.cls)));
    return list;
  }

  /// Subjects this person teaches in a section.
  List<String> subjectsTaught(String personId, String sectionId) => timetable.where((t) => t.facilitatorId == personId && t.sectionId == sectionId).map((t) => t.subject).toSet().toList()..sort();

  static const classOrder = ['ELC', 'PP', 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII'];
  int _clsOrder(String c) => classOrder.indexOf(c);

  /// Health details: the principal and the student's class facilitator only.
  bool canSeeHealth(String personId, Student s) {
    final roles = rolesAt(personId, s.schoolId);
    return roles.contains(Role.principal) || section(s.sectionId).classFacilitatorId == personId;
  }

  // ---- notifications --------------------------------------------------------
  /// [studentId] names the child the notice is about, when the sender knows it.
  void notify(Iterable<String> personIds, {required String schoolId, required String title, required String body, required String kind, NotifTarget? target, bool email = false, String? studentId}) {
    for (final id in personIds.toSet()) {
      notifications.insert(0, AppNotification(id: newId('n'), personId: id, schoolId: schoolId, title: title, body: body, at: now, kind: kind, target: target, email: email, studentId: studentId));
    }
  }

  List<AppNotification> myNotifications() => notifications.where((n) => n.personId == meId && n.schoolId == schoolId).toList()..sort((a, b) => b.at.compareTo(a.at));

  int get unreadCount => myNotifications().where((n) => !n.read).length;

  void markRead(String id) {
    notifications.firstWhere((n) => n.id == id).read = true;
    commit();
  }

  void markAllRead() {
    for (final n in myNotifications()) {
      n.read = true;
    }
    commit();
  }

  // ---- offline --------------------------------------------------------------
  /// Attendance only works offline (PRD §7.3). Everything else needs a
  /// connection; screens show [OfflineBanner] and block sending.
  void setOnline(bool value) {
    online = value;
    if (online) _syncPending();
    commit();
  }

  void _syncPending() {
    for (final r in rollCalls.where((r) => !r.synced)) {
      r.synced = true;
      _notifyAbsences(r, previously: _lastSent.remove('${r.sectionId}|${r.day}') ?? const {});
    }
    for (final r in periodRecords.where((r) => !r.synced)) {
      r.synced = true;
    }
    pending.clear();
  }

  // ---- attendance -------------------------------------------------------------
  RollCall? rollCall(String sectionId, String day) => rollCalls.where((r) => r.sectionId == sectionId && r.day == day).firstOrNull;

  /// The day's mark for a student; null when roll call has not been taken.
  Mark? dayMark(String studentId, String day) {
    final r = rollCall(student(studentId).sectionId, day);
    if (r == null) return null;
    return r.marks[studentId]?.mark ?? Mark.present;
  }

  RollMark? rollMark(String studentId, String day) => rollCall(student(studentId).sectionId, day)?.marks[studentId];

  /// Leave a parent asked for and the class facilitator accepted, covering a day.
  ChildLeave? acceptedLeaveOn(String studentId, String day) {
    final d = parseDayKey(day);
    return childLeaves.where((l) => l.studentId == studentId && l.status == ChildLeaveStatus.accepted && l.covers(d)).firstOrNull;
  }

  /// Staff on leave on a day: approved leave, or marked on leave.
  bool isOnLeave(String personId, String atSchool, DateTime day) => onLeave(atSchool, day).any((r) => r.personId == personId) || staffDay(personId, dayKey(day))?.mark == StaffMark.leave;

  /// Who takes a class's morning roll call and answers its leave requests on
  /// a day: the class facilitator; when they are on leave, whoever covers
  /// their periods that day; with no cover, the principal.
  String rollCallTaker(String sectionId, [DateTime? day]) {
    final d = dateOnly(day ?? now);
    final sec = section(sectionId);
    final cf = sec.classFacilitatorId;
    if (!isOnLeave(cf, sec.schoolId, d)) return cf;
    final cover = substitutions.where((x) => x.day == dayKey(d) && x.absentId == cf).firstOrNull;
    return cover?.coverId ?? principalAt(sec.schoolId)?.id ?? cf;
  }

  /// Saves the morning roll call. Later-recorded marks win (PRD §7.3); a
  /// student newly marked absent sends the family an alert once synced.
  void saveRollCall(String sectionId, Map<String, RollMark> marks) {
    final existing = rollCall(sectionId, todayKey);
    final before = existing == null ? <String, Mark>{} : {for (final e in existing.marks.entries) e.key: e.value.mark};
    final r = RollCall(sectionId: sectionId, day: todayKey, byId: meId!, at: now, marks: marks, synced: online);
    if (existing != null) rollCalls.remove(existing);
    rollCalls.add(r);
    if (online) {
      _notifyAbsences(r, previously: before);
    } else {
      // Keep what was last sent, so syncing alerts only for new absences.
      _lastSent.putIfAbsent('$sectionId|$todayKey', () => existing == null || existing.synced ? before : const {});
      pending.add(PendingSync(id: newId('q'), label: 'Roll call, ${section(sectionId).label}', at: now));
    }
    commit();
  }

  void _notifyAbsences(RollCall r, {Map<String, Mark> previously = const {}}) {
    for (final e in r.marks.entries) {
      if (e.value.mark != Mark.absent || previously[e.key] == Mark.absent) continue;
      if (!_absenceAlerted.add('${e.key}|${r.day}')) continue;
      final s = student(e.key);
      notify(
        s.guardianIds,
        schoolId: s.schoolId,
        title: '${firstName(s.name)} is absent today',
        body: '${s.name} was marked absent at roll call in ${section(s.sectionId).label}, ${fmtDay(parseDayKey(r.day))}. If this is wrong, call the school office.',
        kind: 'absence',
        target: NotifTarget(HomeSection.parentAttendance),
        studentId: s.id,
      );
      if (s.loginPersonId != null) {
        notify(
          [s.loginPersonId!],
          schoolId: s.schoolId,
          title: 'You are marked absent today',
          body: 'You were marked absent at roll call in ${section(s.sectionId).label}, ${fmtDay(parseDayKey(r.day))}. If this is wrong, tell your class facilitator.',
          kind: 'absence',
          target: NotifTarget(HomeSection.studentToday),
          studentId: s.id,
        );
      }
    }
  }

  void savePeriod({required String sectionId, required int period, required String subject, required Set<String> absentIds, required Set<String> leftIds}) {
    periodRecords.removeWhere((p) => p.sectionId == sectionId && p.day == todayKey && p.period == period);
    periodRecords.add(
      PeriodRecord(id: newId('pr'), sectionId: sectionId, day: todayKey, period: period, subject: subject, byId: meId!, at: now, absentIds: absentIds, leftIds: leftIds, synced: online),
    );
    // A student who left mid-day still counts as present; the roll call keeps the period they left.
    final rc = rollCall(sectionId, todayKey);
    if (rc != null) {
      for (final id in leftIds) {
        final m = rc.marks.putIfAbsent(id, () => RollMark(Mark.present));
        m.leftAtPeriod ??= period;
      }
    }
    if (!online) pending.add(PendingSync(id: newId('q'), label: 'Period $period, ${section(sectionId).label}', at: now));
    commit();
  }

  /// Days present, absent and on leave between two dates (school days with a roll call).
  ({int present, int absent, int leave, int days, int leftEarly}) attendanceSummary(String studentId, DateTime from, DateTime to) {
    var p = 0, a = 0, l = 0, left = 0;
    for (var d = dateOnly(from); !d.isAfter(dateOnly(to)); d = d.add(const Duration(days: 1))) {
      final m = dayMark(studentId, dayKey(d));
      if (m == null) continue;
      switch (m) {
        case Mark.present:
          p++;
          if (rollMark(studentId, dayKey(d))?.leftAtPeriod != null) left++;
        case Mark.absent:
          a++;
        case Mark.leave:
          l++;
      }
    }
    return (present: p, absent: a, leave: l, days: p + a + l, leftEarly: left);
  }

  // ---- fees ---------------------------------------------------------------------
  List<FeeItem> feesFor(String studentId) => fees.where((f) => f.studentId == studentId).toList()..sort((a, b) => a.due.compareTo(b.due));
  int owedBy(String studentId) => feesFor(studentId).fold(0, (a, f) => a + f.owed);
  int overdueBy(String studentId) => feesFor(studentId).where((f) => f.owed > 0 && f.due.isBefore(today)).fold(0, (a, f) => a + f.owed);
  List<PaymentClaim> claimsFor(String studentId) => claims.where((c) => c.studentId == studentId).toList()..sort((a, b) => b.sentAt.compareTo(a.sentAt));

  /// Sends payment proof. Returns an error message, or null when sent.
  String? sendPaymentProof({required String studentId, required int amount, String? journalNo, required DateTime paidOn, String? note}) {
    if (!online) return 'You are offline. Payment proof needs a connection.';
    final j = (journalNo?.trim().isEmpty ?? true) ? null : journalNo!.trim();
    final dup = j == null ? null : claims.where((c) => c.journalNo == j && c.status != ClaimStatus.rejected).firstOrNull;
    if (dup != null) {
      return 'This journal number was already sent on ${fmtDay(dup.sentAt)}. Check the number on your mBoB or MPay screenshot.';
    }
    claims.add(PaymentClaim(id: newId('c'), studentId: studentId, byId: meId!, amount: amount, journalNo: j, paidOn: paidOn, sentAt: now, note: note));
    commit();
    return null;
  }

  /// Prototype control: accounts confirms a claim on the website.
  void officeConfirmClaim(String id) {
    final c = claims.firstWhere((c) => c.id == id);
    // Accounts types the number in when the parent left it out.
    c.journalNo ??= newId('7729');
    c.status = ClaimStatus.confirmed;
    c.receiptNo = 'NPS-R-2027-${(receipts.length + 412).toString().padLeft(5, '0')}';
    var left = c.amount;
    final lines = <String>[];
    for (final f in feesFor(c.studentId)) {
      if (left <= 0) break;
      final take = left < f.owed ? left : f.owed;
      if (take <= 0) continue;
      f.paid += take;
      left -= take;
      lines.add('${f.label}: ${nu(take)}');
    }
    receipts.add(Receipt(no: c.receiptNo!, studentId: c.studentId, amount: c.amount, method: 'Bank transfer, journal ${c.journalNo}', date: now, lines: lines));
    final s = student(c.studentId);
    notify(
      familyOf(s.id).where((p) => s.guardianIds.contains(p)),
      schoolId: s.schoolId,
      title: 'Payment confirmed',
      body: '${nu(c.amount)} for ${s.name} is confirmed. Receipt ${c.receiptNo}.',
      kind: 'fee',
      target: const NotifTarget(HomeSection.parentFees),
      studentId: s.id,
    );
    commit();
  }

  void officeRejectClaim(String id, String reason) {
    final c = claims.firstWhere((c) => c.id == id);
    c.status = ClaimStatus.rejected;
    c.reason = reason;
    final s = student(c.studentId);
    notify(
      s.guardianIds,
      schoolId: s.schoolId,
      title: 'Payment proof not matched',
      body: 'Accounts could not match ${nu(c.amount)} ${c.journalNo == null ? '' : '(journal ${c.journalNo}) '}for ${s.name}: $reason',
      kind: 'fee',
      target: const NotifTarget(HomeSection.parentFees),
      studentId: s.id,
    );
    commit();
  }

  // ---- admissions and programs: the office side (website in the real system) ----------
  /// Where the office can move an application next. Nothing while documents
  /// are missing (the family uploads first) or once it is decided.
  List<AppStatus> officeNextStatuses(Application a) => switch (a.status) {
    AppStatus.submitted => const [AppStatus.documentsMissing, AppStatus.approved, AppStatus.waitlisted, AppStatus.rejected],
    AppStatus.waitlisted => const [AppStatus.approved, AppStatus.rejected],
    AppStatus.documentsMissing || AppStatus.approved || AppStatus.rejected => const [],
  };

  /// Prototype control: the office moves an application on. The parent is told.
  void officeMoveApplication(String id, AppStatus to) {
    final a = applications.firstWhere((a) => a.id == id);
    a.status = to;
    if (to == AppStatus.documentsMissing && a.docs.values.every((v) => v)) a.docs[a.docs.keys.last] = false;
    final missing = a.docs.entries.where((e) => !e.value).map((e) => e.key.toLowerCase()).join(', ');
    final line = switch (to) {
      AppStatus.documentsMissing => 'Documents missing. Please add the $missing.',
      AppStatus.approved => 'Approved. A place is offered.',
      AppStatus.waitlisted => 'On the waiting list.',
      AppStatus.rejected => 'Not offered a place this year.',
      AppStatus.submitted => 'Submitted',
    };
    a.history.add('${fmtDay(now)}: $line');
    notify(
      [a.parentId],
      schoolId: a.schoolId,
      title: 'Admission update',
      body: '${a.childName}, class ${a.cls}: $line',
      kind: 'admission',
      target: NotifTarget(HomeSection.parentAdmissions, refId: a.id, screen: NotifScreen.application),
    );
    commit();
  }

  /// Prototype control: the office answers a program request. A place adds
  /// the monthly fee; the waiting list keeps the request open.
  void officeAnswerRequest(String id, RequestStatus answer) {
    final r = programRequests.firstWhere((r) => r.id == id);
    final p = programs.firstWhere((p) => p.id == r.programId);
    final st = student(r.studentId);
    r.status = answer;
    p.waitlistIds.remove(st.id);
    final String title, body;
    switch (answer) {
      case RequestStatus.approved:
        p.enrolledIds.add(st.id);
        fees.add(FeeItem(id: newId('f'), studentId: st.id, head: 'Enrichment program', label: '${p.name}, ${monthName(now.month)}', amount: p.monthlyFee, due: today.add(const Duration(days: 7))));
        title = 'Place in ${p.name}';
        body = '${st.name} has a place in ${p.name} (${p.schedule}). ${nu(p.monthlyFee)} a month is added to the fees.';
      case RequestStatus.waitlisted:
        p.waitlistIds.add(st.id);
        title = 'Waiting list for ${p.name}';
        body = '${p.name} is full. ${st.name} is on the waiting list, and you are told when a place opens.';
      case RequestStatus.declined:
        title = 'No place in ${p.name}';
        body = 'The office could not give ${st.name} a place in ${p.name} this term.';
      case RequestStatus.pending:
        commit();
        return;
    }
    notify(st.guardianIds, schoolId: st.schoolId, title: title, body: body, kind: 'program', target: const NotifTarget(HomeSection.parentPrograms), studentId: st.id);
    commit();
  }

  /// True when the school gave this person a student login.
  bool isStudentLogin(String personId) => students.any((s) => s.loginPersonId == personId);

  /// "staff, facilitator", "parent", "student": who a person is at a school, for the office.
  String whoAt(Person p, String atSchool) {
    final r = rolesAt(p.id, atSchool);
    if (r.contains(Role.student)) return 'student';
    if (r.contains(Role.staff)) {
      final job = r.contains(Role.principal) ? 'principal' : (r.contains(Role.facilitator) ? 'facilitator' : (p.position ?? '').toLowerCase());
      return job.isEmpty ? 'staff' : 'staff, $job';
    }
    if (r.contains(Role.parent)) return 'parent';
    return 'on the school record';
  }

  /// What the office sees before adding a parent a family asked for: the
  /// person the school already has with that email or phone, a line saying
  /// so, and why Add is refused, if it is. A parent's request never changes
  /// an existing person's email, so a sign-in can never be taken over.
  ///
  /// Refused: a student login; an email and a phone that belong to two
  /// different people; a phone the school has for someone whose email on
  /// record is not the one asked for (or who has none). The office checks
  /// with the family and fixes the record on the website instead.
  ({Person? person, String? note, String? refusal}) guardianMatch(GuardianRequest r) {
    final at = student(r.studentId).schoolId;
    final byEmail = findByContact(r.email);
    final byPhone = findByContact(r.phone);
    final p = byEmail ?? byPhone;
    if (p == null) return (person: null, note: null, refusal: null);
    for (final x in [?byEmail, ?byPhone]) {
      if (isStudentLogin(x.id)) {
        return (person: x, note: 'This ${x == byEmail ? 'email' : 'phone'} belongs to ${x.name}, a student.', refusal: 'A student cannot be added as a parent.');
      }
    }
    if (byEmail != null && byPhone != null && byEmail.id != byPhone.id) {
      return (
        person: p,
        note: 'The email belongs to ${byEmail.name} (${whoAt(byEmail, at)}) and the phone to ${byPhone.name} (${whoAt(byPhone, at)}).',
        refusal: 'Check with the family before adding anyone.',
      );
    }
    if (byEmail == null) {
      final onFile = p.email == null ? 'has no email on file' : 'has a different email on file';
      return (
        person: p,
        note: 'This phone belongs to ${p.name}, ${whoAt(p, at)}. ${firstName(p.name)} $onFile.',
        refusal: 'Adding is off so ${firstName(p.name)}\'s sign-in is not changed. Check with the family, then fix the record on the website.',
      );
    }
    final phoneNote = byPhone == null && p.phone != null ? ' The phone asked for is not the one on file.' : '';
    return (person: p, note: 'This email belongs to ${p.name}, ${whoAt(p, at)}. Adding links them as they are.$phoneNote', refusal: null);
  }

  /// Prototype control: the office adds the parent a family asked for, or
  /// declines. Someone the school already has is linked, never changed (see
  /// [guardianMatch]). The asking parent is told either way. Returns why an
  /// add was refused, or null.
  String? officeAnswerGuardian(String id, {required bool add}) {
    final r = guardianRequests.firstWhere((r) => r.id == id);
    final st = student(r.studentId);
    const target = NotifTarget(HomeSection.parentGuardians);
    if (!add) {
      r.status = GuardianRequestStatus.declined;
      notify(
        [r.byId],
        schoolId: st.schoolId,
        title: 'Parent not added',
        body: 'The office did not add ${r.name} as ${st.name}\'s ${r.relation.label.toLowerCase()}. Call the school office to talk it through.',
        kind: 'family',
        target: target,
        studentId: st.id,
      );
      commit();
      return null;
    }
    final m = guardianMatch(r);
    if (m.refusal != null) return m.refusal;
    var p = m.person;
    if (p == null) {
      p = Person(id: newId('g'), name: r.name, email: r.email, phone: normaliseContact(r.phone), roles: {});
      people.add(p);
    }
    r
      ..status = GuardianRequestStatus.added
      ..personId = p.id;
    if (!st.guardianIds.contains(p.id)) st.guardianIds.add(p.id);
    st.relations[p.id] = r.relation;
    notify(
      [r.byId],
      schoolId: st.schoolId,
      title: '${p.name} is added',
      body: '${p.name} is now ${st.name}\'s ${r.relation.label.toLowerCase()} on the school record, and can sign in with ${p.email}.',
      kind: 'family',
      target: target,
      studentId: st.id,
    );
    notify(
      [p.id],
      schoolId: st.schoolId,
      title: 'Welcome to ${schoolById(st.schoolId).name}',
      body: 'The school added you as ${st.name}\'s ${r.relation.label.toLowerCase()}. You get the same news as the other parents.',
      kind: 'family',
      target: const NotifTarget(HomeSection.parentOverview),
      studentId: st.id,
    );
    commit();
    return null;
  }

  // ---- assignments ----------------------------------------------------------------
  List<Assignment> assignmentsFor(String sectionId) => assignments.where((a) => a.sectionId == sectionId).toList()..sort((a, b) => a.due.compareTo(b.due));

  /// The homework a family sees. It goes out with the class diary of the day
  /// it was set, not before.
  List<Assignment> familyAssignmentsFor(String sectionId) => assignmentsFor(sectionId).where((a) => diaryReleased(dayKey(a.setAt))).toList();

  Submission submission(String assignmentId, String studentId) {
    final found = submissions.where((s) => s.assignmentId == assignmentId && s.studentId == studentId).firstOrNull;
    if (found != null) return found;
    final s = Submission(assignmentId: assignmentId, studentId: studentId);
    submissions.add(s);
    return s;
  }

  Assignment assignment(String id) => assignments.firstWhere((a) => a.id == id);

  bool isLate(Assignment a, Submission s) => s.at != null && s.at!.isAfter(a.due);

  /// Sets homework. It is also a line in the day's class diary, so it is
  /// written once; [inDiary] is false when the caller writes that line and
  /// tells families. Families hear about it when the diary goes out.
  void createAssignment(Assignment a, {bool inDiary = true}) {
    assignments.add(a);
    if (inDiary) {
      final slot = classesOn(a.sectionId, today).where((t) => t.subject == a.subject).firstOrNull;
      diary.add(
        DiaryEntry(
          id: newId('d'),
          sectionId: a.sectionId,
          day: todayKey,
          subject: a.subject,
          facilitatorId: a.facilitatorId,
          kind: DiaryKind.homework,
          text: a.instructions == a.title ? a.title : '${a.title}\n${a.instructions}',
          at: now,
          period: slot?.period,
          assignmentId: a.id,
        ),
      );
    }
    if (inDiary && diaryReleased(todayKey)) sendDiaryUpdate(a.sectionId, '${a.subject}, homework: ${a.title}. Due ${fmtDayTime(a.due)}.');
    commit();
  }

  /// Hand in work (photo, file or tick). Late work is allowed and flagged.
  void handIn(String assignmentId, String studentId, {required SubStatus status, int photos = 0, List<String> files = const [], String? note}) {
    final s = submission(assignmentId, studentId);
    s
      ..status = status
      ..at = now
      ..byId = meId
      ..photos = photos
      ..files = [...files]
      ..note = (note?.trim().isEmpty ?? true) ? null : note!.trim();
    commit();
  }

  /// Undo is allowed until the facilitator has marked it.
  void undoHandIn(String assignmentId, String studentId) {
    final s = submission(assignmentId, studentId);
    if (s.mark != null) return;
    s
      ..status = SubStatus.notYet
      ..at = null
      ..photos = 0
      ..files = []
      ..note = null;
    commit();
  }

  void markWork(String assignmentId, String studentId, {int? mark, String? comment}) {
    final a = assignment(assignmentId);
    final s = submission(assignmentId, studentId);
    if (s.status == SubStatus.notYet && a.handIn == HandIn.inClass) {
      s
        ..status = SubStatus.inPerson
        ..at = now;
    }
    s
      ..mark = mark
      ..comment = (comment?.trim().isEmpty ?? true) ? null : comment!.trim()
      ..markedAt = now;
    final st = student(studentId);
    final got = mark != null && a.maxMark != null ? 'got $mark out of ${a.maxMark}' : 'has feedback';
    notify(
      st.guardianIds,
      schoolId: st.schoolId,
      title: 'Marked: ${a.title}',
      body: '${st.name} $got in ${a.subject}.',
      kind: 'mark',
      target: const NotifTarget(HomeSection.parentWork),
      studentId: st.id,
    );
    if (st.loginPersonId != null) {
      final you = mark != null && a.maxMark != null ? 'You got $mark out of ${a.maxMark}' : 'You have feedback';
      notify(
        [st.loginPersonId!],
        schoolId: st.schoolId,
        title: 'Marked: ${a.title}',
        body: '$you in ${a.subject}.',
        kind: 'mark',
        target: const NotifTarget(HomeSection.studentWork),
        studentId: st.id,
      );
    }
    commit();
  }

  // ---- class diary ------------------------------------------------------------------
  DateTime releaseTime(DateTime day, {String? ofSchool}) {
    final s = schoolById(ofSchool ?? schoolId ?? schools.first.id);
    return DateTime(day.year, day.month, day.day, s.diaryReleaseHour, s.diaryReleaseMinute);
  }

  /// A day's diary reaches parents at the school's release time.
  bool diaryReleased(String day) => !now.isBefore(releaseTime(parseDayKey(day)));

  /// One notice per child when today's diary goes out: every class and all the
  /// homework together. Lines written after that go out as updates.
  void _sendDayDiary() {
    notifications.removeWhere((n) => _dayDiaryNotices.contains(n.id));
    _dayDiaryNotices.clear();
    final sectionIds = diary.where((e) => e.day == todayKey).map((e) => e.sectionId).toSet();
    for (final id in sectionIds) {
      final sec = section(id);
      final release = releaseTime(today, ofSchool: sec.schoolId);
      if (now.isBefore(release)) continue;
      final lines = diaryForSection(id, todayKey).where((e) => e.at.isBefore(release)).toList();
      final shared = lines.where((e) => e.forStudentId == null).toList();
      final homework = [for (final e in shared.where((e) => e.kind == DiaryKind.homework)) '${e.subject}, ${e.text.split('\n').first}'];
      final classes = shared.map((e) => e.period ?? e.subject).toSet().length;
      final about = shared.isEmpty ? '' : '${sec.label}: ${plural(classes, 'class', 'classes')}. ${homework.isEmpty ? 'No homework.' : 'Homework: ${homework.join('; ')}.'}';
      void send(Iterable<String> people, String body, HomeSection to, String studentId) {
        for (final p in people.toSet()) {
          final n = AppNotification(
            id: newId('n'),
            personId: p,
            schoolId: sec.schoolId,
            title: 'Class diary for ${fmtDay(today)}',
            body: body,
            at: release,
            kind: 'diary',
            target: NotifTarget(to),
            studentId: studentId,
          );
          notifications.insert(0, n);
          _dayDiaryNotices.add(n.id);
        }
      }

      for (final k in studentsIn(id)) {
        final hasNote = lines.any((e) => e.forStudentId == k.id);
        if (shared.isEmpty && !hasNote) continue;
        send(k.guardianIds, [if (about.isNotEmpty) about, if (hasNote) 'There is a note for you.'].join(' '), HomeSection.parentWork, k.id);
        if (shared.isNotEmpty) send([?k.loginPersonId], about, HomeSection.studentWork, k.id);
      }
    }
  }

  /// Tells a class's families about something added after the diary went out.
  void sendDiaryUpdate(String sectionId, String body) {
    final sec = section(sectionId);
    final title = 'Diary update, ${sec.label}';
    // One notice per child, so a parent of two in the class sees which child it is for.
    for (final k in studentsIn(sectionId)) {
      notify(k.guardianIds, schoolId: sec.schoolId, title: title, body: body, kind: 'diary', target: const NotifTarget(HomeSection.parentWork), studentId: k.id);
      notify([?k.loginPersonId], schoolId: sec.schoolId, title: title, body: body, kind: 'diary', target: const NotifTarget(HomeSection.studentWork), studentId: k.id);
    }
  }

  /// Entries a family sees: the section's lines plus private notes for this child.
  List<DiaryEntry> diaryFor(String studentId, String day) {
    final s = student(studentId);
    return diary.where((e) => e.sectionId == s.sectionId && e.day == day && !e.at.isAfter(now) && (e.forStudentId == null || e.forStudentId == studentId)).toList()
      ..sort((a, b) => a.at.compareTo(b.at));
  }

  List<DiaryEntry> diaryForSection(String sectionId, String day) => diary.where((e) => e.sectionId == sectionId && e.day == day && !e.at.isAfter(now)).toList()..sort((a, b) => a.at.compareTo(b.at));

  /// School days with diary entries for a section, newest first.
  List<String> diaryDays(String sectionId) => diary.where((e) => e.sectionId == sectionId && !e.at.isAfter(now)).map((e) => e.day).toSet().toList()..sort((a, b) => b.compareTo(a));

  /// A family's diary for a day, grouped under each class in timetable order.
  /// Lines with no period go under the first class of their subject; lines
  /// whose subject had no class that day come back under a null slot.
  List<({TimetableSlot? slot, List<DiaryEntry> entries})> diaryByClass(String studentId, String day) {
    final st = student(studentId);
    final slots = classesOn(st.sectionId, parseDayKey(day));
    final lines = diaryFor(studentId, day).where((e) => e.forStudentId == null).toList();
    final out = <({TimetableSlot? slot, List<DiaryEntry> entries})>[for (final t in slots) (slot: t, entries: <DiaryEntry>[])];
    final other = <DiaryEntry>[];
    for (final e in lines) {
      final i = e.period != null ? slots.indexWhere((t) => t.period == e.period) : slots.indexWhere((t) => t.subject == e.subject);
      i < 0 ? other.add(e) : out[i].entries.add(e);
    }
    if (other.isNotEmpty) out.add((slot: null, entries: other));
    return out;
  }

  DiarySignature? signature(String studentId, String day) => signatures.where((g) => g.studentId == studentId && g.day == day).firstOrNull;

  /// Adds a line to today's diary. Without a [period], it goes under the
  /// subject's period today (the writer's own, if they teach it), so parents
  /// see it under the right class.
  void addDiaryEntry({required String sectionId, required String subject, required DiaryKind kind, required String text, String? forStudentId, int? period, HomeworkDraft? homework}) {
    final slots = classesOn(sectionId, today).where((t) => t.subject == subject);
    period ??= (slots.where((t) => t.facilitatorId == meId).firstOrNull ?? slots.firstOrNull)?.period;
    diary.add(
      DiaryEntry(
        id: newId('d'),
        sectionId: sectionId,
        day: todayKey,
        subject: subject,
        facilitatorId: meId!,
        kind: kind,
        text: text.trim(),
        at: now,
        forStudentId: forStudentId,
        period: period,
        homework: homework,
      ),
    );
    // After the release time, new lines go out as an update.
    if (diaryReleased(todayKey)) {
      if (forStudentId == null) {
        sendDiaryUpdate(sectionId, '$subject: ${text.trim()}');
      } else {
        notify(
          student(forStudentId).guardianIds,
          schoolId: section(sectionId).schoolId,
          title: 'A note for you in the diary',
          body: '$subject: ${text.trim()}',
          kind: 'diary',
          target: const NotifTarget(HomeSection.parentWork),
          studentId: forStudentId,
        );
      }
    }
    commit();
  }

  void signDiary(String studentId, String day, {String? reply}) {
    signatures.removeWhere((g) => g.studentId == studentId && g.day == day);
    signatures.add(DiarySignature(studentId: studentId, day: day, byId: meId!, at: now, reply: (reply?.trim().isEmpty ?? true) ? null : reply!.trim()));
    commit();
  }

  /// A signature can be undone the same day only.
  bool canUndoSignature(DiarySignature g) => sameDay(g.at, now);

  void undoSignature(String studentId, String day) {
    signatures.removeWhere((g) => g.studentId == studentId && g.day == day);
    commit();
  }

  void remindUnsigned(String sectionId, String day) {
    final unsigned = studentsIn(sectionId).where((s) => signature(s.id, day) == null);
    for (final k in unsigned) {
      notify(
        k.guardianIds,
        schoolId: section(sectionId).schoolId,
        title: 'Please sign the class diary',
        body: 'The ${fmtDay(parseDayKey(day))} diary for ${section(sectionId).label} is waiting for your signature.',
        kind: 'diary',
        target: const NotifTarget(HomeSection.parentWork),
        studentId: k.id,
      );
    }
    commit();
  }

  // ---- timetable --------------------------------------------------------------------
  static const periodTimes = ['08:45', '09:30', '10:15', '11:15', '12:00', '13:30', '14:15'];

  List<TimetableSlot> timetableForSection(String sectionId, int weekday) =>
      timetable.where((t) => t.sectionId == sectionId && t.weekday == weekday).toList()..sort((a, b) => a.period.compareTo(b.period));

  /// A class's timetable for a weekday. Today's slots show the substitute in
  /// place of a facilitator on leave (PRD §7.4), so families see who teaches.
  List<TimetableSlot> timetableForSectionOn(String sectionId, int weekday) => weekday == now.weekday ? classesOn(sectionId, today) : timetableForSection(sectionId, weekday);

  /// A class's periods on a date, with that day's substitutes in place.
  List<TimetableSlot> classesOn(String sectionId, DateTime date) {
    if (date.weekday > 5) return [];
    final key = dayKey(date);
    return [
      for (final t in timetableForSection(sectionId, date.weekday))
        switch (substitutions.where((x) => x.day == key && x.sectionId == sectionId && x.period == t.period).firstOrNull) {
          final sub? => TimetableSlot(sectionId: t.sectionId, weekday: t.weekday, period: t.period, subject: t.subject, facilitatorId: sub.coverId, coverFor: sub.absentId),
          null => t,
        },
    ];
  }

  /// "Rinzin Dorji, covering" for a substitute's slot.
  String slotFacilitatorName(TimetableSlot t) => '${personOrNull(t.facilitatorId)?.name ?? ''}${t.coverFor != null ? ', covering' : ''}';

  /// A facilitator's day, with substitutions applied (covering in, covered out).
  List<TimetableSlot> timetableForFacilitator(String personId, DateTime day) {
    final key = dayKey(day);
    final subs = substitutions.where((s) => s.day == key);
    final own = timetable.where((t) => t.facilitatorId == personId && t.weekday == day.weekday && !subs.any((s) => s.sectionId == t.sectionId && s.period == t.period && s.absentId == personId));
    final cover = subs.where((s) => s.coverId == personId).map((s) {
      final orig = timetable.firstWhere((t) => t.sectionId == s.sectionId && t.weekday == day.weekday && t.period == s.period);
      return TimetableSlot(sectionId: s.sectionId, weekday: day.weekday, period: s.period, subject: '${orig.subject} (cover)', facilitatorId: personId);
    });
    return [...own, ...cover]..sort((a, b) => a.period.compareTo(b.period));
  }

  // ---- results ----------------------------------------------------------------------
  Term term(String id) => terms.firstWhere((t) => t.id == id);

  /// The term's unit test and exam: what the report card is made of.
  List<Assessment> assessmentsFor(String termId) => assessments.where((a) => a.termId == termId && a.kind != AssessmentKind.classTest).toList();

  /// The class tests of one class and subject in a term, oldest first.
  List<Assessment> classTestsFor(String sectionId, String subject, String termId) =>
      assessments.where((a) => a.kind == AssessmentKind.classTest && a.termId == termId && a.sectionId == sectionId && a.subject == subject).toList()..sort((a, b) => a.date!.compareTo(b.date!));

  /// Class VI sits a trial exam where the other classes sit the annual exam.
  /// (Its board exam comes after, and is not kept in the system.)
  String assessmentName(Assessment a, String sectionId) => a.kind == AssessmentKind.exam && a.name == 'Annual exam' && section(sectionId).cls == 'VI' ? 'Trial exam' : a.name;

  /// "Mid-term", "Annual" or, for Class VI, "Trial".
  String examShortName(String termId, String sectionId) => assessmentName(assessmentsFor(termId).firstWhere((a) => a.kind == AssessmentKind.exam), sectionId).replaceAll(' exam', '');

  /// "Mid-term report card 2026".
  String reportName(String termId, String sectionId) => '${examShortName(termId, sectionId)} report card ${term(termId).year}';
  Term get currentTerm => terms.firstWhere((t) => t.open);
  List<Term> get approvedTerms => terms.where((t) => t.approved).toList()..sort((a, b) => a.order.compareTo(b.order));

  /// A term's results reach a section's families once the term is approved and
  /// no late approval for that section is still waiting for the principal.
  /// For a term still open, the principal's approval of that section's results
  /// is what releases them.
  bool resultsOut(String sectionId, String termId) {
    final forSection = resultsApprovals.where((r) => r.sectionId == sectionId && r.termId == termId);
    if (forSection.isNotEmpty) return forSection.every((r) => r.approved);
    return term(termId).approved;
  }

  /// Terms whose results have reached this section's families, oldest first.
  List<Term> termsOut(String sectionId) => (terms.where((t) => resultsOut(sectionId, t.id)).toList()..sort((a, b) => a.order.compareTo(b.order)));

  List<String> subjectsFor(String sectionId) => timetable.where((t) => t.sectionId == sectionId).map((t) => t.subject).toSet().toList()..sort();

  /// Weighted percentage for a subject in a term, or null with no marks.
  double? subjectPercent(String studentId, String subject, String termId) {
    var got = 0.0, weight = 0;
    for (final a in assessmentsFor(termId)) {
      final m = markBook.mark(studentId, subject, a.id);
      if (m == null) continue;
      got += m / a.outOf * a.weight;
      weight += a.weight;
    }
    return weight == 0 ? null : got / weight * 100;
  }

  double? termPercent(String studentId, String termId) {
    final st = student(studentId);
    final ps = subjectsFor(st.sectionId).map((sj) => subjectPercent(studentId, sj, termId)).whereType<double>().toList();
    return ps.isEmpty ? null : ps.reduce((a, b) => a + b) / ps.length;
  }

  static String grade(double pct) => pct >= 90
      ? 'A+'
      : pct >= 80
      ? 'A'
      : pct >= 70
      ? 'B'
      : pct >= 60
      ? 'C'
      : pct >= 50
      ? 'D'
      : 'E';

  // ---- library ----------------------------------------------------------------------
  Book? bookByAccession(String acc) => books.where((b) => b.copies.contains(acc.trim().toUpperCase())).firstOrNull;
  Loan? openLoan(String acc) => loans.where((l) => l.accession == acc.trim().toUpperCase() && l.returned == null).firstOrNull;
  List<Loan> loansOf(String borrowerId) => loans.where((l) => l.borrowerId == borrowerId && l.returned == null).toList()..sort((a, b) => a.due.compareTo(b.due));
  List<Loan> get overdueLoans => loans.where((l) => l.returned == null && l.due.isBefore(today)).toList()..sort((a, b) => a.due.compareTo(b.due));
  String borrowerName(Loan l) => l.borrowerIsStudent ? student(l.borrowerId).name : person(l.borrowerId).name;

  // ---- staff ------------------------------------------------------------------------
  StaffDay? staffDay(String personId, String day) => staffDays.where((d) => d.personId == personId && d.day == day).firstOrNull;
  LeaveType leaveType(String id) => leaveTypes.firstWhere((t) => t.id == id);

  /// Days used this year (approved), and days pending, per leave type.
  ({double used, double pending, double left, int entitled}) leaveBalance(String personId, String typeId) {
    final t = leaveType(typeId);
    double used = 0, pend = 0;
    for (final r in leaveRequests.where((r) => r.personId == personId && r.typeId == typeId && r.from.year == now.year)) {
      if (r.status == LeaveStatus.approved) used += r.days;
      if (r.status == LeaveStatus.pending) pend += r.days;
    }
    final entitled = t.perYear + t.carriedForward;
    return (used: used, pending: pend, left: entitled - used, entitled: entitled);
  }

  /// Staff on approved leave on a day.
  List<LeaveRequest> onLeave(String atSchool, DateTime day) =>
      leaveRequests.where((r) => r.schoolId == atSchool && r.status == LeaveStatus.approved && !dateOnly(day).isBefore(dateOnly(r.from)) && !dateOnly(day).isAfter(dateOnly(r.to))).toList();

  // ---- discipline ----------------------------------------------------------------------
  static const disciplineCategories = [
    'Late to school',
    'Uniform',
    'Homework not done',
    'Disturbing the class',
    'Disrespect',
    'Hurting others',
    'Bullying',
    'Damage to property',
    'Mobile phone',
    'Other',
  ];
  static const disciplineActions = ['Spoken to', 'Parents informed', 'Detention', 'Meeting with parents', 'Sent to the principal'];

  List<DisciplineRecord> disciplineFor(String studentId) => discipline.where((d) => d.studentId == studentId).toList()..sort((a, b) => b.date.compareTo(a.date));

  /// Staff who see a student's record: the principal, the class facilitator,
  /// and whoever recorded an entry (they see their own entries).
  bool canSeeDiscipline(String personId, Student s) => rolesAt(personId, s.schoolId).contains(Role.principal) || section(s.sectionId).classFacilitatorId == personId;

  void recordDiscipline({required String studentId, required DateTime date, required String category, required String description, required String action, required Severity severity}) {
    final st = student(studentId);
    final d = DisciplineRecord(
      id: newId('dc'),
      studentId: studentId,
      date: date,
      category: category,
      description: description.trim(),
      action: action,
      severity: severity,
      recordedById: meId!,
      at: now,
    );
    discipline.add(d);
    notify(
      st.guardianIds,
      schoolId: st.schoolId,
      title: severity == Severity.serious ? 'Serious discipline note: ${firstName(st.name)}' : 'Discipline note: ${firstName(st.name)}',
      body: '$category, ${fmtDay(date)}. ${d.description}',
      kind: 'discipline',
      target: NotifTarget(HomeSection.parentDiscipline, refId: d.id),
      studentId: st.id,
    );
    if (st.loginPersonId != null) {
      notify(
        [st.loginPersonId!],
        schoolId: st.schoolId,
        title: 'A note on your discipline record',
        body: '$category, ${fmtDay(date)}.',
        kind: 'discipline',
        target: NotifTarget(HomeSection.studentDiscipline, refId: d.id),
        studentId: st.id,
      );
    }
    final cf = section(st.sectionId).classFacilitatorId;
    if (cf != meId) {
      notify([cf], schoolId: st.schoolId, title: 'Discipline note for ${st.name}', body: '$category, recorded by ${me.name}.', kind: 'discipline', studentId: st.id);
    }
    if (severity == Severity.serious) {
      final p = principalAt(st.schoolId);
      if (p != null && p.id != meId) {
        notify(
          [p.id],
          schoolId: st.schoolId,
          title: 'Serious discipline note',
          body: '${st.name}, ${section(st.sectionId).label}: $category.',
          kind: 'discipline',
          target: const NotifTarget(HomeSection.principalReports),
          studentId: st.id,
        );
      }
    }
    commit();
  }

  /// The parent has read it. The reply goes to whoever recorded it.
  void acknowledgeDiscipline(String id, {String? reply}) {
    final d = discipline.firstWhere((d) => d.id == id);
    d
      ..acknowledgedAt = now
      ..acknowledgedById = meId
      ..parentReply = (reply?.trim().isEmpty ?? true) ? null : reply!.trim();
    final st = student(d.studentId);
    notify(
      [d.recordedById],
      schoolId: st.schoolId,
      title: '${me.name} read the discipline note',
      body: '${st.name}, ${d.category}.${d.parentReply == null ? '' : ' Reply: "${d.parentReply}"'}',
      kind: 'discipline',
      studentId: st.id,
    );
    commit();
  }

  // ---- approvals for the principal ------------------------------------------------------
  int pendingApprovalsCount(String atSchool) =>
      leaveRequests.where((r) => r.schoolId == atSchool && r.status == LeaveStatus.pending).length +
      bills.where((b) => b.schoolId == atSchool && b.status == BillStatus.pending && b.amount > schoolById(atSchool).expenseApprovalLimit).length +
      resultsApprovals.where((r) => section(r.sectionId).schoolId == atSchool && !r.approved && r.returnedNote == null).length;
}

/// Gives every widget below it the store, rebuilding on change.
class StoreScope extends InheritedNotifier<ProtoStore> {
  const StoreScope({super.key, required ProtoStore store, required super.child}) : super(notifier: store);

  static ProtoStore of(BuildContext context) => context.dependOnInheritedWidgetOfExactType<StoreScope>()!.notifier!;
  static ProtoStore read(BuildContext context) => context.getInheritedWidgetOfExactType<StoreScope>()!.notifier!;
}

extension StoreContext on BuildContext {
  /// Reads the store and rebuilds this widget when it changes.
  ProtoStore get store => StoreScope.of(this);

  /// Reads the store without listening (use in callbacks).
  ProtoStore get storeRead => StoreScope.read(this);
}
