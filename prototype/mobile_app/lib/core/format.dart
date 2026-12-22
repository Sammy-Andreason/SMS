/// Formatting helpers. No packages: the prototype keeps its dependencies small.
library;

const _months = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
const _days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

String monthName(int m) => _months[m - 1];
String monthShort(int m) => _months[m - 1].substring(0, 3);
String dayName(DateTime d) => _days[d.weekday - 1];
String dayShort(DateTime d) => _days[d.weekday - 1].substring(0, 3);

/// "Mon 8 Mar"
String fmtDay(DateTime d) => '${dayShort(d)} ${d.day} ${monthShort(d.month)}';

/// "8 March 2027"
String fmtDate(DateTime d) => '${d.day} ${monthName(d.month)} ${d.year}';

/// "8 Mar 2027"
String fmtDateShort(DateTime d) => '${d.day} ${monthShort(d.month)} ${d.year}';

/// "09:05"
String fmtTime(DateTime d) => '${d.hour.toString().padLeft(2, '0')}:${d.minute.toString().padLeft(2, '0')}';

/// "Mon 8 Mar, 09:05"
/// "Tue 9 Mar" or "Tue 9 Mar to Thu 11 Mar".
String fmtRange(DateTime from, DateTime to) => sameDay(from, to) ? fmtDay(from) : '${fmtDay(from)} to ${fmtDay(to)}';

String fmtDayTime(DateTime d) => '${fmtDay(d)}, ${fmtTime(d)}';

/// "March 2027"
String fmtMonth(DateTime d) => '${monthName(d.month)} ${d.year}';

DateTime dateOnly(DateTime d) => DateTime(d.year, d.month, d.day);
bool sameDay(DateTime a, DateTime b) => a.year == b.year && a.month == b.month && a.day == b.day;

/// "2027-03-08", used as a map key for daily records.
String dayKey(DateTime d) => '${d.year}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';
DateTime parseDayKey(String k) {
  final p = k.split('-').map(int.parse).toList();
  return DateTime(p[0], p[1], p[2]);
}

/// Indian grouping, as Bhutan writes it: Nu. 1,23,456
String nu(num amount, {bool symbol = true}) {
  final neg = amount < 0;
  final whole = amount.abs().round();
  final s = whole.toString();
  String out;
  if (s.length <= 3) {
    out = s;
  } else {
    final last3 = s.substring(s.length - 3);
    var rest = s.substring(0, s.length - 3);
    final parts = <String>[];
    while (rest.length > 2) {
      parts.insert(0, rest.substring(rest.length - 2));
      rest = rest.substring(0, rest.length - 2);
    }
    if (rest.isNotEmpty) parts.insert(0, rest);
    out = '${parts.join(',')},$last3';
  }
  return '${neg ? '-' : ''}${symbol ? 'Nu. ' : ''}$out';
}

String initials(String name) {
  final parts = name.trim().split(RegExp(r'\s+'));
  if (parts.isEmpty || parts.first.isEmpty) return '?';
  if (parts.length == 1) return parts.first.substring(0, 1).toUpperCase();
  return (parts.first[0] + parts.last[0]).toUpperCase();
}

String firstName(String name) => name.trim().split(RegExp(r'\s+')).first;

String plural(int n, String one, [String? many]) => '$n ${n == 1 ? one : (many ?? '${one}s')}';

/// Weekdays (Mon to Fri) between two dates, inclusive.
int schoolDaysBetween(DateTime from, DateTime to) {
  var n = 0;
  for (var d = dateOnly(from); !d.isAfter(dateOnly(to)); d = d.add(const Duration(days: 1))) {
    if (d.weekday <= 5) n++;
  }
  return n;
}

/// Bhutan mobile: 8 digits starting 16, 17 or 77 (as the web prototype checks).
bool isBhutanMobile(String v) => RegExp(r'^(16|17|77)\d{6}$').hasMatch(v.replaceAll(RegExp(r'[\s+]'), '').replaceFirst(RegExp(r'^975'), ''));
bool isEmail(String v) => RegExp(r'^[^@\s]+@[^@\s]+\.[^@\s]+$').hasMatch(v.trim());
String normaliseContact(String v) {
  final t = v.trim().toLowerCase();
  if (t.contains('@')) return t;
  return t.replaceAll(RegExp(r'[\s+]'), '').replaceFirst(RegExp(r'^975'), '');
}
