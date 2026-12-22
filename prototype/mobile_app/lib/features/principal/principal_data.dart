import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../staff/staff_data.dart';

/// One section's roll call for a day: counts, or null when not taken.
typedef DayCount = ({int present, int absent, int leave, int total});

/// School-wide views and the principal's approvals.
extension PrincipalData on ProtoStore {
  List<Section> sectionsHere() => sections.where((x) => x.schoolId == schoolId).toList()..sort((a, b) => ProtoStore.classOrder.indexOf(a.cls).compareTo(ProtoStore.classOrder.indexOf(b.cls)));

  List<Student> studentsHere() => students.where((x) => x.schoolId == schoolId).toList();

  /// A roll call the school has received. One saved on a phone offline has
  /// not reached the school yet, so it counts as not taken.
  RollCall? receivedRollCall(String sectionId, String day) {
    final r = rollCall(sectionId, day);
    return r != null && r.synced ? r : null;
  }

  DayCount? sectionDay(String sectionId, String day) {
    final r = receivedRollCall(sectionId, day);
    if (r == null) return null;
    final total = studentsIn(sectionId).length;
    final absent = r.marks.values.where((m) => m.mark == Mark.absent).length;
    final leave = r.marks.values.where((m) => m.mark == Mark.leave).length;
    return (present: total - absent - leave, absent: absent, leave: leave, total: total);
  }

  // ---- roll-call board ------------------------------------------------------------
  /// Classes here with no roll call today.
  List<Section> rollCallMissing() => sectionsHere().where((x) => receivedRollCall(x.id, todayKey) == null).toList();

  /// Who takes the roll call of each class in [rollCallMissing], once each
  /// (a stand-in for a class facilitator on leave). Never the person reminding.
  List<String> rollCallLate() => rollCallMissing().map((x) => rollCallTaker(x.id)).where((id) => id != meId).toSet().toList();

  /// True when today's reminder already went to every class still missing.
  /// A new day, or a class missing that was not reminded, opens the button again.
  bool get rollCallRemindedForNow {
    final r = rollCallReminder;
    if (r == null || r.day != todayKey) return false;
    return rollCallMissing().every((x) => r.sectionIds.contains(x.id));
  }

  /// Reminds only whoever takes a roll call still missing today.
  void remindRollCall() {
    final missing = rollCallMissing();
    if (missing.isEmpty) return;
    for (final sec in missing) {
      final who = rollCallTaker(sec.id);
      if (who == meId) continue;
      notify(
        [who],
        schoolId: sec.schoolId,
        title: 'Roll call not taken yet',
        body: '${sec.label} has no roll call for ${fmtDay(now)}. Please take it now. Reminder from ${me.name}.',
        kind: 'attendance',
        target: NotifTarget(HomeSection.facilitatorAttendance, refId: sec.id),
      );
    }
    rollCallReminder = RollCallReminder(day: todayKey, at: now, sectionIds: missing.map((x) => x.id).toSet());
    commit();
  }

  /// Weekdays from the first of this month to today.
  List<DateTime> schoolDaysThisMonth() => [
    for (var d = DateTime(today.year, today.month); !d.isAfter(today); d = d.add(const Duration(days: 1)))
      if (d.weekday <= 5) d,
  ];

  /// The weekday before today.
  DateTime get lastSchoolDay {
    var d = today.subtract(const Duration(days: 1));
    while (d.weekday > 5) {
      d = d.subtract(const Duration(days: 1));
    }
    return d;
  }

  /// Present share for a section over this month's roll calls.
  double? sectionMonthRate(String sectionId) {
    var p = 0, t = 0;
    for (final d in schoolDaysThisMonth()) {
      final c = sectionDay(sectionId, dayKey(d));
      if (c == null) continue;
      p += c.present;
      t += c.total;
    }
    return t == 0 ? null : p / t;
  }

  /// Families who signed a section's diary for a day; null with no diary that day.
  ({int signed, int total})? diaryRate(String sectionId, String day) {
    if (diaryForSection(sectionId, day).isEmpty) return null;
    final list = studentsIn(sectionId);
    return (signed: list.where((st) => signature(st.id, day) != null).length, total: list.length);
  }

  /// Released diary days across the school, newest first.
  List<String> diaryDaysHere({int max = 5}) {
    final ids = sectionsHere().map((x) => x.id).toSet();
    final days = diary.where((e) => ids.contains(e.sectionId) && diaryReleased(e.day)).map((e) => e.day).toSet().toList()..sort((a, b) => b.compareTo(a));
    return days.take(max).toList();
  }

  // ---- staff today -----------------------------------------------------------
  /// Staff on leave today: approved leave, or marked on leave.
  bool staffOnLeave(String personId, DateTime day) => isOnLeave(personId, schoolId!, day);

  // ---- approvals ----------------------------------------------------------------
  List<LeaveRequest> pendingLeave() => leaveRequests.where((r) => r.schoolId == schoolId && r.status == LeaveStatus.pending).toList()..sort((a, b) => a.from.compareTo(b.from));
  List<Bill> pendingBills() => bills.where((b) => b.schoolId == schoolId && b.status == BillStatus.pending).toList()..sort((a, b) => a.date.compareTo(b.date));
  List<ResultsApproval> pendingResults() =>
      resultsApprovals.where((r) => section(r.sectionId).schoolId == schoolId && !r.approved && r.returnedNote == null).toList()..sort((a, b) => a.at.compareTo(b.at));

