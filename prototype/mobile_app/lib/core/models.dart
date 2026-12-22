/// Prototype models. Plain mutable classes: the prototype has no backend, and
/// every screen reads and changes one shared [ProtoStore]. All ids are strings,
/// as the real app's models will be (ARCHITECTURE §7).
library;

enum Role { parent, student, facilitator, principal, librarian, staff }

/// The three bottom tabs every person has.
enum ShellTab { home, notifications, settings }

extension RoleLabel on Role {
  String get label => switch (this) {
    Role.parent => 'Parent',
    Role.student => 'Student',
    Role.facilitator => 'Facilitator',
    Role.principal => 'Principal',
    Role.librarian => 'Librarian',
    Role.staff => 'Me',
  };
}

class School {
  School({required this.id, required this.name, required this.place, this.logoAsset, this.subtitle});
  final String id;
  final String name;
  final String place;
  final String? logoAsset;

  /// Shown under the name in the app header (the place stays on documents).
  final String? subtitle;

  /// When the day's class diary goes out to parents.
  int diaryReleaseHour = 15;
  int diaryReleaseMinute = 30;
  bool periodAttendanceOn = true;
  int loanDays = 14;
  bool libraryFines = false;

  /// Bills above this amount need the principal's approval.
  int expenseApprovalLimit = 10000;
}

class Person {
  Person({required this.id, required this.name, this.email, this.phone, required this.roles, this.position});
  final String id;
  String name;
  String? email;
  String? phone;

  /// Roles held at each school (school id to roles). One login, many schools.
  final Map<String, Set<Role>> roles;
  String? position; // staff only: "Facilitator", "Accountant", ...
  String get contact => email ?? phone ?? '';
}

class Section {
  Section({required this.id, required this.schoolId, required this.cls, required this.name, required this.classFacilitatorId});
  final String id;
  final String schoolId;
  final String cls; // ELC, PP, I ... VII
  final String name; // A
  String classFacilitatorId;
  String get label => '$cls $name';
}

class Student {
  Student({
    required this.id,
    required this.schoolId,
    required this.name,
    required this.sectionId,
    required this.admNo,
    required this.gender,
    required this.dob,
    List<String>? guardianIds,
    this.loginPersonId,
    this.allergy,
    this.healthNote,
  }) : guardianIds = guardianIds ?? [];
  final String id;
  final String schoolId;
  String name;
  String sectionId;
  final String admNo;
  final String gender; // F or M
  final DateTime dob;

  /// Up to three parents: one father, one mother, one guardian (PRD §3).
  final List<String> guardianIds;

  /// How each guardian is related to the student (person id to relation).
  final Map<String, Relation> relations = {};

  /// Set when the school gave the student their own login.
  final String? loginPersonId;

  /// Every staff member who sees the student sees that an allergy exists.
  /// The details are seen by the principal and the class facilitator only.
  final String? allergy;
  final String? healthNote;
}

/// A parent's place on a student's record. The school keeps one of each.
enum Relation { father, mother, guardian }

extension RelationLabel on Relation {
  String get label => switch (this) {
    Relation.father => 'Father',
    Relation.mother => 'Mother',
    Relation.guardian => 'Guardian',
  };
}

enum Mark { present, absent, leave }

class RollMark {
  RollMark(this.mark, {this.leftAtPeriod, this.note});
  Mark mark;

  /// Left mid-day after this period. Still counts as present for the day.
  int? leftAtPeriod;
  String? note;
}

/// One section's morning roll call for one day.
class RollCall {
  RollCall({required this.sectionId, required this.day, required this.byId, required this.at, required this.marks, this.synced = true});
  final String sectionId;
  final String day; // dayKey
  String byId;
  DateTime at;
  final Map<String, RollMark> marks; // student id; missing means present
  bool synced;
}

