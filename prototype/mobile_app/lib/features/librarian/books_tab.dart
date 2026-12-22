import 'package:flutter/material.dart';

import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import 'scan_tab.dart';

/// The catalogue, with where every copy is.
class BooksTab extends StatefulWidget {
  const BooksTab({super.key});
  @override
  State<BooksTab> createState() => _BooksTabState();
}

class _BooksTabState extends State<BooksTab> {
  final _q = TextEditingController();

  @override
  void dispose() {
    _q.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final q = _q.text.trim().toLowerCase();
    final list = s.books.where((b) => q.isEmpty || b.title.toLowerCase().contains(q) || b.author.toLowerCase().contains(q) || b.copies.any((c) => c.toLowerCase().contains(q))).toList()
      ..sort((a, b) => a.title.compareTo(b.title));
    final copies = s.books.fold(0, (a, b) => a + b.copies.length);
    final out = s.books.expand((b) => b.copies).where((c) => s.openLoan(c) != null).length;
    return TabBody(
      children: [
        StatRow([StatTile(value: '${s.books.length}', label: 'Titles'), StatTile(value: '$copies', label: 'Copies'), StatTile(value: '$out', label: 'On loan', tone: Tone.info)]),
        TextField(
          key: const Key('book-search'),
          controller: _q,
          onChanged: (_) => setState(() {}),
          decoration: const InputDecoration(hintText: 'Search title, author or accession number', prefixIcon: Icon(Icons.search)),
        ),
        if (list.isEmpty)
          EmptyState(
            'No book matches your search',
            message: 'Try part of the title, the author or the number on the spine.',
            icon: Icons.search_off,
            actionLabel: 'Clear search',
            onAction: () => setState(_q.clear),
          ),
        if (list.isNotEmpty)
          ListCard([
            for (final b in list)
              RowTile(
                title: b.title,
                subtitle: '${b.author} · ${_available(s, b)} of ${b.copies.length} on the shelf',
                onTap: () => push(context, BookScreen(book: b)),
              ),
          ]),
      ],
    );
  }

  int _available(ProtoStore s, Book b) => b.copies.where((c) => s.openLoan(c) == null).length;
}

class BookScreen extends StatelessWidget {
  const BookScreen({super.key, required this.book});
  final Book book;

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    return ProtoPage(
      title: 'Book',
      stage: 5,
      children: [
        Text(book.title, style: display(22)),
        Muted(book.author),
        const SectionHeader('Copies'),
        ListCard([
          for (final c in book.copies)
            RowTile(
              leading: Icon(
                s.openLoan(c) == null ? Icons.check_circle_outline : Icons.outbox_outlined,
                color: copyOverdue(s, c) ? AppColors.bad : (s.openLoan(c) == null ? AppColors.good : AppColors.info),
              ),
              title: c,
              subtitle: copyWhere(s, c),
              trailing: copyOverdue(s, c) ? const Pill('Overdue', tone: Tone.bad) : null,
            ),
        ]),
        const Muted('Each copy has its own barcode label with this accession number.', size: 12),
      ],
    );
  }
}
