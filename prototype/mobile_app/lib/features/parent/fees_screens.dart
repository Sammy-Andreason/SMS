import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import 'family_store.dart';
import 'family_widgets.dart';

(String, Tone) claimStatus(PaymentClaim c) => switch (c.status) {
  ClaimStatus.claimed => ('Being checked', Tone.info),
  ClaimStatus.confirmed => ('Received', Tone.good),
  ClaimStatus.rejected => ('Not found', Tone.bad),
};

/// The Fees section for the picked child. It answers one question: what do I
/// pay now? Then what is coming next, and one row to past payments.
List<Widget> feesTab(BuildContext context, Student st) {
  final s = context.store;
  final name = firstName(st.name);
  final unpaid = s.feesFor(st.id).where((f) => f.owed > 0).toList()..sort((a, b) => a.due.compareTo(b.due));
  // Due today counts as "now", though it is not late yet.
  final now = unpaid.where((f) => !f.due.isAfter(s.today)).toList();
  final later = unpaid.where((f) => f.due.isAfter(s.today)).toList();
  final toPay = now.fold<int>(0, (a, f) => a + f.owed);
  final claims = s.claimsFor(st.id);
  final checking = claims.where((c) => c.status == ClaimStatus.claimed).toList();
  final latest = claims.isEmpty ? null : claims.reduce((a, b) => b.sentAt.isAfter(a.sentAt) ? b : a);
  final sent = checking.fold<int>(0, (a, c) => a + c.amount);
  final covered = toPay > 0 && sent >= toPay;
  return [
    ProtoCard(
      key: const ValueKey('fees-now'),
      accent: toPay > 0 && !covered ? AppColors.bad : null,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (toPay == 0) ...[
            const Row(
              children: [
                Icon(Icons.check_circle, color: AppColors.good),
                SizedBox(width: 8),
                Expanded(child: CardTitle('Nothing to pay now')),
              ],
            ),
            Muted(unpaid.isEmpty ? 'All of $name\'s fees are paid.' : '$name\'s fees are paid up to today.'),
          ] else ...[
            const Muted('To pay now'),
            Text(nu(toPay), style: display(28)),
            const SizedBox(height: 8),
            for (final f in now)
              Padding(
                padding: const EdgeInsets.symmetric(vertical: 4),
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(f.label, style: const TextStyle(fontWeight: FontWeight.w600)),
                          Text(
                            f.due.isBefore(s.today) ? 'Late. Was due ${fmtDay(f.due)}' : 'Due today',
                            style: TextStyle(fontSize: 12, color: f.due.isBefore(s.today) ? AppColors.bad : AppColors.muted),
                          ),
                          if (f.paid > 0) Muted('You already paid ${nu(f.paid)} of ${nu(f.amount)}', size: 12),
                        ],
                      ),
                    ),
                    const SizedBox(width: 8),
                    Text(nu(f.owed), style: const TextStyle(fontWeight: FontWeight.w600)),
                  ],
                ),
              ),
          ],
          if (checking.isNotEmpty) ...[
            const SizedBox(height: 8),
            Note('The school is checking the ${nu(sent)} you sent. ${covered || toPay == 0 ? 'You do not need to do anything.' : 'You will be told when it is done.'}', icon: Icons.hourglass_top),
          ],
          if (latest != null && latest.status == ClaimStatus.rejected) ...[
            const SizedBox(height: 8),
            Note('The school could not find your payment of ${nu(latest.amount)}. ${latest.reason ?? ''} Check the journal number and send it again, or call the school.', tone: Tone.bad),
          ],
          const SizedBox(height: 12),
          if (toPay > 0 && !covered) ...[const Muted('1. Pay in mBoB or MPay.\n2. Come back here and tell us.', size: 14), const SizedBox(height: 8)],
          if (toPay > 0 && !covered)
            FilledButton(
              key: const Key('send-proof'),
              onPressed: () => push(context, PaymentProofScreen(studentId: st.id)),
              child: const Text('I have paid'),
            )
          else
            OutlinedButton(
              key: const Key('send-proof'),
              onPressed: () => push(context, PaymentProofScreen(studentId: st.id)),
              child: const Text('I made another payment'),
            ),
        ],
      ),
    ),
    if (later.isNotEmpty) ...[
      const SectionHeader('Coming next', subtitle: 'You do not need to pay these yet'),
      ListCard([
        for (final f in later)
          RowTile(
            title: f.label,
            subtitle: 'Pay by ${fmtDateShort(f.due)}',
            trailing: Text(nu(f.owed), style: const TextStyle(fontWeight: FontWeight.w600)),
          ),
      ]),
    ],
    ListCard([
      RowTile(
        key: const ValueKey('past-payments'),
        leading: const Icon(Icons.receipt_long_outlined, color: AppColors.accent),
        title: 'Past payments and receipts',
        trailing: const Icon(Icons.chevron_right, color: AppColors.muted),
        onTap: () => push(context, PastPaymentsScreen(studentId: st.id)),
      ),
    ]),
  ];
}