class PeriodRecord {
  PeriodRecord({
    required this.id,
    required this.sectionId,
    required this.day,
    required this.period,
    required this.subject,
    required this.byId,
    required this.at,
    required this.absentIds,
    required this.leftIds,
    this.synced = true,
  });
  final String id;
  final String sectionId;
  final String day;
  final int period;
  final String subject;
  final String byId;
  final DateTime at;
  final Set<String> absentIds;
  final Set<String> leftIds;
  bool synced;
}

/// Something saved on the phone while offline, waiting to be sent.
class PendingSync {
  PendingSync({required this.id, required this.label, required this.at});
  final String id;
  final String label;
  final DateTime at;
}

class TimetableSlot {
  TimetableSlot({required this.sectionId, required this.weekday, required this.period, required this.subject, required this.facilitatorId, this.coverFor});
  final String sectionId;
  final int weekday; // 1 Monday ... 5 Friday
  final int period; // 1..7
  final String subject;
  String facilitatorId;

  /// Set on today's slots when a substitute covers an absent facilitator.
  final String? coverFor;
}

class Substitution {
  Substitution({required this.day, required this.sectionId, required this.period, required this.absentId, required this.coverId});
  final String day;
  final String sectionId;
  final int period;
  final String absentId;
  final String coverId;
}

class FeeItem {
  FeeItem({required this.id, required this.studentId, required this.head, required this.label, required this.amount, required this.due, this.paid = 0});
  final String id;
  final String studentId;
  final String head; // School fee, Development, Enrichment program ...
  final String label; // "March school fee"
  final int amount;
  final DateTime due;
  int paid;
  int get owed => amount - paid;
}

enum ClaimStatus { claimed, confirmed, rejected }

/// A parent's payment proof. Accounts checks it on the website.
class PaymentClaim {
  PaymentClaim({
    required this.id,
    required this.studentId,
    required this.byId,
    required this.amount,
    this.journalNo,
    required this.paidOn,
    required this.sentAt,
    this.status = ClaimStatus.claimed,
    this.reason,
    this.receiptNo,
    this.note,
  });
  final String id;
  final String studentId;
  final String byId;
  final int amount;

  /// Optional for the parent. Accounts fills it in from the screenshot.
  String? journalNo;
  final DateTime paidOn;
  final DateTime sentAt;
  ClaimStatus status;
  String? reason;
  String? receiptNo;
  String? note;
}

class Receipt {
  Receipt({required this.no, required this.studentId, required this.amount, required this.method, required this.date, required this.lines});
  final String no;
  final String studentId;
  final int amount;
  final String method;
  final DateTime date;
  final List<String> lines;
}

enum HandIn { photo, tick, inClass }

extension HandInLabel on HandIn {
  String get label => switch (this) {
    HandIn.photo => 'Photo or file',
    HandIn.tick => 'Tick when done',
    HandIn.inClass => 'Checked in class',
  };
}

class Assignment {
  Assignment({
    required this.id,
    required this.sectionId,
    required this.subject,
    required this.facilitatorId,
    required this.title,
    required this.instructions,
    required this.due,
    required this.handIn,
    required this.setAt,
    this.attachment,
    this.maxMark,
  });
  final String id;
  final String sectionId;
  final String subject;
  final String facilitatorId;
  String title;
  String instructions;
  DateTime due;
  HandIn handIn;
  final DateTime setAt;
  String? attachment;
  int? maxMark;
}

enum SubStatus { notYet, submitted, ticked, inPerson }

class Submission {
  Submission({required this.assignmentId, required this.studentId, this.status = SubStatus.notYet});
  final String assignmentId;
  final String studentId;
  SubStatus status;
  DateTime? at;
  String? byId;
  String? note;
  int photos = 0;
  List<String> files = [];
  int? mark;
  String? comment;
  DateTime? markedAt;
}

enum DiaryKind { homework, classwork, note }

extension DiaryKindLabel on DiaryKind {
  String get label => switch (this) {
    DiaryKind.homework => 'Homework',
    DiaryKind.classwork => 'Taught',
    DiaryKind.note => 'Note',
  };
}

