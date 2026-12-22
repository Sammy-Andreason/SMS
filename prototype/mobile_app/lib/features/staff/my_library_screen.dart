import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/store.dart';
import '../../core/widgets.dart';
import '../parent/more_screens.dart' show LoanCard;
import 'staff_data.dart';

/// A staff member's own library loans (PRD §7.7: staff borrow too). Opened
/// from Home and Settings, and from an overdue reminder.
class MyLibraryScreen extends StatelessWidget {
  const MyLibraryScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final loans = s.myStaffLoans();
    final overdue = loans.where((l) => l.due.isBefore(s.today)).length;
    return ProtoPage(
      title: 'My library books',
      stage: 5,
      children: [
        Muted(loans.isEmpty ? s.me.name : '${plural(loans.length, 'book')} borrowed${overdue > 0 ? ', $overdue overdue' : ''}'),
        if (loans.isEmpty) const EmptyState('You have no library books out right now', icon: Icons.local_library_outlined) else for (final l in loans) LoanCard(loan: l),
        Muted('Staff borrow for ${s.school.loanDays} days, like students. Return books at the library, where the librarian scans them back in.', size: 12),
      ],
    );
  }
}
