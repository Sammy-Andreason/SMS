import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import '../staff/leave_tab.dart';
import '../staff/staff_data.dart';
import 'principal_data.dart';

/// Leave, bills and term results waiting for the principal, and what was decided.
class ApprovalsTab extends StatefulWidget {
  const ApprovalsTab({super.key});
  @override
  State<ApprovalsTab> createState() => _ApprovalsTabState();
}

class _ApprovalsTabState extends State<ApprovalsTab> {
  bool _history = false;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final leave = s.pendingLeave(), bills = s.pendingBills(), results = s.pendingResults();
    return TabBody(
      children: [
        SegmentedButton<bool>(
          segments: [
            ButtonSegment(value: false, label: Text('Waiting (${leave.length + bills.length + results.length})')),
            const ButtonSegment(value: true, label: Text('Decided')),
          ],
          selected: {_history},
          showSelectedIcon: false,
          onSelectionChanged: (v) => setState(() => _history = v.first),
        ),
        if (_history)
          ..._decided(s)
        else ...[
          if (leave.isEmpty && bills.isEmpty && results.isEmpty) const EmptyState('Nothing is waiting for you', icon: Icons.task_alt),
          if (leave.isNotEmpty) SectionHeader('Leave requests (${leave.length})'),
          for (final r in leave) _LeaveTile(request: r),
          if (bills.isNotEmpty) SectionHeader('Bills (${bills.length})', subtitle: 'Above ${nu(s.school.expenseApprovalLimit)} needs your approval'),
          for (final b in bills) _BillTile(bill: b),
          if (results.isNotEmpty) SectionHeader('Term results (${results.length})', subtitle: 'Approving locks the marks and sends report cards'),
          for (final r in results) _ResultsTile(approval: r),
        ],
      ],
    );
  }

  List<Widget> _decided(ProtoStore s) {
    final leave = s.leaveRequests.where((r) => r.schoolId == s.schoolId && (r.status == LeaveStatus.approved || r.status == LeaveStatus.rejected)).toList()..sort((a, b) => b.at.compareTo(a.at));
    final bills = s.bills.where((b) => b.schoolId == s.schoolId && b.status != BillStatus.pending).toList()..sort((a, b) => b.date.compareTo(a.date));
    final results = s.resultsApprovals.where((r) => s.section(r.sectionId).schoolId == s.schoolId && (r.approved || r.returnedNote != null)).toList();
    if (leave.isEmpty && bills.isEmpty && results.isEmpty) return const [EmptyState('No decisions yet', icon: Icons.history)];
    return [
      if (results.isNotEmpty) ...[
        const SectionHeader('Term results'),
        ListCard([
          for (final r in results)
            RowTile(
              title: '${s.section(r.sectionId).label}, ${s.term(r.termId).label}',
              subtitle: r.approved ? 'Approved. Report cards sent.' : 'Returned: ${r.returnedNote}',
              trailing: r.approved ? const Pill('Approved', tone: Tone.good) : const Pill('Returned', tone: Tone.warn),
            ),
        ]),
      ],
      if (bills.isNotEmpty) ...[
        const SectionHeader('Bills'),
        ListCard([
          for (final b in bills)
            RowTile(
              title: '${b.supplier}, ${nu(b.amount)}',
              subtitle: '${b.description}${b.decisionNote == null ? '' : '\nNote: ${b.decisionNote}'}',
              trailing: b.status == BillStatus.approved ? const Pill('Approved', tone: Tone.good) : const Pill('Not approved', tone: Tone.bad),
            ),
        ]),
      ],
      if (leave.isNotEmpty) ...[const SectionHeader('Leave'), for (final r in leave) _LeaveHistory(request: r)],
    ];
  }
}

class _LeaveHistory extends StatelessWidget {
  const _LeaveHistory({required this.request});
  final LeaveRequest request;
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Padding(
          padding: const EdgeInsets.only(bottom: 4, left: 2),
          child: Text(s.person(request.personId).name, style: const TextStyle(fontWeight: FontWeight.w700)),
        ),
        LeaveRequestCard(request: request),
      ],
    );
  }
}

