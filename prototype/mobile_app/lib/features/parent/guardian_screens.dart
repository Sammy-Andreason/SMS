import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/widgets.dart';
import 'family_store.dart';

/// A child's parents on the school record: up to a father, a mother and a
/// guardian (PRD §3). A parent asks the office to add one; the office decides.
class GuardiansScreen extends StatelessWidget {
  const GuardiansScreen({super.key, required this.studentId});
  final String studentId;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final st = s.student(studentId);
    final waiting = s.waitingGuardianRequest(studentId);
    final free = s.freeRelations(studentId);
    // The office's no, shown only while it is the latest answer for this child.
    final latest = s.guardianRequests.where((r) => r.studentId == studentId).lastOrNull;
    final last = latest?.status == GuardianRequestStatus.declined ? latest : null;
    return ProtoPage(
      title: 'Parents and guardians',
      stage: 2,
      children: [
        Muted('${st.name} · ${s.sectionOf(st).label}'),
        ListCard([
          for (final id in st.guardianIds)
            RowTile(
              leading: Avatar(s.person(id).name, size: 36),
              title: s.person(id).name,
              subtitle: [s.person(id).email, if (s.person(id).phone != null) '+975\u00a0${s.person(id).phone}'].nonNulls.join('\n'),
              trailing: Pill(s.relationOf(st, id).label, tone: Tone.info),
            ),
        ]),
        const Muted('Everyone here gets the same news about the child and can sign in with their own email.', size: 12),
        if (waiting != null)
          Note('Asked on ${fmtDay(waiting.at)}, waiting for the school', tone: Tone.warn, icon: Icons.schedule)
        else if (st.guardianIds.length >= 3 || free.isEmpty)
          const Note('All three places (father, mother and guardian) are used. To change one, call the school office.')
        else ...[
          if (last != null) Note('The office did not add ${last.name}. Call the school office to talk it through, or ask again.', tone: Tone.bad),
          FilledButton.icon(
            key: const ValueKey('ask-add-parent'),
            onPressed: () => push(context, AskGuardianScreen(studentId: studentId)),
            icon: const Icon(Icons.person_add_alt),
            label: const Text('Ask the school to add a parent'),
          ),
          Muted('Places free: ${free.map((r) => r.label.toLowerCase()).join(', ')}. The school office checks and adds them.', size: 12),
        ],
        if (waiting != null) KV('Asked for', '${waiting.name}, ${waiting.relation.label.toLowerCase()}'),
      ],
    );
  }
}

/// The request to the office: relationship (free places only), name, phone, email.
class AskGuardianScreen extends StatefulWidget {
  const AskGuardianScreen({super.key, required this.studentId});
  final String studentId;
  @override
  State<AskGuardianScreen> createState() => _AskGuardianScreenState();
}

class _AskGuardianScreenState extends State<AskGuardianScreen> {
  final _name = TextEditingController();
  final _phone = TextEditingController();
  final _email = TextEditingController();
  Relation? _relation;
  String? _err;

  @override
  void dispose() {
    _name.dispose();
    _phone.dispose();
    _email.dispose();
    super.dispose();
  }

  void _send() {
    final s = context.storeRead;
    final r = _relation;
    if (r == null) return setState(() => _err = 'Every place is used.');
    final err = s.askAddGuardian(studentId: widget.studentId, relation: r, name: _name.text, phone: _phone.text, email: _email.text);
    if (err != null) return setState(() => _err = err);
    Navigator.pop(context);
    toast(context, 'Sent to the school office.');
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final st = s.student(widget.studentId);
    final free = s.freeRelations(widget.studentId);
    if (!free.contains(_relation)) _relation = free.firstOrNull;
    return ProtoPage(
      title: 'Add a parent',
      stage: 2,
      bottom: FilledButton(key: const ValueKey('send-guardian-request'), onPressed: _send, child: const Text('Send to the school office')),
      children: [
        Muted('For ${st.name}. The office adds them to the record; then they can sign in.'),
        if (free.isEmpty)
          const Note('All three places are used.')
        else
          Picker<Relation>(
            key: const ValueKey('guardian-relation'),
            label: 'Relationship',
            value: _relation,
            items: {for (final r in free) r: r.label},
            onChanged: (v) => setState(() => _relation = v),
          ),
        Field(key: const ValueKey('guardian-name'), label: 'Name', controller: _name),
        Field(key: const ValueKey('guardian-phone'), label: 'Mobile number', controller: _phone, keyboard: TextInputType.phone, prefix: '+975 ', hint: '17 12 34 56'),
        Field(key: const ValueKey('guardian-email'), label: 'Email', controller: _email, keyboard: TextInputType.emailAddress, hint: 'name@gmail.com'),
        const Muted('The email is needed: sign-in codes are sent by email only.', size: 12),
        if (_err != null) Note(_err!, tone: Tone.bad),
      ],
    );
  }
}
