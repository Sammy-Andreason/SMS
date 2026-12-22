import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import 'library_data.dart';

/// Scan or type a copy's accession number, then lend or return it.
class ScanTab extends StatefulWidget {
  const ScanTab({super.key});
  @override
  State<ScanTab> createState() => _ScanTabState();
}

class _ScanTabState extends State<ScanTab> {
  final _acc = TextEditingController();
  final _search = TextEditingController();
  String? _accError;
  String? _borrowerError;
  String? _current; // looked-up accession
  Borrower? _borrower;

  @override
  void dispose() {
    _acc.dispose();
    _search.dispose();
    super.dispose();
  }

  void _lookUp(String raw) {
    final s = context.storeRead;
    final acc = raw.trim().toUpperCase();
    setState(() {
      _borrower = null;
      _borrowerError = null;
      _search.clear();
      if (acc.isEmpty) {
        _accError = 'Scan a barcode or type the accession number.';
        _current = null;
      } else if (s.bookByAccession(acc) == null) {
        _accError = 'No copy with the number $acc. Check the label on the book.';
        _current = null;
      } else {
        _accError = null;
        _current = acc;
        _acc.text = acc;
      }
    });
  }

  void _clear() => setState(() {
    _current = null;
    _borrower = null;
    _acc.clear();
    _search.clear();
  });

  /// Sample accession numbers to try: an overdue copy, a copy on loan and copies on the shelf.
  List<String> _samples(ProtoStore s) {
    final open = s.loans.where((l) => l.returned == null && s.loanAtSchool(l, s.schoolId!)).toList();
    final overdue = open.where((l) => s.daysOverdue(l) > 0).map((l) => l.accession).take(1);
    final onLoan = open.where((l) => s.daysOverdue(l) == 0).map((l) => l.accession).take(1);
    final shelf = s.books.expand((b) => b.copies).where((c) => s.openLoan(c) == null).take(2);
    return [...overdue, ...onLoan, ...shelf];
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    return TabBody(
      children: [
        const _Viewfinder(),
        Wrap(
          spacing: 6,
          runSpacing: 6,
          crossAxisAlignment: WrapCrossAlignment.center,
          children: [
            const Muted('Simulate a scan:', size: 12),
            for (final a in _samples(s)) ActionChip(key: Key('sim-$a'), label: Text(a), onPressed: () => _lookUp(a)),
          ],
        ),
        Row(
          crossAxisAlignment: CrossAxisAlignment.end,
          children: [
            Expanded(
              child: Field(
                key: const Key('acc-field'),
                label: 'Or type the accession number',
                controller: _acc,
                hint: 'NPS-00001',
                error: _accError,
                onChanged: (_) {
                  if (_accError != null) setState(() => _accError = null);
                },
              ),
            ),
            const SizedBox(width: 8),
            Padding(
              padding: EdgeInsets.only(bottom: _accError == null ? 0 : 22),
              child: FilledButton(key: const Key('look-up'), onPressed: () => _lookUp(_acc.text), child: const Text('Look up')),
            ),
          ],
        ),
        if (_current != null) _copyCard(s, _current!),
      ],
    );
  }