/// Payments the school has received, those it is still checking or could not
/// find, and the full statement.
class PastPaymentsScreen extends StatelessWidget {
  const PastPaymentsScreen({super.key, required this.studentId});
  final String studentId;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final st = s.student(studentId);
    final open = s.claimsFor(studentId).where((c) => c.status != ClaimStatus.confirmed).toList();
    final receipts = s.receiptsFor(studentId);
    return ProtoPage(
      title: 'Past payments',
      stage: 2,
      children: [
        Muted(st.name),
        for (final c in open) ClaimCard(claim: c),
        const SectionHeader('Receipts', subtitle: 'Tap one to open it'),
        if (receipts.isEmpty)
          const EmptyState('No receipts yet', icon: Icons.receipt_outlined, compact: true)
        else
          ListCard([
            for (final r in receipts)
              RowTile(
                leading: const Icon(Icons.check_circle, color: AppColors.good),
                title: nu(r.amount),
                subtitle: 'Received ${fmtDateShort(r.date)}',
                trailing: const Icon(Icons.chevron_right, color: AppColors.muted),
                onTap: () => push(context, ReceiptScreen(receiptNo: r.no)),
              ),
          ]),
        TextButton(onPressed: () => push(context, StatementScreen(studentId: studentId)), child: const Text('See the full statement')),
      ],
    );
  }
}

class ClaimCard extends StatelessWidget {
  const ClaimCard({super.key, required this.claim});
  final PaymentClaim claim;
  @override
  Widget build(BuildContext context) {
    final c = claim;
    final (text, tone) = claimStatus(c);
    final receipt = context.store.receipts.where((r) => r.no == c.receiptNo).firstOrNull;
    return ProtoCard(
      accent: c.status == ClaimStatus.rejected ? AppColors.bad : null,
      onTap: receipt == null ? null : () => push(context, ReceiptScreen(receiptNo: receipt.no)),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(child: CardTitle(nu(c.amount))),
              Flexible(child: Pill(text, tone: tone)),
            ],
          ),
          Muted('${c.journalNo == null ? '' : 'Journal ${c.journalNo} · '}Paid ${fmtDay(c.paidOn)} · sent ${fmtDay(c.sentAt)}'),
          if (c.status == ClaimStatus.confirmed && c.receiptNo != null)
            Padding(
              padding: const EdgeInsets.only(top: 4),
              child: Text('Receipt ${c.receiptNo}', style: const TextStyle(fontWeight: FontWeight.w600)),
            ),
          if (c.status == ClaimStatus.rejected && c.reason != null)
            Padding(
              padding: const EdgeInsets.only(top: 6),
              child: Note('${c.reason} Check the journal number and send it again, or call accounts.', tone: Tone.bad),
            ),
        ],
      ),
    );
  }
}

/// The payment proof form. Replaces the WhatsApp screenshot.
class PaymentProofScreen extends StatefulWidget {
  const PaymentProofScreen({super.key, this.studentId});
  final String? studentId;

  @override
  State<PaymentProofScreen> createState() => _PaymentProofScreenState();
}