class _LeaveTile extends StatelessWidget {
  const _LeaveTile({required this.request});
  final LeaveRequest request;
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final r = request;
    final p = s.person(r.personId);
    return ProtoCard(
      key: Key('leave-${r.id}'),
      onTap: () => push(context, LeaveDecisionScreen(requestId: r.id)),
      child: Row(
        children: [
          Avatar(p.name, size: 38),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(p.name, style: const TextStyle(fontWeight: FontWeight.w700)),
                Text('${s.leaveType(r.typeId).name}, ${fmtDays(r.days)}', style: const TextStyle(fontSize: 14)),
                Muted(fmtRange(r.from, r.to), size: 12),
              ],
            ),
          ),
          const Icon(Icons.chevron_right, color: AppColors.muted),
        ],
      ),
    );
  }
}

class _BillTile extends StatelessWidget {
  const _BillTile({required this.bill});
  final Bill bill;
  @override
  Widget build(BuildContext context) => ProtoCard(
    key: Key('bill-${bill.id}'),
    onTap: () => push(context, BillDecisionScreen(billId: bill.id)),
    child: Row(
      children: [
        const Icon(Icons.receipt_outlined, color: AppColors.accent),
        const SizedBox(width: 12),
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(bill.supplier, style: const TextStyle(fontWeight: FontWeight.w700)),
              Muted(bill.description, size: 12, maxLines: 2),
            ],
          ),
        ),
        const SizedBox(width: 8),
        Text(nu(bill.amount), style: const TextStyle(fontWeight: FontWeight.w700)),
      ],
    ),
  );
}

class _ResultsTile extends StatelessWidget {
  const _ResultsTile({required this.approval});
  final ResultsApproval approval;
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    return ProtoCard(
      key: Key('results-${approval.id}'),
      onTap: () => push(context, ResultsDecisionScreen(approvalId: approval.id)),
      child: Row(
        children: [
          const Icon(Icons.grading_outlined, color: AppColors.accent),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text('${s.section(approval.sectionId).label}, ${s.term(approval.termId).label}', style: const TextStyle(fontWeight: FontWeight.w700)),
                Muted('Sent by ${s.person(approval.submittedById).name}, ${fmtDayTime(approval.at)}', size: 12),
              ],
            ),
          ),
          const Icon(Icons.chevron_right, color: AppColors.muted),
        ],
      ),
    );
  }
}

/// Approve and Reject (or Return) buttons for a decision screen.
class _DecisionBar extends StatelessWidget {
  const _DecisionBar({required this.onApprove, required this.onReject, this.rejectLabel = 'Reject'});
  final VoidCallback onApprove;
  final VoidCallback onReject;
  final String rejectLabel;
  @override
  Widget build(BuildContext context) => Row(
    children: [
      Expanded(
        child: OutlinedButton(
          key: const Key('decide-reject'),
          style: OutlinedButton.styleFrom(foregroundColor: AppColors.bad),
          onPressed: onReject,
          child: Text(rejectLabel),
        ),
      ),
      const SizedBox(width: 10),
      Expanded(
        child: FilledButton(key: const Key('decide-approve'), onPressed: onApprove, child: const Text('Approve')),
      ),
    ],
  );
}

Widget _doneNote(String text, Tone tone) => Note(text, tone: tone, icon: Icons.check_circle_outline);

