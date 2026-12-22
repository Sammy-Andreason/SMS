import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import '../parent/family_store.dart';

/// Controls that exist only in the prototype: the clock, the connection, the
/// office's side of payment proof, admissions and program requests (done on
/// the website in the real system), and resetting the sample data.
void openPrototypeControls(BuildContext context) {
  showSheet(context: context, isScrollControlled: true, builder: (_) => const _Controls());
}

class _Controls extends StatelessWidget {
  const _Controls();

  @override
  Widget build(BuildContext context) => DraggableScrollableSheet(
    expand: false,
    initialChildSize: .75,
    maxChildSize: .95,
    builder: (c, scroll) => ListView(
      controller: scroll,
      padding: const EdgeInsets.fromLTRB(20, 0, 20, 24),
      children: [
        Text('Prototype controls', style: display(18)),
        const Muted('Not part of the app. These stand in for time passing, the network and the office website.'),
        const SizedBox(height: 14),
        ...prototypeControlItems(context),
      ],
    ),
  );
}

/// The controls themselves, shared by the sheet and the Settings tab.
List<Widget> prototypeControlItems(BuildContext context) {
  final s = context.store;
  final waiting = s.claims.where((c) => c.status == ClaimStatus.claimed).toList();
  final apps = s.applications.where((a) => a.status != AppStatus.approved && a.status != AppStatus.rejected).toList()..sort((a, b) => b.at.compareTo(a.at));
  final requests = s.programRequests.where((r) => r.status == RequestStatus.pending || r.status == RequestStatus.waitlisted).toList();
  final parents = s.guardianRequests.where((r) => r.status == GuardianRequestStatus.waiting).toList();
  return [
    SwitchListTile(
      contentPadding: EdgeInsets.zero,
      title: const Text('Afternoon (16:10)'),
      subtitle: Text('Now ${fmtDayTime(s.now)}. The class diary reaches parents at 15:30.'),
      value: s.isAfternoon,
      onChanged: s.setAfternoon,
    ),
    SwitchListTile(
      contentPadding: EdgeInsets.zero,
      title: const Text('Phone is online'),
      subtitle: Text(s.online ? 'Connected.' : 'Offline. ${plural(s.pending.length, 'record')} waiting to send. Turn on to sync.'),
      value: s.online,
      onChanged: s.setOnline,
    ),
    const Divider(height: 24),
    Text('Accounts office (website)', style: display(16)),
    const Muted('Payment proof sent from the app waits here for accounts to check against the bank statement.'),
    const SizedBox(height: 8),
    if (waiting.isEmpty) const Muted('No payment proof waiting.'),
    for (final c in waiting)
      ProtoCard(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text('${nu(c.amount)} for ${s.student(c.studentId).name}', style: const TextStyle(fontWeight: FontWeight.w700)),
            Muted('${c.journalNo == null ? 'No journal number' : 'Journal ${c.journalNo}'}, paid ${fmtDay(c.paidOn)}, sent by ${s.person(c.byId).name}'),
            const SizedBox(height: 8),
            Row(
              children: [
                Expanded(
                  child: FilledButton(onPressed: () => s.officeConfirmClaim(c.id), child: const Text('Confirm')),
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: OutlinedButton(onPressed: () => s.officeRejectClaim(c.id, 'No matching amount on the bank statement for this journal number.'), child: const Text('Reject')),
                ),
              ],
            ),
          ],
        ),
      ),
    const Divider(height: 28),
    Text('Admissions office (website)', key: const ValueKey('controls-admissions'), style: display(16)),
    const Muted('Move an application on. The parent is told each time.'),
    const SizedBox(height: 8),
    if (apps.isEmpty) const Muted('No applications waiting.'),
    for (final a in apps)
      ProtoCard(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text('${a.childName}, class ${a.cls}', style: const TextStyle(fontWeight: FontWeight.w700)),
            Muted('${a.status.label} · from ${s.person(a.parentId).name}, sent ${fmtDay(a.at)}'),
            const SizedBox(height: 8),
            if (s.officeNextStatuses(a).isEmpty)
              const Muted('Waiting for the family to upload the missing documents.', size: 12)
            else
              Wrap(
                spacing: 8,
                runSpacing: 4,
                children: [
                  for (final to in s.officeNextStatuses(a))
                    OutlinedButton(key: ValueKey('office-app-${a.id}-${to.name}'), onPressed: () => s.officeMoveApplication(a.id, to), child: Text(_appAction(to))),
                ],
              ),
          ],
        ),
      ),
    const Divider(height: 28),
    Text('Enrichment programs (website)', style: display(16)),
    const Muted('Answer a request for a place. A place adds the monthly fee.'),
    const SizedBox(height: 8),
    if (requests.isEmpty) const Muted('No requests waiting.'),
    for (final r in requests)
      Builder(
        builder: (_) {
          final p = s.programs.firstWhere((p) => p.id == r.programId);
          final full = s.isFull(p);
          return ProtoCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text('${p.name} for ${s.student(r.studentId).name}', style: const TextStyle(fontWeight: FontWeight.w700)),
                Muted('${r.status == RequestStatus.waitlisted ? 'On the waiting list' : 'Asked ${fmtDay(r.at)}'} · ${p.enrolledIds.length} of ${p.places} places taken'),
                const SizedBox(height: 8),
                Wrap(
                  spacing: 8,
                  runSpacing: 4,
                  children: [
                    FilledButton(key: ValueKey('office-req-${r.id}-approved'), onPressed: full ? null : () => s.officeAnswerRequest(r.id, RequestStatus.approved), child: const Text('Give a place')),
                    if (r.status == RequestStatus.pending)
                      OutlinedButton(key: ValueKey('office-req-${r.id}-waitlisted'), onPressed: () => s.officeAnswerRequest(r.id, RequestStatus.waitlisted), child: const Text('Waiting list')),
                    OutlinedButton(key: ValueKey('office-req-${r.id}-declined'), onPressed: () => s.officeAnswerRequest(r.id, RequestStatus.declined), child: const Text('Decline')),
                  ],
                ),
              ],
            ),
          );
        },
      ),
    const Divider(height: 28),
    Text('Parents and guardians (website)', style: display(16)),
    const Muted(
      'A parent asked to add another parent. Adding links them to the child; they can then sign in with that email. Someone the school already has is linked as they are: their email is never changed from here.',
    ),
    const SizedBox(height: 8),
    if (parents.isEmpty) const Muted('No requests waiting.'),
    for (final r in parents)
      Builder(
        builder: (_) {
          final m = s.guardianMatch(r);
          return ProtoCard(
            key: ValueKey('office-guardian-${r.id}'),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text('${r.name}, ${r.relation.label.toLowerCase()} of ${s.student(r.studentId).name}', style: const TextStyle(fontWeight: FontWeight.w700)),
                Muted('${r.email} · +975 ${r.phone} · asked by ${s.person(r.byId).name}, ${fmtDay(r.at)}'),
                if (m.note != null) ...[
                  const SizedBox(height: 8),
                  Note(
                    key: ValueKey('office-guardian-${r.id}-match'),
                    [m.note!, ?m.refusal].join(' '),
                    tone: m.refusal != null ? Tone.bad : Tone.info,
                    icon: m.refusal != null ? Icons.block : Icons.person_search_outlined,
                  ),
                ],
                const SizedBox(height: 8),
                Row(
                  children: [
                    Expanded(
                      child: FilledButton(
                        key: ValueKey('office-guardian-${r.id}-add'),
                        onPressed: m.refusal != null ? null : () => s.officeAnswerGuardian(r.id, add: true),
                        child: Text(m.person != null && m.refusal == null ? 'Link ${firstName(m.person!.name)}' : 'Add'),
                      ),
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      child: OutlinedButton(key: ValueKey('office-guardian-${r.id}-decline'), onPressed: () => s.officeAnswerGuardian(r.id, add: false), child: const Text('Decline')),
                    ),
                  ],
                ),
              ],
            ),
          );
        },
      ),
    const Divider(height: 28),
    OutlinedButton.icon(
      style: OutlinedButton.styleFrom(foregroundColor: AppColors.bad),
      onPressed: () async {
        final nav = Navigator.of(context);
        final ok = await confirmSheet(context, title: 'Reset sample data?', body: 'Everything you changed in the prototype is undone and you are signed out.', confirm: 'Reset', danger: true);
        if (!ok) return;
        nav.popUntil((r) => r.isFirst);
        s.reset();
      },
      icon: const Icon(Icons.restart_alt),
      label: const Text('Reset sample data'),
    ),
  ];
}

String _appAction(AppStatus to) => switch (to) {
  AppStatus.documentsMissing => 'Ask for a document',
  AppStatus.approved => 'Offer a place',
  AppStatus.waitlisted => 'Waiting list',
  AppStatus.rejected => 'Not offered',
  AppStatus.submitted => 'Back to submitted',
};