/// Homework as the facilitator fills it in: one form, wherever it is opened.
/// [how] is null when there is nothing to hand in.
class HomeworkDraft {
  const HomeworkDraft({required this.title, this.instructions = '', this.attachment, required this.due, this.how, this.maxMark});
  final String title;
  final String instructions;
  final String? attachment;
  final DateTime due;
  final HandIn? how;
  final int? maxMark;

  /// The homework line in the class diary.
  String get line => instructions.isEmpty ? title : '$title\n$instructions';
}

class DiaryEntry {
  DiaryEntry({
    required this.id,
    required this.sectionId,
    required this.day,
    required this.subject,
    required this.facilitatorId,
    required this.kind,
    required this.text,
    required this.at,
    this.forStudentId,
    this.period,
    this.assignmentId,
    this.homework,
  });
  final String id;

  /// Homework to hand in: this line and that assignment are the same homework,
  /// written once.
  final String? assignmentId;

  /// The details of homework with nothing to hand in.
  final HomeworkDraft? homework;
  final String sectionId;
  final String day;
  final String subject;

  /// The timetable period this line belongs to, so parents read it by class.
  final int? period;
  final String facilitatorId;
  final DiaryKind kind;
  String text;
  final DateTime at;

  /// A private note: only this student's family sees it.
  final String? forStudentId;
}

class DiarySignature {
  DiarySignature({required this.studentId, required this.day, required this.byId, required this.at, this.reply});
  final String studentId;
  final String day;
  final String byId;
  final DateTime at;
  String? reply;
}

class Term {
  Term({required this.id, required this.name, required this.year, required this.order, this.approved = false, this.open = false});
  final String id;
  final String name; // "Term 1"
  final int year;
  final int order;
  bool approved; // principal approved: marks locked, report card issued
  bool open; // marks are being entered
  String get label => '$name $year';
}

/// The school sets one unit test and one exam in each term, the same for every
/// class. Class tests are extra: a facilitator adds as many as they like for one
/// class and subject, and they do not count toward the report card.
enum AssessmentKind { unitTest, exam, classTest }

class Assessment {
  Assessment({required this.id, required this.termId, required this.kind, required this.name, required this.weight, required this.outOf, this.sectionId, this.subject, this.date});
  final String id;
  final String termId;
  final AssessmentKind kind;
  final String name; // "Unit test 1", "Mid-term exam", "Class test: fractions"
  final int weight; // percent of the term; 0 for a class test
  final int outOf;

  // Class tests only.
  final String? sectionId;
  final String? subject;
  final DateTime? date;
}

class Rubric {
  Rubric({required this.id, required this.name, required this.criteria, required this.levels});
  final String id;
  final String name;
  final List<String> criteria; // Understanding, Presentation, Teamwork
  final List<String> levels; // Beginning ... Excellent
}

/// Marks keyed by student, subject and assessment. Rubric levels keyed by
/// student, subject, term and criterion (index into [Rubric.levels]).
class MarkBook {
  final Map<String, int> marks = {}; // '$studentId|$subject|$assessmentId'
  final Map<String, int> rubric = {}; // '$studentId|$subject|$termId|$criterion'
  final Map<String, String> remarks = {}; // '$studentId|$termId'
  final Map<String, String> rubricComments = {}; // '$studentId|$subject|$termId'
  int? mark(String s, String subject, String a) => marks['$s|$subject|$a'];
  void setMark(String s, String subject, String a, int? v) => v == null ? marks.remove('$s|$subject|$a') : marks['$s|$subject|$a'] = v;
  int? level(String s, String subject, String t, String c) => rubric['$s|$subject|$t|$c'];
  void setLevel(String s, String subject, String t, String c, int v) => rubric['$s|$subject|$t|$c'] = v;
  String? rubricComment(String s, String subject, String t) => rubricComments['$s|$subject|$t'];
  void setRubricComment(String s, String subject, String t, String? v) => (v == null || v.trim().isEmpty) ? rubricComments.remove('$s|$subject|$t') : rubricComments['$s|$subject|$t'] = v.trim();
}