class LeaveDecisionScreen extends StatelessWidget {
  const LeaveDecisionScreen({super.key, required this.requestId});
  final String requestId;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final r = s.leaveRequests.firstWhere((x) => x.id == requestId);
    final p = s.person(r.personId);
    final b = s.leaveBalance(r.personId, r.typeId);
    final pending = r.status == LeaveStatus.pending;
    final others = s.onLeave(r.schoolId, r.from).where((x) => x.personId != r.personId).map((x) => s.person(x.personId).name).toList();
    return ProtoPage(
      title: 'Leave request',
      stage: 2,
      bottom: pending
          ? _DecisionBar(
              onApprove: () async {
                if (!needOnline(context)) return;
                final st = context.storeRead;
                final note = await textSheet(context, title: 'Approve leave', label: 'Note to ${firstName(p.name)} (optional)', confirm: 'Confirm approval', required: false);
                if (note == null) return;
                st.decideLeave(r.id, approve: true, note: note);
                if (context.mounted) {
                  Navigator.pop(context);
                  toast(context, 'Approved. ${firstName(p.name)} is notified.');
                }
              },
              onReject: () async {
                if (!needOnline(context)) return;
                final st = context.storeRead;
                final note = await textSheet(context, title: 'Reject leave', label: 'Reason, sent to ${firstName(p.name)}', confirm: 'Reject request');
                if (note == null) return;
                st.decideLeave(r.id, approve: false, note: note);
                if (context.mounted) {
                  Navigator.pop(context);
                  toast(context, 'Rejected. ${firstName(p.name)} is notified.');
                }
              },
            )
          : null,
      children: [
        Row(
          children: [
            Avatar(p.name, size: 46),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(p.name, style: display(18)),
                  Muted(p.position ?? 'Staff'),
                ],
              ),
            ),
          ],
        ),
        if (!pending) _doneNote('Decided: ${r.status == LeaveStatus.approved ? 'approved' : r.status.name}.', Tone.good),
        ProtoCard(child: Column(children: [KV('Type', s.leaveType(r.typeId).name), KV('Dates', fmtRange(r.from, r.to)), KV('Days', fmtDays(r.days)), KV('Asked on', fmtDayTime(r.at))])),
        ProtoCard(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [const Eyebrow('Reason'), const SizedBox(height: 4), Text(r.reason)]),
        ),
        ProtoCard(
          child: Column(
            children: [
              Align(alignment: Alignment.centerLeft, child: Eyebrow('${s.leaveType(r.typeId).name} balance')),
              const SizedBox(height: 4),
              KV('Entitled this year', '${b.entitled} days'),
              KV('Used', fmtNum(b.used)),
              KV('Waiting, incl. this one', fmtNum(b.pending)),
              KV('Left if approved', fmtNum(b.left - (pending ? r.days : 0)), bold: true),
            ],
          ),
        ),
        if (others.isNotEmpty) Note('Also on leave on ${fmtDay(r.from)}: ${others.join(', ')}.', tone: Tone.warn),
        if (p.roles[r.schoolId]?.contains(Role.facilitator) ?? false) const Muted('Approved leave goes to substitute planning on the website.', size: 12),
      ],
    );
  }
}

class BillDecisionScreen extends StatelessWidget {
  const BillDecisionScreen({super.key, required this.billId});
  final String billId;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final b = s.bills.firstWhere((x) => x.id == billId);
    final pending = b.status == BillStatus.pending;
    return ProtoPage(
      title: 'Bill',
      stage: 2,
      bottom: pending
          ? _DecisionBar(
              onApprove: () async {
                if (!needOnline(context)) return;
                final st = context.storeRead;
                final note = await textSheet(context, title: 'Approve ${nu(b.amount)}?', label: 'Note to accounts (optional)', confirm: 'Confirm approval', required: false);
                if (note == null) return;
                st.decideBill(b.id, approve: true, note: note);
                if (context.mounted) {
                  Navigator.pop(context);
                  toast(context, 'Bill approved. Accounts can pay it.');
                }
              },
              onReject: () async {
                if (!needOnline(context)) return;
                final st = context.storeRead;
                final note = await textSheet(context, title: 'Reject this bill', label: 'Reason, sent to accounts', confirm: 'Reject bill');
                if (note == null) return;
                st.decideBill(b.id, approve: false, note: note);
                if (context.mounted) {
                  Navigator.pop(context);
                  toast(context, 'Bill rejected. Accounts is notified.');
                }
              },
            )
          : null,
      children: [
        Text(nu(b.amount), style: display(28)),
        Text(b.supplier, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 16)),
        if (!pending) _doneNote(b.status == BillStatus.approved ? 'Approved.' : 'Not approved.', b.status == BillStatus.approved ? Tone.good : Tone.bad),
        ProtoCard(child: Column(children: [KV('What for', b.description), KV('Bill date', fmtDay(b.date)), KV('Expense account', b.account), KV('Raised by', s.person(b.raisedById).name)])),
        const PhotoPlaceholder(label: 'Photo of the bill', width: double.infinity, height: 160, icon: Icons.receipt_long_outlined),
        Muted('Bills above ${nu(s.school.expenseApprovalLimit)} need your approval before accounts pays them. The limit is set by the school.', size: 12),
      ],
    );
  }
}