  void decideLeave(String id, {required bool approve, String? note}) {
    final r = leaveRequests.firstWhere((r) => r.id == id);
    r.status = approve ? LeaveStatus.approved : LeaveStatus.rejected;
    r.decidedById = meId;
    r.decisionNote = (note?.trim().isEmpty ?? true) ? null : note!.trim();
    // Approved leave that covers today shows on today's staff attendance.
    if (approve && !today.isBefore(r.from) && !today.isAfter(r.to)) {
      final d = staffDay(r.personId, todayKey);
      if (d == null) {
        staffDays.add(StaffDay(personId: r.personId, day: todayKey, mark: StaffMark.leave));
      } else if (d.mark != StaffMark.present) {
        d.mark = StaffMark.leave;
      }
    }
    final type = leaveType(r.typeId).name.toLowerCase();
    notify(
      [r.personId],
      schoolId: r.schoolId,
      title: approve ? 'Leave approved' : 'Leave not approved',
      body:
          '${leaveType(r.typeId).name} for ${fmtRange(r.from, r.to)} (${fmtDays(r.days)}) was ${approve ? 'approved' : 'not approved'} by ${me.name}.'
          '${r.decisionNote == null ? '' : ' Note: ${r.decisionNote}'}${approve ? '' : ' Your $type balance is unchanged.'}',
      kind: 'leave',
      target: const NotifTarget(HomeSection.staffLeave),
    );
    commit();
  }

  void decideBill(String id, {required bool approve, String? note}) {
    final b = bills.firstWhere((b) => b.id == id);
    b.status = approve ? BillStatus.approved : BillStatus.rejected;
    b.decisionNote = (note?.trim().isEmpty ?? true) ? null : note!.trim();
    notify(
      [b.raisedById],
      schoolId: b.schoolId,
      title: approve ? 'Bill approved' : 'Bill not approved',
      body: '${b.supplier}, ${nu(b.amount)}: ${approve ? 'approved for payment' : 'not approved'} by ${me.name}.${b.decisionNote == null ? '' : ' Note: ${b.decisionNote}'}',
      kind: 'approval',
    );
    commit();
  }

  /// Approves a section's term results: marks lock and report cards go out.
  void approveResults(String id) {
    final r = resultsApprovals.firstWhere((r) => r.id == id);
    r.approved = true;
    final sec = section(r.sectionId);
    final t = term(r.termId);
    final list = studentsIn(sec.id);
    for (final st in list) {
      notify(
        st.guardianIds,
        schoolId: sec.schoolId,
        title: 'Report card ready',
        body: '${st.name}\'s ${t.label} report card is ready.',
        kind: 'mark',
        target: const NotifTarget(HomeSection.parentResults),
        studentId: st.id,
      );
      if (st.loginPersonId != null) {
        notify(
          [st.loginPersonId!],
          schoolId: sec.schoolId,
          title: 'Report card ready',
          body: 'Your ${t.label} report card is ready.',
          kind: 'mark',
          target: const NotifTarget(HomeSection.studentResults),
          studentId: st.id,
        );
      }
    }
    notify(
      [r.submittedById],
      schoolId: sec.schoolId,
      title: 'Results approved',
      body: '${sec.label} ${t.label} results are approved. Marks are locked.',
      kind: 'approval',
      target: const NotifTarget(HomeSection.facilitatorMarks),
    );
    commit();
  }

  void returnResults(String id, String note) {
    final r = resultsApprovals.firstWhere((r) => r.id == id);
    r.returnedNote = note.trim();
    final sec = section(r.sectionId);
    notify(
      [r.submittedById],
      schoolId: sec.schoolId,
      title: 'Results returned',
      body: '${sec.label} ${term(r.termId).label} results came back from ${me.name}: ${r.returnedNote}',
      kind: 'approval',
      target: const NotifTarget(HomeSection.facilitatorMarks),
    );
    commit();
  }

  // ---- results ----------------------------------------------------------------------
  /// Class average per subject for a term.
  Map<String, double> subjectAverages(String sectionId, String termId) {
    final out = <String, double>{};
    for (final sj in subjectsFor(sectionId)) {
      final ps = studentsIn(sectionId).map((st) => subjectPercent(st.id, sj, termId)).whereType<double>().toList();
      if (ps.isNotEmpty) out[sj] = ps.reduce((a, b) => a + b) / ps.length;
    }
    return out;
  }

  double? classAverage(String sectionId, String termId) {
    final ps = studentsIn(sectionId).map((st) => termPercent(st.id, termId)).whereType<double>().toList();
    return ps.isEmpty ? null : ps.reduce((a, b) => a + b) / ps.length;
  }

  /// Students whose term percentage is below 50, lowest first.
  List<(Student, double)> below50(String sectionId, String termId) {
    final out = <(Student, double)>[];
    for (final st in studentsIn(sectionId)) {
      final p = termPercent(st.id, termId);
      if (p != null && p < 50) out.add((st, p));
    }
    return out..sort((a, b) => a.$2.compareTo(b.$2));
  }
}

String pct(double r) => '${(r * 100).round()}%';
