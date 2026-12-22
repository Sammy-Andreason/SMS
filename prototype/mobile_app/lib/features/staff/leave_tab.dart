import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import 'staff_data.dart';

/// Leave balances, a request form and the person's own requests.
class MyLeaveTab extends StatelessWidget {
  const MyLeaveTab({super.key});

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final mine = s.myLeaveRequests();
    return TabBody(
      children: [
        FilledButton.icon(key: const Key('request-leave'), onPressed: () => push(context, const LeaveRequestScreen()), icon: const Icon(Icons.add), label: const Text('Request leave')),
        SectionHeader('Balances ${s.today.year}', subtitle: 'Days left after approved leave. Set by the school.'),
        ListCard([for (final t in s.leaveTypes) _BalanceRow(type: t)]),
        const SectionHeader('My requests'),
        if (mine.isEmpty) const EmptyState('No leave requests yet', icon: Icons.event_available_outlined),
        for (final r in mine) LeaveRequestCard(request: r, mine: true),
      ],
    );
  }
}

class _BalanceRow extends StatelessWidget {
  const _BalanceRow({required this.type});
  final LeaveType type;
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final b = s.leaveBalance(s.meId!, type.id);
    final parts = [
      '${b.entitled} a year${type.carriedForward > 0 ? ' incl. ${type.carriedForward} carried forward' : ''}',
      '${fmtNum(b.used)} used',
      if (b.pending > 0) '${fmtNum(b.pending)} pending',
    ];
    return RowTile(
      title: type.name,
      subtitle: parts.join(' · '),
      trailing: Column(
        crossAxisAlignment: CrossAxisAlignment.end,
        children: [
          Text(fmtNum(b.left - b.pending), style: display(18, color: b.left - b.pending <= 0 ? AppColors.bad : AppColors.ink)),
          const Muted('left', size: 12),
        ],
      ),
    );
  }
}

Pill leaveStatusPill(LeaveStatus st) => switch (st) {
  LeaveStatus.pending => const Pill('Waiting for approval', tone: Tone.warn),
  LeaveStatus.approved => const Pill('Approved', tone: Tone.good),
  LeaveStatus.rejected => const Pill('Not approved', tone: Tone.bad),
  LeaveStatus.cancelled => const Pill('Cancelled', tone: Tone.mute),
};

/// One leave request. [mine] shows the cancel action for a pending one.
class LeaveRequestCard extends StatelessWidget {
  const LeaveRequestCard({super.key, required this.request, this.mine = false});
  final LeaveRequest request;
  final bool mine;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final r = request;
    final decider = s.personOrNull(r.decidedById);
    return ProtoCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Expanded(
                child: Text('${s.leaveType(r.typeId).name}, ${fmtDays(r.days)}', style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 16)),
              ),
              const SizedBox(width: 8),
              leaveStatusPill(r.status),
            ],
          ),
          const SizedBox(height: 4),
          Text(fmtRange(r.from, r.to)),
          Muted(r.reason),
          if (decider != null && r.status != LeaveStatus.pending) Muted('${r.status == LeaveStatus.approved ? 'Approved' : 'Decided'} by ${decider.name}', size: 12),
          if (r.decisionNote != null)
            Padding(
              padding: const EdgeInsets.only(top: 6),
              child: Note('Note: ${r.decisionNote}', tone: r.status == LeaveStatus.rejected ? Tone.bad : Tone.info),
            ),
          if (mine && r.status == LeaveStatus.pending)
            Align(
              alignment: Alignment.centerRight,
              child: TextButton(
                key: Key('cancel-${r.id}'),
                onPressed: () async {
                  final st = context.storeRead;
                  final ok = await confirmSheet(context, title: 'Cancel this request?', body: 'The principal will no longer see it.', confirm: 'Cancel request', danger: true);
                  if (!ok) return;
                  st.cancelLeave(r.id);
                  if (context.mounted) toast(context, 'Request cancelled.');
                },
                child: const Text('Cancel request'),
              ),
            ),
        ],
      ),
    );
  }
}

/// The leave request form, with inline errors.
class LeaveRequestScreen extends StatefulWidget {
  const LeaveRequestScreen({super.key});
  @override
  State<LeaveRequestScreen> createState() => _LeaveRequestScreenState();
}

class _LeaveRequestScreenState extends State<LeaveRequestScreen> {
  final _reason = TextEditingController();
  String _type = 'lt-casual';
  late DateTime _from;
  late DateTime _to;
  bool _half = false;
  LeaveErrors? _errors;