class Book {
  Book({required this.id, required this.title, required this.author, required this.copies});
  final String id;
  final String title;
  final String author;
  final List<String> copies; // accession numbers
}

class Loan {
  Loan({required this.id, required this.accession, required this.borrowerId, required this.borrowerIsStudent, required this.out, required this.due});
  final String id;
  final String accession;
  final String borrowerId; // student id or person id
  final bool borrowerIsStudent;
  final DateTime out;
  DateTime due;
  DateTime? returned;
  DateTime? remindedAt;
}

class Program {
  Program({
    required this.id,
    required this.schoolId,
    required this.name,
    required this.instructorId,
    required this.schedule,
    required this.classes,
    required this.places,
    required this.monthlyFee,
    required this.enrolledIds,
    required this.waitlistIds,
  });
  final String id;
  final String schoolId;
  final String name;
  final String instructorId;
  final String schedule; // "Wed and Fri, 15:30 to 16:30"
  final List<String> classes;
  final int places;
  final int monthlyFee;
  final List<String> enrolledIds;
  final List<String> waitlistIds;
  final Map<String, Map<String, bool>> sessions = {}; // dayKey to student id to present
}

enum RequestStatus { pending, approved, waitlisted, declined }

class ProgramRequest {
  ProgramRequest({required this.id, required this.programId, required this.studentId, required this.byId, required this.at, this.status = RequestStatus.pending});
  final String id;
  final String programId;
  final String studentId;
  final String byId;
  final DateTime at;
  RequestStatus status;
}

enum AppStatus { submitted, documentsMissing, approved, rejected, waitlisted }

extension AppStatusLabel on AppStatus {
  String get label => switch (this) {
    AppStatus.submitted => 'Submitted',
    AppStatus.documentsMissing => 'Documents missing',
    AppStatus.approved => 'Approved',
    AppStatus.rejected => 'Not offered a place',
    AppStatus.waitlisted => 'Waiting list',
  };
}

class Application {
  Application({
    required this.id,
    required this.schoolId,
    required this.parentId,
    required this.childName,
    required this.dob,
    required this.gender,
    required this.cls,
    required this.docs,
    required this.at,
    this.status = AppStatus.submitted,
    this.previousSchool,
  });
  final String id;
  final String schoolId;
  final String parentId;
  String childName;
  DateTime dob;
  String gender;
  String cls;
  final Map<String, bool> docs; // document name to uploaded
  final DateTime at;
  AppStatus status;
  String? previousSchool;
  final List<String> history = []; // "Mon 8 Mar: Submitted"
}

enum StaffMark { present, absent, leave }

class StaffDay {
  StaffDay({required this.personId, required this.day, required this.mark, this.inAt, this.byOffice = false});
  final String personId;
  final String day;
  StaffMark mark;
  DateTime? inAt;
  bool byOffice;
}

class LeaveType {
  LeaveType({required this.id, required this.name, required this.perYear, this.carriedForward = 0});
  final String id;
  final String name;
  final int perYear;
  final int carriedForward;
}

enum LeaveStatus { pending, approved, rejected, cancelled }

class LeaveRequest {
  LeaveRequest({
    required this.id,
    required this.schoolId,
    required this.personId,
    required this.typeId,
    required this.from,
    required this.to,
    required this.days,
    required this.reason,
    required this.at,
    this.status = LeaveStatus.pending,
  });
  final String id;
  final String schoolId;
  final String personId;
  final String typeId;
  final DateTime from;
  final DateTime to;
  final double days;
  final String reason;
  final DateTime at;
  LeaveStatus status;
  String? decidedById;
  String? decisionNote;
}

class PayLine {
  const PayLine(this.label, this.amount);
  final String label;
  final int amount;
}

