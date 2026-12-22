import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import 'staff_data.dart';

class MyPayslipsTab extends StatelessWidget {
  const MyPayslipsTab({super.key});

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final list = s.payslipsOf(s.meId!);
    return TabBody(
      children: [
        const SectionHeader('Payslips', subtitle: 'A new payslip shows here when the month\'s payroll is approved.'),
        if (list.isEmpty) const EmptyState('No payslips yet', icon: Icons.receipt_long_outlined),
        if (list.isNotEmpty)
          ListCard([
            for (final p in list)
              RowTile(
                key: Key('payslip-${p.id}'),
                leading: const Icon(Icons.receipt_long_outlined, color: AppColors.accent),
                title: fmtMonth(p.month),
                subtitle: 'Paid on ${fmtDay(p.paidOn)}',
                trailing: Row(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Text(nu(p.net), style: const TextStyle(fontWeight: FontWeight.w700)),
                    const Icon(Icons.chevron_right, color: AppColors.muted),
                  ],
                ),
                onTap: () => push(context, PayslipScreen(payslip: p)),
              ),
          ]),
        const Note('Pay, allowances and deduction rates are set by the school. Ask the accountant if something looks wrong.'),
      ],
    );
  }
}

class PayslipScreen extends StatelessWidget {
  const PayslipScreen({super.key, required this.payslip});
  final Payslip payslip;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final p = payslip;
    final who = s.person(p.personId);
    return ProtoPage(
      title: fmtMonth(p.month),
      stage: 6,
      bottom: OutlinedButton.icon(
        onPressed: () => toast(context, 'Payslip_${monthShort(p.month.month)}_${p.month.year}.pdf saved to Downloads.'),
        icon: const Icon(Icons.download_outlined),
        label: const Text('Download PDF'),
      ),
      children: [
        ProtoCard(
          color: AppColors.accentSoft,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              const Eyebrow('Net pay'),
              const SizedBox(height: 4),
              Text(nu(p.net), style: display(28)),
              Muted('Paid on ${fmtDate(p.paidOn)} · ${who.name}${who.position == null ? '' : ', ${who.position}'}'),
            ],
          ),
        ),
        _Lines(title: 'Earnings', lines: p.earnings, total: p.gross, totalLabel: 'Gross pay'),
        _Lines(title: 'Deductions', lines: p.deductions, total: p.totalDeductions, totalLabel: 'Total deductions'),
        ProtoCard(
          child: Column(
            children: [
              KV('Gross pay', nu(p.gross)),
              KV('Total deductions', nu(-p.totalDeductions)),
              const Divider(height: 16),
              KV('Net pay', nu(p.net), bold: true),
              KV('Unpaid leave days', p.unpaidLeaveDays == 0 ? 'None' : fmtNum(p.unpaidLeaveDays)),
            ],
          ),
        ),
        const Muted('Rates, slabs and ceilings are set by the school in its settings. Nothing here is fixed in the app.', size: 12),
      ],
    );
  }
}

class _Lines extends StatelessWidget {
  const _Lines({required this.title, required this.lines, required this.total, required this.totalLabel});
  final String title;
  final List<PayLine> lines;
  final int total;
  final String totalLabel;
  @override
  Widget build(BuildContext context) => ProtoCard(
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [Eyebrow(title), const SizedBox(height: 6), for (final l in lines) KV(l.label, nu(l.amount)), const Divider(height: 16), KV(totalLabel, nu(total), bold: true)],
    ),
  );
}