  @override
  void initState() {
    super.initState();
    var d = context.storeRead.today.add(const Duration(days: 1));
    while (d.weekday > 5) {
      d = d.add(const Duration(days: 1));
    }
    _from = d;
    _to = d;
  }

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  Future<void> _pick(bool from) async {
    final today = context.storeRead.today;
    final picked = await showDatePicker(context: context, initialDate: from ? _from : _to, firstDate: DateTime(today.year, 1, 1), lastDate: DateTime(today.year, 12, 31));
    if (picked == null || !mounted) return;
    setState(() {
      if (from) {
        _from = picked;
      } else {
        _to = picked;
      }
      if (!sameDay(_from, _to)) _half = false;
      if (_errors != null) _check();
    });
  }

  LeaveErrors _check() {
    final s = context.storeRead;
    return _errors = s.leaveErrors(personId: s.meId!, typeId: _type, from: _from, to: _to, halfDay: _half, reason: _reason.text);
  }

  void _submit() {
    if (!needOnline(context)) return;
    final e = _check();
    setState(() {});
    if (!e.isEmpty) return;
    final r = context.storeRead.requestLeave(typeId: _type, from: _from, to: _to, halfDay: _half, reason: _reason.text);
    Navigator.pop(context);
    toast(context, 'Sent to the principal: ${fmtDays(r.days)}, ${fmtRange(r.from, r.to)}.');
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final days = _to.isBefore(_from) ? 0.0 : s.leaveDays(_from, _to, halfDay: _half);
    final b = s.leaveBalance(s.meId!, _type);
    final e = _errors;
    return ProtoPage(
      title: 'Request leave',
      stage: 2,
      bottom: FilledButton(key: const Key('send-leave'), onPressed: _submit, child: const Text('Send to the principal')),
      children: [
        Picker<String>(
          label: 'Type of leave',
          value: _type,
          items: {for (final t in s.leaveTypes) t.id: t.name},
          onChanged: (v) => setState(() {
            _type = v ?? _type;
            if (_errors != null) _check();
          }),
        ),
        Muted('${fmtNum(b.left - b.pending)} of ${b.entitled} days left${b.pending > 0 ? ' (${fmtNum(b.pending)} pending)' : ''}.', size: 12),
        Row(
          children: [
            Expanded(
              child: DateBox(key: const Key('leave-from'), label: 'First day', date: _from, onTap: () => _pick(true)),
            ),
            const SizedBox(width: 10),
            Expanded(
              child: DateBox(key: const Key('leave-to'), label: 'Last day', date: _to, onTap: () => _pick(false), error: e?.dates != null),
            ),
          ],
        ),
        if (e?.dates != null) Text(e!.dates!, style: const TextStyle(color: AppColors.bad, fontSize: 12)),
        if (sameDay(_from, _to) && _from.weekday <= 5)
          CheckboxListTile(
            key: const Key('half-day'),
            contentPadding: EdgeInsets.zero,
            controlAffinity: ListTileControlAffinity.leading,
            value: _half,
            title: const Text('Half day only'),
            onChanged: (v) => setState(() {
              _half = v ?? false;
              if (_errors != null) _check();
            }),
          ),
        Note(
          days == 0 ? 'Pick school days. Saturdays and Sundays are not counted.' : 'This request is ${fmtDays(days)}. Saturdays and Sundays are not counted.',
          tone: e?.days != null ? Tone.bad : Tone.info,
        ),
        if (e?.days != null) Text(e!.days!, style: const TextStyle(color: AppColors.bad, fontSize: 12)),
        Field(key: const Key('leave-reason'), label: 'Reason', controller: _reason, maxLines: 3, error: e?.reason, hint: 'For example: a family puja at home'),
        const Muted('The principal approves leave. You get a notification when it is decided.', size: 12),
      ],
    );
  }
}

/// A tappable date with a label, for leave forms.
class DateBox extends StatelessWidget {
  const DateBox({super.key, required this.label, required this.date, required this.onTap, this.error = false});
  final String label;
  final DateTime date;
  final VoidCallback onTap;
  final bool error;
  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.start,
    children: [
      Text(label, style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 14)),
      const SizedBox(height: 6),
      InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(AppRadius.sm),
        child: Container(
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 13),
          decoration: BoxDecoration(
            color: AppColors.bg,
            borderRadius: BorderRadius.circular(AppRadius.sm),
            border: Border.all(color: error ? AppColors.bad : AppColors.line),
          ),
          child: Row(
            children: [
              const Icon(Icons.calendar_today_outlined, size: 16, color: AppColors.muted),
              const SizedBox(width: 8),
              Expanded(child: Text(fmtDay(date), overflow: TextOverflow.ellipsis)),
            ],
          ),
        ),
      ),
    ],
  );
}
