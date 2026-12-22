import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/store.dart';
import '../../core/widgets.dart';
import 'library_data.dart';

class OverdueTab extends StatelessWidget {
  const OverdueTab({super.key});

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final list = s.overdueHere();
    final notReminded = list.where((l) => l.remindedAt == null || !sameDay(l.remindedAt!, s.now)).toList();
    return TabBody(
      children: [
        SectionHeader('Overdue books', subtitle: list.isEmpty ? 'Nothing overdue.' : '${plural(list.length, 'book')} past the due date, most overdue first'),
        if (list.isEmpty) const EmptyState('Nothing overdue', message: 'Every book is back or still within its loan period.', icon: Icons.check_circle_outline),
        if (notReminded.isNotEmpty)
          FilledButton.icon(
            key: const Key('remind-all'),
            onPressed: () {
              if (!needOnline(context)) return;
              context.storeRead.remindOverdue(notReminded);
              toast(context, 'Reminders sent for ${plural(notReminded.length, 'book')}.');
            },
            icon: const Icon(Icons.notifications_active_outlined),
            label: Text('Remind all (${notReminded.length})'),
          ),
        for (final l in list)
          ProtoCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(s.bookByAccession(l.accession)?.title ?? l.accession, style: const TextStyle(fontWeight: FontWeight.w700)),
                          Muted('${l.accession} · due ${fmtDay(l.due)}', size: 12),
                        ],
                      ),
                    ),
                    const SizedBox(width: 8),
                    Pill('${s.daysOverdue(l)} d late', tone: Tone.bad),
                  ],
                ),
                const SizedBox(height: 8),
                Row(
                  children: [
                    Avatar(s.borrowerName(l), size: 30, tone: l.borrowerIsStudent ? Tone.accent : Tone.info),
                    const SizedBox(width: 10),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(s.borrowerName(l), style: const TextStyle(fontWeight: FontWeight.w600)),
                          Muted(
                            l.remindedAt == null
                                ? s.borrowerDetail(l)
                                : '${s.borrowerDetail(l)} · reminded ${sameDay(l.remindedAt!, s.now) ? 'today, ${fmtTime(l.remindedAt!)}' : fmtDay(l.remindedAt!)}',
                            size: 12,
                          ),
                        ],
                      ),
                    ),
                    TextButton(
                      key: Key('remind-${l.id}'),
                      onPressed: () {
                        if (!needOnline(context)) return;
                        context.storeRead.remindOverdue([l]);
                        toast(context, l.borrowerIsStudent ? 'Reminder sent to the family.' : 'Reminder sent.');
                      },
                      child: Text(l.remindedAt == null ? 'Remind' : 'Remind again'),
                    ),
                  ],
                ),
              ],
            ),
          ),
        if (list.isNotEmpty) Muted(s.school.libraryFines ? 'Fines apply to late books at this school.' : 'This school does not charge fines for late books.', size: 12),
      ],
    );
  }
}
