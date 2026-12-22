import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';

/// A person who can borrow: a student or a staff member.
class Borrower {
  const Borrower({required this.id, required this.name, required this.isStudent, required this.detail});
  final String id;
  final String name;
  final bool isStudent;
  final String detail; // "III A" or "Facilitator"
}

/// Library actions for the librarian. Loans carry no school, so the school is
/// read from the borrower.
extension LibraryData on ProtoStore {
  bool loanAtSchool(Loan l, String atSchool) => l.borrowerIsStudent ? student(l.borrowerId).schoolId == atSchool : person(l.borrowerId).roles.containsKey(atSchool);

  String borrowerDetail(Loan l) => l.borrowerIsStudent ? section(student(l.borrowerId).sectionId).label : (person(l.borrowerId).position ?? 'Staff');

  int daysOverdue(Loan l) => l.returned != null || !l.due.isBefore(today) ? 0 : today.difference(dateOnly(l.due)).inDays;

  List<Loan> overdueHere() => overdueLoans.where((l) => loanAtSchool(l, schoolId!)).toList()..sort((a, b) => daysOverdue(b).compareTo(daysOverdue(a)));

  /// Students (by name or class, e.g. "III A") and staff matching a search.
  List<Borrower> findBorrowers(String query) {
    final q = query.trim().toLowerCase();
    if (q.isEmpty) return const [];
    final out = <Borrower>[];
    for (final st in students.where((x) => x.schoolId == schoolId)) {
      final sec = section(st.sectionId).label;
      if (st.name.toLowerCase().contains(q) || sec.toLowerCase() == q || sec.toLowerCase().startsWith('$q ')) {
        out.add(Borrower(id: st.id, name: st.name, isStudent: true, detail: sec));
      }
    }
    for (final p in staffAt(schoolId!)) {
      if (p.name.toLowerCase().contains(q) || q == 'staff') out.add(Borrower(id: p.id, name: p.name, isStudent: false, detail: p.position ?? 'Staff'));
    }
    return out;
  }

  /// Lends a copy. Due after the school's loan period.
  Loan lend(String accession, Borrower b) {
    final acc = accession.trim().toUpperCase();
    final l = Loan(
      id: newId('l'),
      accession: acc,
      borrowerId: b.id,
      borrowerIsStudent: b.isStudent,
      out: now,
      due: today.add(Duration(days: school.loanDays)),
    );
    loans.add(l);
    commit();
    return l;
  }

  /// Returns a copy. Gives the number of days it came back late.
  int returnCopy(String accession) {
    final l = openLoan(accession);
    if (l == null) return 0;
    final late = daysOverdue(l);
    l.returned = now;
    commit();
    return late;
  }

  /// Reminds the borrower (the family and the student, or the staff member).
  void remindOverdue(Iterable<Loan> list) {
    for (final l in list) {
      final title = bookByAccession(l.accession)?.title ?? l.accession;
      final body = '$title was due back on ${fmtDay(l.due)}. Please return it to the library.';
      if (l.borrowerIsStudent) {
        final st = student(l.borrowerId);
        notify(st.guardianIds, schoolId: st.schoolId, title: 'Book overdue', body: '${st.name}: $body', kind: 'library', target: const NotifTarget(HomeSection.parentLibrary), studentId: st.id);
        if (st.loginPersonId != null) {
          notify([st.loginPersonId!], schoolId: st.schoolId, title: 'Book overdue', body: body, kind: 'library', target: const NotifTarget(HomeSection.studentLibrary), studentId: st.id);
        }
      } else {
        notify([l.borrowerId], schoolId: schoolId!, title: 'Book overdue', body: body, kind: 'library', target: const NotifTarget(HomeSection.staffLibrary));
      }
      l.remindedAt = now;
    }
    commit();
  }
}