class _PaymentProofScreenState extends State<PaymentProofScreen> {
  String? _child;
  final _amount = TextEditingController();
  final _journal = TextEditingController();
  final _note = TextEditingController();
  DateTime? _paidOn;
  bool _shot = false;
  bool _addNote = false;
  String? _amountErr, _journalErr, _shotErr, _formErr;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (_child == null) {
      final s = context.storeRead;
      _child = widget.studentId ?? s.myChildren.firstOrNull?.id;
      _paidOn = s.today;
      final owed = _child == null
          ? 0
          : s.overdueBy(_child!) > 0
          ? s.overdueBy(_child!)
          : s.owedBy(_child!);
      if (owed > 0) _amount.text = '$owed';
    }
  }

  @override
  void dispose() {
    _amount.dispose();
    _journal.dispose();
    _note.dispose();
    super.dispose();
  }

  int? get _amountValue => int.tryParse(_amount.text.replaceAll(RegExp(r'[,\s]'), ''));

  Future<void> _pickDate() async {
    final s = context.storeRead;
    final d = await showDatePicker(context: context, initialDate: _paidOn ?? s.today, firstDate: s.today.subtract(const Duration(days: 120)), lastDate: s.today);
    if (d != null && mounted) setState(() => _paidOn = d);
  }

  void _send() {
    final s = context.storeRead;
    final amt = _amountValue;
    final j = _journal.text.trim();
    setState(() {
      _amountErr = amt == null || amt <= 0 ? 'Enter the amount you paid, in ngultrum.' : null;
      _journalErr = j.isEmpty || RegExp(r'^\d{5,12}$').hasMatch(j) ? null : 'The journal number is 5 to 12 digits, with no letters or spaces. You can also leave it empty.';
      _shotErr = _shot ? null : 'Attach the screenshot of the payment.';
      _formErr = null;
    });
    if (_amountErr != null || _journalErr != null || _shotErr != null || _child == null) return;
    final err = s.sendPaymentProof(studentId: _child!, amount: amt!, journalNo: j, paidOn: _paidOn ?? s.today, note: _note.text);
    if (err != null) {
      setState(() {
        if (err.contains('journal number')) {
          _journalErr = err;
        } else {
          _formErr = err;
        }
      });
      return;
    }
    Navigator.pop(context);
    toast(context, 'Sent. The school will check it and send your receipt here.');
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final kids = s.myChildren;
    final owed = _child == null ? 0 : s.owedBy(_child!);
    final amt = _amountValue;
    final over = amt != null && amt > owed && owed >= 0;
    const label = TextStyle(fontWeight: FontWeight.w600, fontSize: 14);
    return ProtoPage(
      title: 'I have paid',
      stage: 2,
      bottom: FilledButton(key: const Key('proof-send'), onPressed: s.online ? _send : null, child: const Text('Send to the school')),
      children: [
        if (!s.online) const Note('You are offline. Connect to the internet to send this.', tone: Tone.warn, icon: Icons.wifi_off),
        if (_formErr != null) Note(_formErr!, tone: Tone.bad),
        if (kids.isEmpty)
          const EmptyState('No children linked to you yet', message: 'The office links them using your phone number or email.')
        else if (kids.length == 1)
          Muted('For ${kids.first.name}')
        else
          Picker<String>(label: 'Which child is it for?', value: _child, items: {for (final k in kids) k.id: '${k.name} · ${s.sectionOf(k).label}'}, onChanged: (v) => setState(() => _child = v)),
        Field(
          key: const Key('proof-amount'),
          label: 'How much did you pay?',
          controller: _amount,
          prefix: 'Nu. ',
          keyboard: TextInputType.number,
          error: _amountErr,
          onChanged: (_) => setState(() => _amountErr = null),
        ),
        if (over && _amountErr == null) Note('This is more than the ${nu(owed)} left to pay. The school keeps the extra for the next fees.', tone: Tone.warn),
        const Text('Add the payment screenshot', style: label),
        InkWell(
          key: const Key('proof-shot'),
          borderRadius: BorderRadius.circular(AppRadius.sm),
          onTap: () => setState(() {
            _shot = !_shot;
            _shotErr = null;
          }),
          child: _shot
              ? const PhotoPlaceholder(label: 'Screenshot added. Tap to remove.', width: double.infinity, height: 80, icon: Icons.check_circle_outline)
              : const PhotoPlaceholder(label: 'Tap to add the screenshot', width: double.infinity, height: 80, icon: Icons.add_photo_alternate_outlined),
        ),
        if (_shotErr != null) Text(_shotErr!, style: const TextStyle(color: AppColors.bad, fontSize: 12)),
        Field(
          key: const Key('proof-journal'),
          label: 'Journal number (optional)',
          controller: _journal,
          keyboard: TextInputType.number,
          hint: 'For example 77290415',
          error: _journalErr,
          onChanged: (_) => setState(() => _journalErr = null),
        ),
        const Muted('It is on the payment screenshot. Leave it empty if you are not sure.', size: 12),
        Row(
          children: [
            Expanded(child: Text(_paidOn == null || sameDay(_paidOn!, s.today) ? 'Paid today' : 'Paid on ${fmtDate(_paidOn!)}', style: label)),
            TextButton(onPressed: _pickDate, child: const Text('Change the date')),
          ],
        ),
        if (_addNote)
          Field(label: 'Message to the school', controller: _note, maxLines: 2)
        else
          Align(
            alignment: Alignment.centerLeft,
            child: TextButton(onPressed: () => setState(() => _addNote = true), child: const Text('Add a message (optional)')),
          ),
      ],
    );
  }
}