class ResultsDecisionScreen extends StatelessWidget {
  const ResultsDecisionScreen({super.key, required this.approvalId});
  final String approvalId;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final r = s.resultsApprovals.firstWhere((x) => x.id == approvalId);
    final sec = s.section(r.sectionId);
    final t = s.term(r.termId);
    final avgs = s.subjectAverages(sec.id, t.id);
    final low = s.below50(sec.id, t.id);
    final avg = s.classAverage(sec.id, t.id);
    final pending = !r.approved && r.returnedNote == null;
    final submitter = s.person(r.submittedById);
    return ProtoPage(
      title: '${sec.label} results',
      stage: 4,
      bottom: pending
          ? _DecisionBar(
              rejectLabel: 'Return',
              onApprove: () async {
                if (!needOnline(context)) return;
                final st = context.storeRead;
                final ok = await confirmSheet(
                  context,
                  title: 'Approve ${sec.label}, ${t.label}?',
                  body: 'Marks are locked and report cards go to ${plural(s.studentsIn(sec.id).length, 'family', 'families')} in the app.',
                  confirm: 'Approve and send report cards',
                );
                if (!ok) return;
                st.approveResults(r.id);
                if (context.mounted) {
                  Navigator.pop(context);
                  toast(context, '${sec.label} report cards sent.');
                }
              },
              onReject: () async {
                if (!needOnline(context)) return;
                final st = context.storeRead;
                final note = await textSheet(context, title: 'Return to ${firstName(submitter.name)}', label: 'What needs fixing', confirm: 'Return results');
                if (note == null) return;
                st.returnResults(r.id, note);
                if (context.mounted) {
                  Navigator.pop(context);
                  toast(context, 'Returned to ${submitter.name}.');
                }
              },
            )
          : null,
      children: [
        Muted('${t.label} · sent by ${submitter.name}, ${fmtDayTime(r.at)}'),
        if (r.approved) _doneNote('Approved. Report cards are out.', Tone.good),
        if (r.returnedNote != null) Note('Returned: ${r.returnedNote}', tone: Tone.warn),
        StatRow([
          StatTile(value: avg == null ? 'None' : '${avg.round()}%', label: 'Class average'),
          StatTile(value: '${s.studentsIn(sec.id).length}', label: 'Students'),
          StatTile(value: '${low.length}', label: 'Below 50%', tone: low.isEmpty ? Tone.good : Tone.bad),
        ]),
        const SectionHeader('Class average by subject'),
        ProtoCard(
          child: avgs.isEmpty
              ? const Muted('No marks entered for this term.')
              : Column(
                  children: [
                    for (final e in avgs.entries)
                      Padding(
                        padding: const EdgeInsets.symmetric(vertical: 5),
                        child: Row(
                          children: [
                            Expanded(flex: 5, child: Text(e.key, overflow: TextOverflow.ellipsis)),
                            Expanded(
                              flex: 4,
                              child: Container(
                                height: 8,
                                decoration: BoxDecoration(color: AppColors.surface2, borderRadius: BorderRadius.circular(AppRadius.sm)),
                                alignment: Alignment.centerLeft,
                                child: FractionallySizedBox(
                                  widthFactor: (e.value / 100).clamp(0, 1),
                                  child: Container(
                                    decoration: BoxDecoration(color: e.value < 50 ? AppColors.bad : AppColors.accent, borderRadius: BorderRadius.circular(AppRadius.sm)),
                                  ),
                                ),
                              ),
                            ),
                            SizedBox(
                              width: 48,
                              child: Text(
                                '${e.value.round()}%',
                                textAlign: TextAlign.right,
                                style: const TextStyle(fontWeight: FontWeight.w600),
                              ),
                            ),
                          ],
                        ),
                      ),
                  ],
                ),
        ),
        const SectionHeader('Students below 50%'),
        if (low.isEmpty) const EmptyState('No student is below 50% this term', icon: Icons.trending_up, compact: true),
        if (low.isNotEmpty)
          ListCard([
            for (final (st, p) in low)
              RowTile(
                title: st.name,
                subtitle: st.admNo,
                trailing: Pill('${p.round()}%', tone: Tone.bad),
              ),
          ]),
      ],
    );
  }
}