class Payslip {
  Payslip({required this.id, required this.personId, required this.month, required this.earnings, required this.deductions, required this.paidOn, this.unpaidLeaveDays = 0});
  final String id;
  final String personId;
  final DateTime month; // first of the month
  final List<PayLine> earnings;
  final List<PayLine> deductions;
  final DateTime paidOn;
  final double unpaidLeaveDays;
  int get gross => earnings.fold(0, (a, l) => a + l.amount);
  int get totalDeductions => deductions.fold(0, (a, l) => a + l.amount);
  int get net => gross - totalDeductions;
}

enum AppraisalStage { selfReview, withReviewer, done }

class Appraisal {
  Appraisal({required this.id, required this.personId, required this.year, required this.criteria, required this.reviewerId, this.stage = AppraisalStage.selfReview});
  final String id;
  final String personId;
  final int year;
  final List<String> criteria;
  final String reviewerId;
  AppraisalStage stage;
  final Map<String, int> self = {}; // criterion to 1..5
  final Map<String, int> review = {};
  String selfComment = '';
  String reviewComment = '';
  String? finalRating; // "Very good"
}

enum BillStatus { pending, approved, rejected }

/// A supplier bill above the school's limit, waiting for the principal.
class Bill {
  Bill({
    required this.id,
    required this.schoolId,
    required this.supplier,
    required this.description,
    required this.amount,
    required this.date,
    required this.raisedById,
    required this.account,
    this.status = BillStatus.pending,
  });
  final String id;
  final String schoolId;
  final String supplier;
  final String description;
  final int amount;
  final DateTime date;
  final String raisedById;
  final String account; // expense account in the books
  BillStatus status;
  String? decisionNote;
}

/// A term's results for one section, waiting for the principal.
class ResultsApproval {
  ResultsApproval({required this.id, required this.sectionId, required this.termId, required this.submittedById, required this.at, this.approved = false});
  final String id;
  final String sectionId;
  final String termId;
  final String submittedById;
  final DateTime at;
  bool approved;
  String? returnedNote;
}

/// The principal's reminder to classes with no roll call on a day.
class RollCallReminder {
  RollCallReminder({required this.day, required this.at, required this.sectionIds});
  final String day;
  final DateTime at;
  final Set<String> sectionIds;
}

enum ChildLeaveReason { sick, family, other }

extension ChildLeaveReasonLabel on ChildLeaveReason {
  String get label => switch (this) {
    ChildLeaveReason.sick => 'Sick',
    ChildLeaveReason.family => 'Family',
    ChildLeaveReason.other => 'Other',
  };
}

enum ChildLeaveStatus { asked, accepted, declined }

extension ChildLeaveStatusLabel on ChildLeaveStatus {
  String get label => switch (this) {
    ChildLeaveStatus.asked => 'Asked',
    ChildLeaveStatus.accepted => 'Accepted',
    ChildLeaveStatus.declined => 'Declined',
  };
}

/// Leave a parent asks for a child. The class facilitator accepts or declines.
class ChildLeave {
  ChildLeave({
    required this.id,
    required this.studentId,
    required this.byId,
    required this.from,
    required this.to,
    required this.reason,
    required this.at,
    this.note,
    this.status = ChildLeaveStatus.asked,
  });
  final String id;
  final String studentId;
  final String byId;
  final DateTime from;
  final DateTime to;
  final ChildLeaveReason reason;
  final String? note;
  final DateTime at;
  ChildLeaveStatus status;
  String? answeredById;
  DateTime? answeredAt;

  bool covers(DateTime day) => !day.isBefore(from) && !day.isAfter(to);

  /// "Sick: fever since last night".
  String get why => note == null ? reason.label : '${reason.label}: $note';
}

enum GuardianRequestStatus { waiting, added, declined }