class ReceiptScreen extends StatelessWidget {
  const ReceiptScreen({super.key, required this.receiptNo});
  final String receiptNo;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final r = s.receipts.firstWhere((x) => x.no == receiptNo);
    final st = s.student(r.studentId);
    final school = s.schoolById(st.schoolId);
    return ProtoPage(
      title: 'Receipt',
      stage: 2,
      actions: [IconButton(tooltip: 'Save as PDF', onPressed: () => toast(context, 'Saved to your phone as a PDF.'), icon: const Icon(Icons.download_outlined))],
      children: [
        ProtoCard(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Row(
                children: [
                  SchoolLogo(size: 40, asset: school.logoAsset),
                  const SizedBox(width: 10),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(school.name, style: display(16)),
                        Muted(school.place, size: 12),
                      ],
                    ),
                  ),
                ],
              ),
              const Divider(height: 24),
              Text(nu(r.amount), style: display(28)),
              const Muted('Received with thanks'),
              const SizedBox(height: 10),
              KV('Receipt number', r.no),
              KV('Date', fmtDate(r.date)),
              KV('Student', st.name),
              KV('Class', s.sectionOf(st).label),
              KV('Paid by', r.method),
              const Divider(height: 20),
              for (final l in r.lines) Padding(padding: const EdgeInsets.symmetric(vertical: 2), child: Text(l)),
            ],
          ),
        ),
      ],
    );
  }
}

/// Fees charged and payments received, with a running balance.
class StatementScreen extends StatelessWidget {
  const StatementScreen({super.key, required this.studentId});
  final String studentId;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final st = s.student(studentId);
    final receipts = s.receiptsFor(studentId);
    final fees = s.feesFor(studentId);
    // Payments recorded before receipts were issued in the system.
    final earlier = s.paidBy(studentId) - receipts.fold<int>(0, (a, r) => a + r.amount);
    final rows = <({DateTime date, String text, int charge, int paid})>[
      for (final f in fees) (date: f.due, text: f.label, charge: f.amount, paid: 0),
      for (final r in receipts) (date: r.date, text: 'Payment, ${r.no}', charge: 0, paid: r.amount),
      if (earlier > 0 && fees.isNotEmpty) (date: fees.first.due, text: 'Paid before this statement', charge: 0, paid: earlier),
    ]..sort((a, b) => a.date.compareTo(b.date));
    final balances = <int>[];
    for (final r in rows) {
      balances.add((balances.isEmpty ? 0 : balances.last) + r.charge - r.paid);
    }
    return ProtoPage(
      title: 'Statement',
      stage: 2,
      children: [
        Muted('${st.name} · ${s.sectionOf(st).label} · ${st.admNo}'),
        if (rows.isEmpty)
          const EmptyState('Nothing on the statement yet')
        else
          ListCard([
            for (var i = 0; i < rows.length; i++)
              Padding(
                padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                child: Row(
                  children: [
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(rows[i].text, style: const TextStyle(fontWeight: FontWeight.w600)),
                          Muted(fmtDateShort(rows[i].date), size: 12),
                        ],
                      ),
                    ),
                    const SizedBox(width: 8),
                    Column(
                      crossAxisAlignment: CrossAxisAlignment.end,
                      children: [
                        Text(
                          rows[i].charge > 0 ? nu(rows[i].charge) : '- ${nu(rows[i].paid)}',
                          style: TextStyle(fontWeight: FontWeight.w600, color: rows[i].paid > 0 ? AppColors.good : AppColors.ink),
                        ),
                        Muted('Balance ${nu(balances[i])}', size: 12),
                      ],
                    ),
                  ],
                ),
              ),
          ]),
        KV('Owed now', nu(s.owedBy(studentId)), bold: true),
        const Muted('Fees due later in the year are listed too. Only past due dates count as overdue.', size: 12),
      ],
    );
  }
}