  Widget _copyCard(ProtoStore s, String acc) {
    final book = s.bookByAccession(acc)!;
    final loan = s.openLoan(acc);
    final header = Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        const Icon(Icons.menu_book_outlined, color: AppColors.accent),
        const SizedBox(width: 10),
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(book.title, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 16)),
              Muted('${book.author} · $acc'),
            ],
          ),
        ),
        IconButton(
          tooltip: 'Clear',
          onPressed: _clear,
          icon: const Icon(Icons.close, color: AppColors.muted),
        ),
      ],
    );

    if (loan != null) {
      final late = s.daysOverdue(loan);
      return ProtoCard(
        accent: late > 0 ? AppColors.bad : null,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            header,
            const SizedBox(height: 8),
            Wrap(
              children: [late > 0 ? Pill('Overdue by ${plural(late, 'day')}', tone: Tone.bad) : const Pill('On loan', tone: Tone.info)],
            ),
            const SizedBox(height: 8),
            KV('Borrower', s.borrowerName(loan)),
            KV(loan.borrowerIsStudent ? 'Class' : 'Staff', s.borrowerDetail(loan)),
            KV('Lent on', fmtDay(loan.out)),
            KV('Due back', fmtDay(loan.due)),
            const SizedBox(height: 10),
            FilledButton.icon(
              key: const Key('return-book'),
              onPressed: () {
                if (!needOnline(context)) return;
                final n = s.returnCopy(acc);
                toast(context, n > 0 ? 'Returned, ${plural(n, 'day')} late. No fine at this school.' : 'Returned. Back on the shelf.');
                _clear();
              },
              icon: const Icon(Icons.assignment_return_outlined),
              label: const Text('Return'),
            ),
          ],
        ),
      );
    }

    final matches = s.findBorrowers(_search.text).take(8).toList();
    return ProtoCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          header,
          const SizedBox(height: 8),
          const Wrap(children: [Pill('On the shelf', tone: Tone.good)]),
          const SizedBox(height: 12),
          if (_borrower == null) ...[
            Field(
              key: const Key('borrower-search'),
              label: 'Who is borrowing it?',
              controller: _search,
              hint: 'Student name, class (III A) or staff name',
              error: _borrowerError,
              onChanged: (_) => setState(() => _borrowerError = null),
            ),
            if (_search.text.trim().isNotEmpty && matches.isEmpty) const Padding(padding: EdgeInsets.only(top: 6), child: Muted('No one found. Try a first name or a class like VII A.')),
            for (final b in matches)
              RowTile(
                key: Key('borrower-${b.id}'),
                leading: Avatar(b.name, size: 32, tone: b.isStudent ? Tone.accent : Tone.info),
                title: b.name,
                subtitle: b.detail,
                onTap: () => setState(() => _borrower = b),
              ),
          ] else
            Row(
              children: [
                Avatar(_borrower!.name, size: 36),
                const SizedBox(width: 10),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(_borrower!.name, style: const TextStyle(fontWeight: FontWeight.w600)),
                      Muted('${_borrower!.detail} · ${plural(s.loansOf(_borrower!.id).length, 'book')} out now'),
                    ],
                  ),
                ),
                TextButton(onPressed: () => setState(() => _borrower = null), child: const Text('Change')),
              ],
            ),
          const SizedBox(height: 10),
          Muted('Due back ${fmtDay(s.today.add(Duration(days: s.school.loanDays)))} (${s.school.loanDays} days).', size: 12),
          const SizedBox(height: 8),
          FilledButton.icon(
            key: const Key('lend-book'),
            onPressed: () {
              if (_borrower == null) {
                setState(() => _borrowerError = 'Pick the borrower first.');
                return;
              }
              if (!needOnline(context)) return;
              final l = s.lend(acc, _borrower!);
              toast(context, 'Lent to ${_borrower!.name}, due ${fmtDay(l.due)}.');
              _clear();
            },
            icon: const Icon(Icons.outbox_outlined),
            label: const Text('Lend'),
          ),
        ],
      ),
    );
  }
}

/// A stand-in for the camera preview.
class _Viewfinder extends StatelessWidget {
  const _Viewfinder();
  @override
  Widget build(BuildContext context) => Container(
    height: 180,
    decoration: BoxDecoration(color: AppColors.ink, borderRadius: BorderRadius.circular(AppRadius.lg)),
    child: Stack(
      alignment: Alignment.center,
      children: [
        Container(
          width: 220,
          height: 90,
          decoration: BoxDecoration(
            border: Border.all(color: AppColors.brand, width: 2),
            borderRadius: BorderRadius.circular(AppRadius.sm),
          ),
        ),
        Container(width: 200, height: 2, color: AppColors.bad),
        const Positioned(
          bottom: 14,
          child: Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              Icon(Icons.photo_camera_outlined, color: Colors.white70, size: 16),
              SizedBox(width: 6),
              Text('Point the camera at the barcode', style: TextStyle(color: Colors.white, fontSize: 14)),
            ],
          ),
        ),
      ],
    ),
  );
}

/// Used by the Books section to show where a copy is.
String copyWhere(ProtoStore s, String acc) {
  final l = s.openLoan(acc);
  if (l == null) return 'On the shelf';
  return '${s.borrowerName(l)} (${s.borrowerDetail(l)}), due ${fmtDay(l.due)}';
}

bool copyOverdue(ProtoStore s, String acc) {
  final Loan? l = s.openLoan(acc);
  return l != null && s.daysOverdue(l) > 0;
}