/// A parent asks the school office to add another parent to a child.
class GuardianRequest {
  GuardianRequest({
    required this.id,
    required this.studentId,
    required this.byId,
    required this.relation,
    required this.name,
    required this.phone,
    required this.email,
    required this.at,
    this.status = GuardianRequestStatus.waiting,
  });
  final String id;
  final String studentId;
  final String byId;
  final Relation relation;
  final String name;
  final String phone;
  final String email;
  final DateTime at;
  GuardianRequestStatus status;

  /// The person linked when the office added them.
  String? personId;
}

/// A screen a notification opens on top of its section.
enum NotifScreen {
  /// An admission application; [NotifTarget.refId] is the application id.
  application,
}

/// A part of the app a person opens from a button on Home. The key is stable:
/// notifications, `SECTION=` and the tests name sections by it, never by
/// position. Each belongs to one role; Home shows a role's sections as a group.
enum HomeSection {
  parentOverview(Role.parent),
  parentFees(Role.parent),
  parentWork(Role.parent),
  parentResults(Role.parent),
  parentAttendance(Role.parent),
  parentTimetable(Role.parent),
  parentLibrary(Role.parent),
  parentPrograms(Role.parent),
  parentGuardians(Role.parent),
  parentDiscipline(Role.parent),
  parentAdmissions(Role.parent),
  studentToday(Role.student),
  studentWork(Role.student),
  studentTimetable(Role.student),
  studentResults(Role.student),
  studentLibrary(Role.student),
  studentDiscipline(Role.student),
  facilitatorToday(Role.facilitator),
  facilitatorAttendance(Role.facilitator),
  facilitatorDiary(Role.facilitator),
  facilitatorWork(Role.facilitator),
  facilitatorMarks(Role.facilitator),
  facilitatorDiscipline(Role.facilitator),
  principalToday(Role.principal),
  principalApprovals(Role.principal),
  principalReports(Role.principal),
  librarianScan(Role.librarian),
  librarianOverdue(Role.librarian),
  librarianBooks(Role.librarian),
  staffCheckIn(Role.staff),
  staffLeave(Role.staff),
  staffPayslips(Role.staff),
  staffAppraisal(Role.staff),
  staffLibrary(Role.staff);

  const HomeSection(this.role);
  final Role role;
}

/// Where tapping a notification goes: a section, and optionally a screen
/// pushed on top of it. A parent's notice about one child opens the section
/// with that child picked (see [AppNotification.studentId]).
class NotifTarget {
  const NotifTarget(this.section, {this.refId, this.screen});
  final HomeSection section;
  final String? refId;
  final NotifScreen? screen;
  Role get role => section.role;
}

class AppNotification {
  AppNotification({
    required this.id,
    required this.personId,
    required this.schoolId,
    required this.title,
    required this.body,
    required this.at,
    required this.kind,
    this.target,
    this.read = false,
    this.email = false,
    this.studentId,
  });
  final String id;
  final String personId;
  final String schoolId;
  final String title;
  final String body;
  final DateTime at;
  final String kind; // absence, attendance, fee, assignment, mark, diary, library, admission, payslip, leave, approval, program, family
  final NotifTarget? target;
  bool read;

  /// Also sent by email (fee reminders), so parents without the app are
  /// reached. The pilot school sends no SMS.
  final bool email;

  /// The child the notice is about, when the sender knows it. A parent of
  /// several children sees it as a tag, and opening it picks that child.
  final String? studentId;
}

enum Severity { minor, serious }

/// One entry in a student's discipline record. Recorded by staff; the family
/// sees it in the app and can acknowledge it with a reply.
class DisciplineRecord {
  DisciplineRecord({
    required this.id,
    required this.studentId,
    required this.date,
    required this.category,
    required this.description,
    required this.action,
    required this.severity,
    required this.recordedById,
    required this.at,
  });
  final String id;
  final String studentId;
  final DateTime date;
  final String category;
  final String description;
  final String action; // what the school did
  final Severity severity;
  final String recordedById;
  final DateTime at;
  DateTime? acknowledgedAt;
  String? acknowledgedById;
  String? parentReply;
}
