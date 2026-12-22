import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';

/// Labels for the 1 to 5 appraisal scale.
const ratingLabels = {1: 'Needs support', 2: 'Developing', 3: 'Good', 4: 'Very good', 5: 'Excellent'};

/// Errors on the leave request form, one per field. Empty when it can be sent.
class LeaveErrors {
  String? dates;
  String? days;
  String? reason;
  bool get isEmpty => dates == null && days == null && reason == null;
}

/// Staff actions for every employee: own attendance, leave, payslips, appraisal.
extension StaffData on ProtoStore {
  StaffDay? myDayToday() => staffDay(meId!, todayKey);

  /// Books the signed-in staff member has borrowed from the library, due first.
  List<Loan> myStaffLoans() => loansOf(meId!).where((l) => !l.borrowerIsStudent).toList();

  /// Marks the signed-in person present today, at the current time.
  void checkIn() {
    final d = myDayToday();
    if (d != null) return;
    staffDays.add(StaffDay(personId: meId!, day: todayKey, mark: StaffMark.present, inAt: now));
    commit();
  }

  /// Leave days a request takes: school days only, a half day when asked.
  double leaveDays(DateTime from, DateTime to, {bool halfDay = false}) {
    final n = schoolDaysBetween(from, to);
    if (halfDay && sameDay(from, to) && n == 1) return 0.5;
    return n.toDouble();
  }

  /// Checks a leave request. A pure check: nothing is saved.
  LeaveErrors leaveErrors({required String personId, required String typeId, required DateTime from, required DateTime to, bool halfDay = false, required String reason}) {
    final e = LeaveErrors();
    final f = dateOnly(from), t = dateOnly(to);
    if (t.isBefore(f)) {
      e.dates = 'The last day is before the first day.';
    } else if (schoolDaysBetween(f, t) == 0) {
      e.dates = 'These dates fall on a weekend. Weekends are not counted as leave.';
    } else {
      final clash = leaveRequests
          .where((r) => r.personId == personId && (r.status == LeaveStatus.pending || r.status == LeaveStatus.approved) && !t.isBefore(dateOnly(r.from)) && !f.isAfter(dateOnly(r.to)))
          .firstOrNull;
      if (clash != null) {
        e.dates = 'You already have ${clash.status == LeaveStatus.pending ? 'a pending' : 'approved'} request for ${fmtRange(clash.from, clash.to)}.';
      } else {
        final days = leaveDays(f, t, halfDay: halfDay);
        final b = leaveBalance(personId, typeId);
        final free = b.left - b.pending;
        if (days > free) {
          e.days =
              'This is ${fmtDays(days)}, but you have ${fmtDays(free < 0 ? 0 : free)} of ${leaveType(typeId).name.toLowerCase()} left'
              '${b.pending > 0 ? ' after your pending requests' : ''}.';
        }
      }
    }
    if (reason.trim().isEmpty) e.reason = 'Please give a short reason.';
    return e;
  }

  /// Sends a leave request to the principal. Returns the request.
  LeaveRequest requestLeave({required String typeId, required DateTime from, required DateTime to, bool halfDay = false, required String reason}) {
    final days = leaveDays(from, to, halfDay: halfDay);
    final r = LeaveRequest(id: newId('lv'), schoolId: schoolId!, personId: meId!, typeId: typeId, from: dateOnly(from), to: dateOnly(to), days: days, reason: reason.trim(), at: now);
    leaveRequests.add(r);
    final principal = principalAt(schoolId!);
    if (principal != null) {
      notify(
        [principal.id],
        schoolId: schoolId!,
        title: 'Leave request',
        body: '${me.name} asked for ${fmtDays(days)} of ${leaveType(typeId).name.toLowerCase()}, ${fmtRange(r.from, r.to)}.',
        kind: 'leave',
        target: const NotifTarget(HomeSection.principalApprovals),
      );
    }
    commit();
    return r;
  }

  void cancelLeave(String id) {
    final r = leaveRequests.firstWhere((r) => r.id == id);
    if (r.status != LeaveStatus.pending) return;
    r.status = LeaveStatus.cancelled;
    commit();
  }

  List<LeaveRequest> myLeaveRequests() => leaveRequests.where((r) => r.personId == meId && r.schoolId == schoolId).toList()..sort((a, b) => b.from.compareTo(a.from));

  List<Payslip> payslipsOf(String personId) => payslips.where((p) => p.personId == personId).toList()..sort((a, b) => b.month.compareTo(a.month));

  List<Appraisal> appraisalsOf(String personId) => appraisals.where((a) => a.personId == personId).toList()..sort((a, b) => b.year.compareTo(a.year));

  /// Sends the self review to the reviewer.
  void submitSelfReview(String appraisalId, Map<String, int> ratings, String comment) {
    final a = appraisals.firstWhere((a) => a.id == appraisalId);
    a.self
      ..clear()
      ..addAll(ratings);
    a.selfComment = comment.trim();
    a.stage = AppraisalStage.withReviewer;
    notify([a.reviewerId], schoolId: schoolId!, title: 'Self review sent', body: '${person(a.personId).name} sent their ${a.year} self review. Review it on the website.', kind: 'approval');
    commit();
  }
}

/// "1 day", "2.5 days", "half a day".
String fmtDays(double d) {
  if (d == 0.5) return 'half a day';
  final s = d == d.roundToDouble() ? d.round().toString() : d.toString();
  return '$s ${d == 1 ? 'day' : 'days'}';
}

/// Number without a trailing ".0".
String fmtNum(double d) => d == d.roundToDouble() ? d.round().toString() : d.toString();
