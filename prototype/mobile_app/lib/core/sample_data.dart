// Sample data for the prototype. Example school: Nazhoen Pelri School,
// Thimphu. "Today" is Monday 8 March 2027. Names and amounts are invented.

import 'format.dart';
import 'models.dart';
import 'store.dart';

class _Rng {
  _Rng(this._s);
  int _s;
  double next() {
    _s = (_s * 1103515245 + 12345) & 0x7fffffff;
    return _s / 0x7fffffff;
  }

  int nextInt(int max) => (next() * max).floor();
  T pick<T>(List<T> l) => l[nextInt(l.length)];
}

const _given = [
  'Tashi',
  'Karma',
  'Sonam',
  'Pema',
  'Dorji',
  'Kinley',
  'Ugyen',
  'Jigme',
  'Tshering',
  'Dechen',
  'Namgay',
  'Yeshi',
  'Choki',
  'Tandin',
  'Sangay',
  'Phuntsho',
  'Rinzin',
  'Thinley',
  'Kezang',
  'Nima',
  'Chimi',
  'Deki',
  'Lhamo',
  'Wangchuk',
  'Tenzin',
  'Norbu',
  'Yangchen',
  'Dawa',
  'Pelden',
  'Zangmo',
];
const _second = ['Dema', 'Wangmo', 'Dorji', 'Tshering', 'Lhamo', 'Choden', 'Wangdi', 'Namgyel', 'Yangzom', 'Tobgay', 'Peldon', 'Gyeltshen', 'Om', 'Zangpo', 'Norbu', 'Seldon'];

const schoolA = 'sch-nps';

// Personas (people you can sign in as).
const pPema = 'p-pema'; // parent of two at NPS
const pKarma = 'p-karma'; // facilitator, class facilitator III A
const pDechen = 'p-dechen'; // facilitator, class facilitator ELC A
const pUgyen = 'p-ugyen'; // facilitator and librarian
const pTshewang = 'p-tshewang'; // principal
const pNamgay = 'p-namgay'; // accountant: in the app as staff only
const pTandin = 'p-tandin'; // student with her own login (VII A)
const pRinzin = 'p-rinzin'; // facilitator with no fixed classes, covering Kinley today

void seed(ProtoStore s) {
  final r = _Rng(20270308);
  s.now = DateTime(2027, 3, 8, 8, 20);
  final today = DateTime(2027, 3, 8);
  final yearStart = DateTime(2027, 2, 15);

  s.schools = [School(id: schoolA, name: 'Nazhoen Pelri School', place: 'Thimphu', logoAsset: 'assets/logo.png', subtitle: 'YDF')];

  // ---- staff ------------------------------------------------------------
  Person staff(String id, String name, String? email, String phone, Set<Role> roles, String position) => Person(
    id: id,
    name: name,
    email: email,
    phone: phone,
    roles: {
      schoolA: {...roles, Role.staff},
    },
    position: position,
  );
  const fac = {Role.facilitator};
  s.people = [
    staff(pDechen, 'Dechen Wangmo', 'dechen.w@nps.example', '17284410', fac, 'Facilitator'),
    staff(pKarma, 'Karma Tenzin', 'karma.t@nps.example', '77129034', fac, 'Facilitator'),
    staff('p-sonamc', 'Sonam Choden', null, '17661208', fac, 'Facilitator'),
    staff(pUgyen, 'Ugyen Dorji', 'ugyen.d@nps.example', '17920077', {Role.facilitator, Role.librarian}, 'Facilitator and librarian'),
    staff('p-pemal', 'Pema Lhamo', 'pema.l@nps.example', '77418820', fac, 'Facilitator'),
    staff('p-jigme', 'Jigme Namgyel', 'jigme.n@nps.example', '17055931', fac, 'Facilitator'),
    staff('p-tshering', 'Tshering Yangzom', 'tshering.y@nps.example', '17773316', fac, 'Facilitator'),
    staff('p-kinley', 'Kinley Wangchuk', null, '77302245', fac, 'Facilitator'),
    staff('p-deki', 'Deki Pelden', 'deki.p@nps.example', '17549902', fac, 'Facilitator'),
    staff(pRinzin, 'Rinzin Dorji', 'rinzin.d@nps.example', '17488310', fac, 'Facilitator (cover and support)'),
    staff(pNamgay, 'Namgay Om', 'accounts@nps.example', '17110482', {}, 'Accountant'),
    staff(pTshewang, 'Tshewang Rinzin', 'principal@nps.example', '17600155', {Role.principal}, 'Principal'),
    staff('p-admin', 'Sonam Wangmo', 'admin@nps.example', '17239987', {}, 'School admin'),
    Person(id: pPema, name: 'Pema Choki', email: 'pema.choki@gmail.com', phone: '17612209', roles: {}),
    Person(id: pTandin, name: 'Tandin Wangmo', email: 'tandin.w@nps.example', phone: '77851204', roles: {}),
  ];

  // ---- sections and timetable --------------------------------------------
  final classFac = {'ELC': pDechen, 'PP': 'p-sonamc', 'I': 'p-pemal', 'II': 'p-jigme', 'III': pKarma, 'IV': 'p-tshering', 'V': 'p-kinley', 'VI': 'p-deki', 'VII': pUgyen};
  s.sections = [for (final c in ProtoStore.classOrder) Section(id: 'sec-$c', schoolId: schoolA, cls: c, name: 'A', classFacilitatorId: classFac[c]!)];

  // Facilitator f teaches section i in (day d, period p) when (i + p + d) % 9 == f.
  // For a fixed day and period that is one section per facilitator: no clashes.
  final rota = [pDechen, 'p-sonamc', 'p-pemal', 'p-jigme', pKarma, 'p-tshering', 'p-kinley', 'p-deki', pUgyen];
  String subjectOf(String f, String cls) {
    final lower = ['ELC', 'PP', 'I', 'II', 'III'].contains(cls);
    return switch (f) {
      pDechen => lower ? 'Env. Studies' : 'Science',
      'p-sonamc' => 'Arts',
      'p-pemal' => 'English',
      'p-jigme' => lower ? 'Health and PE' : 'Social Studies',
      pKarma => 'Mathematics',
      'p-tshering' => 'Values Education',
      'p-kinley' => 'Dzongkha',
      'p-deki' => lower ? 'Reading' : 'ICT',
      _ => 'Library',
    };
  }

  s.timetable = [];
  for (var i = 0; i < 9; i++) {
    final sec = s.sections[i];
    for (var d = 1; d <= 5; d++) {
      for (var p = 1; p <= 7; p++) {
        final f = rota[(i + p + d) % 9];
        s.timetable.add(TimetableSlot(sectionId: sec.id, weekday: d, period: p, subject: subjectOf(f, sec.cls), facilitatorId: f));
      }
    }
  }
  s.subjects = s.timetable.map((t) => t.subject).toSet().toList()..sort();

  // ---- students and guardians ---------------------------------------------
  s.students = [];
  var adm = 1;
  String admNo() => 'NPS-${(adm++).toString().padLeft(4, '0')}';
  Person guardian(String surname) {
    final g = Person(id: s.newId('g'), name: '${r.pick(_given)} ${r.pick(_second)}', phone: '${r.pick(['17', '77', '16'])}${100000 + r.nextInt(899999)}', roles: {});
    if (r.next() < 0.45) g.email = '${g.name.split(' ').first.toLowerCase()}.${10 + r.nextInt(89)}@gmail.com';
    s.people.add(g);
    return g;
  }

  // Named students first.
  s.students.addAll([
    Student(id: 'st-tashi', schoolId: schoolA, name: 'Tashi Dema', sectionId: 'sec-ELC', admNo: admNo(), gender: 'F', dob: DateTime(2022, 5, 14), guardianIds: [pPema]),
    Student(id: 'st-karmay', schoolId: schoolA, name: 'Karma Yeshi', sectionId: 'sec-III', admNo: admNo(), gender: 'M', dob: DateTime(2018, 9, 2), guardianIds: [pPema]),
    Student(id: 'st-sonamt', schoolId: schoolA, name: 'Sonam Tenzin', sectionId: 'sec-I', admNo: admNo(), gender: 'M', dob: DateTime(2020, 11, 21), guardianIds: [pDechen]),
    Student(id: 'st-tandin', schoolId: schoolA, name: 'Tandin Wangmo', sectionId: 'sec-VII', admNo: admNo(), gender: 'F', dob: DateTime(2014, 2, 8), guardianIds: [], loginPersonId: pTandin),
    Student(
      id: 'st-chimi',
      schoolId: schoolA,
      name: 'Chimi Yangzom',
      sectionId: 'sec-III',
      admNo: admNo(),
      gender: 'F',
      dob: DateTime(2018, 4, 30),
      guardianIds: [],
      allergy: 'Peanuts. Carries an adrenaline pen in her school bag.',
      healthNote: 'Mild asthma. Inhaler before sports.',
    ),
  ]);
  // Tandin's parent, and Chimi's.
  final tg = guardian('Wangmo');
  s.students[3].guardianIds.add(tg.id);
  final cg = guardian('Yangzom');
  s.students[4].guardianIds.add(cg.id);

  for (final sec in s.sections.where((x) => x.schoolId == schoolA)) {
    final have = s.students.where((x) => x.sectionId == sec.id).length;
    final want = sec.cls == 'III' ? 18 : 15 + r.nextInt(3);
    final year = 2022 - ProtoStore.classOrder.indexOf(sec.cls);
    for (var k = have; k < want; k++) {
      final g = guardian('');
      final female = r.next() < 0.5;
      final st = Student(
        id: s.newId('st'),
        schoolId: schoolA,
        name:
            '${r.pick(_given)} ${female ? r.pick(['Dema', 'Wangmo', 'Lhamo', 'Choden', 'Yangzom', 'Om', 'Zangmo', 'Peldon']) : r.pick(['Dorji', 'Wangdi', 'Namgyel', 'Tobgay', 'Gyeltshen', 'Zangpo', 'Norbu', 'Tshering'])}',
        sectionId: sec.id,
        admNo: admNo(),
        gender: female ? 'F' : 'M',
        dob: DateTime(year, 1 + r.nextInt(12), 1 + r.nextInt(28)),
        guardianIds: [g.id],
        allergy: r.next() < 0.06 ? r.pick(['Dust. Sneezes in the library.', 'Penicillin.', 'Eggs.']) : null,
      );
      s.students.add(st);
    }
  }
  // Two siblings share a guardian (as the import links them by phone).
  final iv = s.students.where((x) => x.sectionId == 'sec-IV').first;
  final ii = s.students.where((x) => x.sectionId == 'sec-II').first;
  ii.guardianIds
    ..clear()
    ..addAll(iv.guardianIds);

  // ---- attendance history --------------------------------------------------
  s.rollCalls = [];
  s.periodRecords = [];
  for (var d = yearStart; !d.isAfter(today); d = d.add(const Duration(days: 1))) {
    if (d.weekday > 5) continue;
    for (final sec in s.sections) {
      if (sameDay(d, today) && sec.id == 'sec-III') continue; // III A: roll call not yet taken today
      final marks = <String, RollMark>{};
      for (final st in s.students.where((x) => x.sectionId == sec.id)) {
        final x = r.next();
        if (x < 0.035) {
          marks[st.id] = RollMark(Mark.absent);
        } else if (x < 0.05) {
          marks[st.id] = RollMark(Mark.leave, note: 'Family puja');
        } else if (x < 0.06) {
          marks[st.id] = RollMark(Mark.present, leftAtPeriod: 4 + r.nextInt(3), note: 'Picked up by parent');
        }
      }
      // Today's roll calls were taken before the prototype's clock (08:20).
      final minute = 40 + r.nextInt(10) - (sameDay(d, today) ? 35 : 0);
      // Kinley (V A) is on leave today: Rinzin, who covers his periods, took V A's roll call.
      final by = sameDay(d, today) && sec.id == 'sec-V' ? pRinzin : sec.classFacilitatorId;
      s.rollCalls.add(RollCall(sectionId: sec.id, day: dayKey(d), byId: by, at: DateTime(d.year, d.month, d.day, 8, minute), marks: marks));
    }
  }
  void setMark(String studentId, DateTime d, RollMark m) {
    final st = s.student(studentId);
    final rc = s.rollCalls.firstWhere((x) => x.sectionId == st.sectionId && x.day == dayKey(d));
    rc.marks[studentId] = m;
  }

  void clearMarks(String studentId) {
    for (final rc in s.rollCalls) {
      rc.marks.remove(studentId);
    }
  }

  clearMarks('st-karmay');
  clearMarks('st-tashi');
  clearMarks('st-tandin');
  setMark('st-karmay', DateTime(2027, 3, 3), RollMark(Mark.absent));
  setMark('st-karmay', DateTime(2027, 2, 25), RollMark(Mark.present, leftAtPeriod: 5, note: 'Dentist, picked up by mother'));
  setMark('st-tashi', DateTime(2027, 2, 24), RollMark(Mark.leave, note: 'Fever'));
  setMark('st-tashi', DateTime(2027, 2, 25), RollMark(Mark.leave, note: 'Fever'));
  setMark('st-tandin', DateTime(2027, 3, 1), RollMark(Mark.absent));

  // ---- fees -----------------------------------------------------------------
  s.fees = [];
  s.claims = [];
  s.receipts = [];
  void fee(String st, String head, String label, int amount, DateTime due, [int paid = 0]) =>
      s.fees.add(FeeItem(id: s.newId('f'), studentId: st, head: head, label: label, amount: amount, due: due, paid: paid));
  // Tashi: monthly plan.
  fee('st-tashi', 'Admission', 'Admission fee', 5000, DateTime(2027, 2, 10), 5000);
  fee('st-tashi', 'Development', 'Development fee 2027', 3000, DateTime(2027, 2, 28), 3000);
  fee('st-tashi', 'School fee', 'February school fee', 2500, DateTime(2027, 2, 15), 2500);
  fee('st-tashi', 'School fee', 'March school fee', 2500, DateTime(2027, 3, 5));
  fee('st-tashi', 'School fee', 'April school fee', 2500, DateTime(2027, 4, 5));
  // Karma Yeshi: half-yearly plan, part paid, plus a program.
  fee('st-karmay', 'Development', 'Development fee 2027', 3000, DateTime(2027, 2, 28), 3000);
  fee('st-karmay', 'School fee', 'School fee, first half 2027', 14000, DateTime(2027, 2, 28), 8000);
  fee('st-karmay', 'Enrichment program', 'Art club, March', 800, DateTime(2027, 3, 10));
  fee('st-karmay', 'School fee', 'School fee, second half 2027', 14000, DateTime(2027, 7, 31));
  fee('st-sonamt', 'School fee', 'School fee for 2027', 26000, DateTime(2027, 2, 28), 26000);
  // Everyone else: annual or half-yearly, some overdue.
  for (final st in s.students.where((x) => x.schoolId == schoolA && !['st-tashi', 'st-karmay', 'st-sonamt'].contains(x.id))) {
    final x = r.next();
    if (x < 0.5) {
      fee(st.id, 'School fee', 'School fee for 2027', 26000, DateTime(2027, 2, 28), x < 0.42 ? 26000 : 13000);
    } else {
      fee(st.id, 'School fee', 'School fee, first half 2027', 14000, DateTime(2027, 2, 28), x < 0.85 ? 14000 : 0);
      fee(st.id, 'School fee', 'School fee, second half 2027', 14000, DateTime(2027, 7, 31));
    }
  }
  s.claims.add(
    PaymentClaim(
      id: 'c-1',
      studentId: 'st-karmay',
      byId: pPema,
      amount: 8000,
      journalNo: '784512',
      paidOn: DateTime(2027, 2, 20),
      sentAt: DateTime(2027, 2, 20, 19, 4),
      status: ClaimStatus.confirmed,
      receiptNo: 'NPS-R-2027-00388',
    ),
  );
  s.claims.add(
    PaymentClaim(
      id: 'c-2',
      studentId: 'st-tashi',
      byId: pPema,
      amount: 2500,
      journalNo: '230917',
      paidOn: DateTime(2027, 2, 14),
      sentAt: DateTime(2027, 2, 14, 20, 11),
      status: ClaimStatus.confirmed,
      receiptNo: 'NPS-R-2027-00301',
    ),
  );
  s.receipts.addAll([
    Receipt(no: 'NPS-R-2027-00388', studentId: 'st-karmay', amount: 8000, method: 'Bank transfer, journal 784512', date: DateTime(2027, 2, 22, 10, 15), lines: ['School fee, first half 2027: Nu. 8,000']),
    Receipt(no: 'NPS-R-2027-00301', studentId: 'st-tashi', amount: 2500, method: 'Bank transfer, journal 230917', date: DateTime(2027, 2, 15, 9, 40), lines: ['February school fee: Nu. 2,500']),
    Receipt(
      no: 'NPS-R-2027-00122',
      studentId: 'st-tashi',
      amount: 8000,
      method: 'Cash at the office',
      date: DateTime(2027, 2, 8, 11, 2),
      lines: ['Admission fee: Nu. 5,000', 'Development fee 2027: Nu. 3,000'],
    ),
  ]);

  // ---- assignments -------------------------------------------------------------
  s.assignments = [];
  s.submissions = [];
  // Set three days before it is due, and by last Friday at the latest, so it
  // has already gone out with that day's diary.
  final lastFriday = DateTime(2027, 3, 5, 14);
  DateTime setOn(DateTime due) {
    final d = due.subtract(const Duration(days: 3));
    return d.isAfter(lastFriday) ? lastFriday : d;
  }

  Assignment work(String id, String sec, String subj, String by, String title, String text, DateTime due, HandIn h, {int? max, String? file, DateTime? set}) {
    final a = Assignment(
      id: id,
      sectionId: sec,
      subject: subj,
      facilitatorId: by,
      title: title,
      instructions: text,
      due: due,
      handIn: h,
      setAt: set ?? setOn(due),
      attachment: file,
      maxMark: max,
    );
    s.assignments.add(a);
    return a;
  }

  work(
    'a-read',
    'sec-III',
    'English',
    'p-pemal',
    'Reading log',
    'Read any storybook for 20 minutes tonight. Ask your child to tell you what happened in the story.',
    DateTime(2027, 3, 8, 20),
    HandIn.tick,
    set: DateTime(2027, 3, 5, 14),
  );
  work(
    'a-flower',
    'sec-III',
    'Env. Studies',
    pDechen,
    'Parts of a flower',
    'Draw a flower and label the petal, sepal, stamen and pistil.',
    DateTime(2027, 3, 9, 9),
    HandIn.photo,
    max: 10,
    file: 'flower_parts.pdf',
    set: DateTime(2027, 3, 5, 11),
  );
  final frac = work(
    'a-frac',
    'sec-III',
    'Mathematics',
    pKarma,
    'Fractions worksheet',
    'Complete the worksheet. Show your working.',
    DateTime(2027, 3, 5, 9),
    HandIn.photo,
    max: 10,
    file: 'fractions_ws3.pdf',
  );
  work('a-hand', 'sec-III', 'Dzongkha', 'p-kinley', 'Handwriting practice', 'Copy page 12 of the Dzongkha reader, two times, neatly.', DateTime(2027, 3, 5, 9), HandIn.photo);
  work('a-tables', 'sec-III', 'Mathematics', pKarma, 'Times tables practice', 'Learn the 6, 7 and 8 times tables. Short test in class.', DateTime(2027, 3, 10, 9), HandIn.inClass, max: 20);
  work('a-mango', 'sec-ELC', 'Arts', 'p-sonamc', 'Colour the mango', 'Colour the mango picture with your child. Bring it back in the folder.', DateTime(2027, 3, 9, 9), HandIn.tick);
  work(
    'a-shapes',
    'sec-ELC',
    'Env. Studies',
    pDechen,
    'Find three round things',
    'Help your child find three round things at home and take one photo of them together.',
    DateTime(2027, 3, 11, 9),
    HandIn.photo,
  );
  final alg = work('a-alg', 'sec-VII', 'Mathematics', pKarma, 'Algebra exercise 4B', 'Questions 1 to 12 on page 58. Show every step.', DateTime(2027, 3, 5, 9), HandIn.photo, max: 20);
  work(
    'a-water',
    'sec-VII',
    'Science',
    pDechen,
    'Water cycle poster',
    'Make an A3 poster of the water cycle. Label evaporation, condensation, precipitation and collection.',
    DateTime(2027, 3, 11, 9),
    HandIn.photo,
    max: 20,
  );
  work(
    'a-essay',
    'sec-VII',
    'English',
    'p-pemal',
    'Essay: My village',
    'Write 300 words about your village or neighbourhood. Type it or write it and take a photo.',
    DateTime(2027, 3, 12, 9),
    HandIn.photo,
    max: 25,
  );
  work('a-mapq', 'sec-VII', 'Social Studies', 'p-jigme', 'Dzongkhag map quiz', 'Learn the 20 dzongkhags and their headquarters. Quiz in class.', DateTime(2027, 3, 9, 10), HandIn.inClass, max: 20);

  // Fractions: most handed in; some marked.
  final iii = s.students.where((x) => x.sectionId == 'sec-III').toList();
  for (var k = 0; k < iii.length; k++) {
    final sub = s.submission(frac.id, iii[k].id);
    if (k % 6 == 5) continue; // not handed in
    sub
      ..status = SubStatus.submitted
      ..photos = 1 + r.nextInt(2)
      ..at = DateTime(2027, 3, k % 7 == 3 ? 5 : 4, 18 + r.nextInt(3), r.nextInt(59))
      ..byId = iii[k].guardianIds.firstOrNull;
    if (k < 9) {
      sub
        ..mark = 6 + r.nextInt(5)
        ..markedAt = DateTime(2027, 3, 5, 15);
    }
  }
  s.submission(frac.id, 'st-karmay')
    ..status = SubStatus.submitted
    ..photos = 2
    ..at = DateTime(2027, 3, 4, 19, 12)
    ..byId = pPema
    ..mark = 9
    ..comment = 'Neat working. Check question 7 again.'
    ..markedAt = DateTime(2027, 3, 5, 15, 20);
  s.submission(alg.id, 'st-tandin')
    ..status = SubStatus.submitted
    ..files = ['algebra_4b.pdf']
    ..at = DateTime(2027, 3, 4, 21, 40)
    ..byId = pTandin
    ..mark = 17
    ..comment = 'Good. Questions 9 and 11: watch the signs.'
    ..markedAt = DateTime(2027, 3, 5, 14);

  // Kinley's periods today are covered by Rinzin, who has no fixed classes.
  s.substitutions = [
    for (final t in s.timetable.where((t) => t.facilitatorId == 'p-kinley' && t.weekday == 1))
      Substitution(day: dayKey(today), sectionId: t.sectionId, period: t.period, absentId: 'p-kinley', coverId: pRinzin),
  ];

  // ---- class diary ----------------------------------------------------------------
  // Every period of every school day has a line saying what was taught, written
  // by the facilitator who took the class (or the cover), at the end of the
  // period. Some periods add homework. Parents read it by class, in timetable order.
  s.diary = [];
  s.signatures = [];
  final diaryDays = [for (var d = 1; d <= 5; d++) DateTime(2027, 3, d), today];
  for (final sec in s.sections) {
    final lower = ['ELC', 'PP', 'I', 'II', 'III'].contains(sec.cls);
    for (var di = 0; di < diaryDays.length; di++) {
      final d = diaryDays[di];
      for (final t in s.classesOn(sec.id, d)) {
        final start = ProtoStore.periodTimes[t.period - 1].split(':').map(int.parse).toList();
        final end = DateTime(d.year, d.month, d.day, start[0], start[1] + 40);
        final bank = _taught(t.subject, sec.cls, lower);
        s.diary.add(
          DiaryEntry(
            id: s.newId('d'),
            sectionId: sec.id,
            day: dayKey(d),
            subject: t.subject,
            facilitatorId: t.facilitatorId,
            kind: DiaryKind.classwork,
            text: bank[(di + t.period) % bank.length],
            at: end,
            period: t.period,
          ),
        );
        final hw = _homework[t.subject];
        if (hw != null && (di + t.period + sec.cls.length) % 3 == 0) {
          s.diary.add(
            DiaryEntry(
              id: s.newId('d'),
              sectionId: sec.id,
              day: dayKey(d),
              subject: t.subject,
              facilitatorId: t.facilitatorId,
              kind: DiaryKind.homework,
              text: hw[(di + t.period) % hw.length],
              at: end.add(const Duration(minutes: 2)),
              period: t.period,
            ),
          );
        }
      }
    }
  }
  void note(String sec, DateTime d, String subj, String by, String text, {String? forStudent}) {
    final slot = s.classesOn(sec, d).where((t) => t.subject == subj).firstOrNull;
    s.diary.add(
      DiaryEntry(
        id: s.newId('d'),
        sectionId: sec,
        day: dayKey(d),
        subject: subj,
        facilitatorId: by,
        kind: DiaryKind.note,
        text: text,
        at: DateTime(d.year, d.month, d.day, 15, 5),
        forStudentId: forStudent,
        period: slot?.period,
      ),
    );
  }

  note('sec-ELC', DateTime(2027, 3, 4), 'Arts', 'p-sonamc', 'Please send an old shirt for painting.');
  note('sec-III', DateTime(2027, 3, 5), 'Mathematics', pKarma, 'Karma did very well in the fractions game today.', forStudent: 'st-karmay');
  note('sec-III', DateTime(2027, 3, 5), 'English', 'p-pemal', 'Reading log over the weekend. Tick it in the app.');
  note('sec-III', DateTime(2027, 3, 3), 'Env. Studies', pDechen, 'Bring a leaf from home tomorrow.');
  for (final st in s.students.where((x) => x.schoolId == schoolA)) {
    for (final d in diaryDays.where((d) => !sameDay(d, today))) {
      if (st.id == 'st-karmay' && d.day == 5) continue; // Pema has not signed Friday yet
      if (st.id == 'st-karmay' && d.day == 3) continue; // nor Wednesday (Karma was absent): can sign late
      if (r.next() < (d.day == 5 ? 0.3 : 0.15)) continue;
      final g = st.guardianIds.firstOrNull ?? st.loginPersonId;
      if (g == null) continue;
      s.signatures.add(DiarySignature(studentId: st.id, day: dayKey(d), byId: g, at: DateTime(d.year, d.month, d.day, 18 + r.nextInt(4), r.nextInt(59))));
    }
  }
  s.signatures.firstWhere((g) => g.studentId == 'st-karmay' && g.day == '2027-03-04').reply = 'Thank you. He practised the spellings with his sister.';

  // ---- results ----------------------------------------------------------------------
  s.terms = [
    Term(id: 't-2026-1', name: 'Term 1', year: 2026, order: 1, approved: true),
    Term(id: 't-2026-2', name: 'Term 2', year: 2026, order: 2, approved: true),
    Term(id: 't-2027-1', name: 'Term 1', year: 2027, order: 3, open: true),
  ];
  s.assessments = [
    for (final t in s.terms) ...[
      Assessment(id: '${t.id}-ut', termId: t.id, kind: AssessmentKind.unitTest, name: t.name == 'Term 1' ? 'Unit test 1' : 'Unit test 2', weight: 20, outOf: 25),
      Assessment(id: '${t.id}-exam', termId: t.id, kind: AssessmentKind.exam, name: t.name == 'Term 1' ? 'Mid-term exam' : 'Annual exam', weight: 80, outOf: 100),
    ],
    Assessment(
      id: 'ct-frac',
      termId: 't-2027-1',
      kind: AssessmentKind.classTest,
      name: 'Class test: fractions',
      weight: 0,
      outOf: 10,
      sectionId: 'sec-III',
      subject: 'Mathematics',
      date: DateTime(2027, 3, 3),
    ),
  ];
  s.rubric = Rubric(id: 'rb-1', name: 'Learning skills', criteria: ['Understanding', 'Application', 'Presentation', 'Teamwork'], levels: ['Beginning', 'Developing', 'Proficient', 'Excellent']);
  s.markBook = MarkBook();
  for (final st in s.students.where((x) => x.schoolId == schoolA && x.sectionId != 'sec-ELC')) {
    final ability = 0.55 + r.next() * 0.4;
    final subs = s.subjectsFor(st.sectionId);
    for (final t in s.terms.where((t) => t.approved)) {
      final grow = t.order * 0.03;
      for (final sj in subs) {
        final a = (ability + grow + (r.next() - 0.5) * 0.15).clamp(0.3, 0.99);
        s.markBook.setMark(st.id, sj, '${t.id}-ut', (a * 25).round());
        s.markBook.setMark(st.id, sj, '${t.id}-exam', (a * 100 - 4 + r.nextInt(8)).round().clamp(0, 100));
        for (final c in s.rubric.criteria) {
          s.markBook.setLevel(st.id, sj, t.id, c, (a * 4 - 0.6 + r.next() * 0.8).floor().clamp(0, 3));
        }
      }
      s.markBook.remarks['${st.id}|${t.id}'] = r.pick([
        'A cheerful learner who works well with others.',
        'Reads with growing confidence. Keep practising number facts at home.',
        'Asks good questions. Needs to complete homework on time.',
        'Steady progress this term. Well done.',
      ]);
    }
  }
  // Karma Yeshi: improving in Mathematics, needs support in Dzongkha.
  void km(String sj, String t, int unit, int exam) {
    s.markBook.setMark('st-karmay', sj, '$t-ut', unit);
    s.markBook.setMark('st-karmay', sj, '$t-exam', exam);
  }

  km('Mathematics', 't-2026-1', 16, 64);
  km('Mathematics', 't-2026-2', 19, 78);
  km('Dzongkha', 't-2026-1', 15, 58);
  km('Dzongkha', 't-2026-2', 14, 52);
  // Unit test 1 of 2027, entered so far by Karma Tenzin for III A Mathematics.
  for (final st in iii.take(12)) {
    s.markBook.setMark(st.id, 'Mathematics', 't-2027-1-ut', 9 + r.nextInt(17));
  }
  // His class test on 3 March, marked for everyone.
  for (var i = 0; i < iii.length; i++) {
    s.markBook.setMark(iii[i].id, 'Mathematics', 'ct-frac', 5 + (i * 3) % 6);
  }
  // VI A and VII A Term 2 2026 waiting for the principal (submitted late).
  s.resultsApprovals = [
    ResultsApproval(id: 'ra-1', sectionId: 'sec-VI', termId: 't-2026-2', submittedById: 'p-deki', at: DateTime(2027, 3, 4, 16, 2)),
    ResultsApproval(id: 'ra-2', sectionId: 'sec-VII', termId: 't-2026-2', submittedById: pUgyen, at: DateTime(2027, 3, 5, 12, 30)),
  ];

  // ---- library ------------------------------------------------------------------------
  var acc = 1;
  Book book(String title, String author, int copies) => Book(id: s.newId('b'), title: title, author: author, copies: [for (var i = 0; i < copies; i++) 'NPS-${(acc++).toString().padLeft(5, '0')}']);
  s.books = [
    book('The Giving Tree', 'Shel Silverstein', 2),
    book('Charlotte\'s Web', 'E. B. White', 3),
    book('Folktales of Bhutan', 'Kunzang Choden', 4),
    book('The Very Hungry Caterpillar', 'Eric Carle', 2),
    book('Matilda', 'Roald Dahl', 2),
    book('The Little Prince', 'Antoine de Saint-Exupery', 2),
    book('Wonder', 'R. J. Palacio', 2),
    book('Science Encyclopedia for Children', 'Various', 1),
    book('Ap Bokto', 'Kunzang Choden', 3),
    book('Brown Bear, Brown Bear', 'Bill Martin Jr.', 2),
    book('Harry Potter and the Philosopher\'s Stone', 'J. K. Rowling', 3),
    book('Atlas of the World', 'Various', 1),
  ];
  s.loans = [];
  void loan(int bookIdx, int copy, String borrower, bool isStudent, DateTime out) =>
      s.loans.add(Loan(id: s.newId('l'), accession: s.books[bookIdx].copies[copy], borrowerId: borrower, borrowerIsStudent: isStudent, out: out, due: out.add(const Duration(days: 14))));
  loan(0, 0, 'st-karmay', true, DateTime(2027, 2, 18)); // overdue
  loan(4, 0, 'st-tandin', true, DateTime(2027, 3, 1));
  loan(10, 1, 'st-tandin', true, DateTime(2027, 2, 26));
  loan(7, 0, pKarma, false, DateTime(2027, 2, 15)); // a facilitator's own loan, overdue
  loan(2, 0, pKarma, false, DateTime(2027, 3, 3));
  loan(3, 0, 'st-tashi', true, DateTime(2027, 3, 3));
  final others = s.students.where((x) => x.schoolId == schoolA && x.sectionId != 'sec-ELC').toList();
  for (var k = 0; k < 9; k++) {
    final b = 1 + r.nextInt(s.books.length - 1);
    final copy = s.books[b].copies.last;
    if (s.loans.any((l) => l.accession == copy)) continue;
    s.loans.add(
      Loan(
        id: s.newId('l'),
        accession: copy,
        borrowerId: others[r.nextInt(others.length)].id,
        borrowerIsStudent: true,
        out: DateTime(2027, 2, 15 + r.nextInt(18)),
        due: DateTime(2027, 3, 1 + r.nextInt(16)),
      ),
    );
  }

  // ---- enrichment programs --------------------------------------------------------------
  List<String> pickStudents(List<String> classes, int n) {
    final pool = s.students.where((x) => classes.contains(s.section(x.sectionId).cls) && x.schoolId == schoolA).map((x) => x.id).toList();
    pool.shuffle();
    return pool.take(n).toList();
  }

  s.programs = [
    Program(
      id: 'pg-art',
      schoolId: schoolA,
      name: 'Art club',
      instructorId: 'p-sonamc',
      schedule: 'Wed and Fri, 15:30 to 16:30',
      classes: ['I', 'II', 'III', 'IV'],
      places: 12,
      monthlyFee: 800,
      enrolledIds: [
        'st-karmay',
        ...pickStudents(['I', 'II', 'IV'], 8),
      ],
      waitlistIds: [],
    ),
    Program(
      id: 'pg-foot',
      schoolId: schoolA,
      name: 'Football',
      instructorId: 'p-jigme',
      schedule: 'Tue and Thu, 15:30 to 16:45',
      classes: ['III', 'IV', 'V', 'VI', 'VII'],
      places: 20,
      monthlyFee: 600,
      enrolledIds: pickStudents(['IV', 'V', 'VI', 'VII'], 14),
      waitlistIds: [],
    ),
    Program(
      id: 'pg-callig',
      schoolId: schoolA,
      name: 'Dzongkha calligraphy',
      instructorId: 'p-kinley',
      schedule: 'Mon, 15:30 to 16:30',
      classes: ['III', 'IV', 'V', 'VI', 'VII'],
      places: 10,
      monthlyFee: 700,
      enrolledIds: [
        'st-tandin',
        ...pickStudents(['IV', 'V', 'VI'], 9),
      ],
      waitlistIds: pickStudents(['V', 'VI'], 2),
    ),
    Program(
      id: 'pg-robot',
      schoolId: schoolA,
      name: 'Robotics',
      instructorId: 'p-deki',
      schedule: 'Sat, 10:00 to 12:00',
      classes: ['V', 'VI', 'VII'],
      places: 8,
      monthlyFee: 1200,
      enrolledIds: pickStudents(['V', 'VI', 'VII'], 5),
      waitlistIds: [],
    ),
  ];
  for (final d in [DateTime(2027, 3, 3), DateTime(2027, 3, 5)]) {
    s.programs[0].sessions[dayKey(d)] = {for (final id in s.programs[0].enrolledIds) id: r.next() > 0.1};
  }
  // Dechen Wangmo asked for a place in Art club for her son: the office answers
  // it in the prototype controls.
  s.programs[0].enrolledIds.remove('st-sonamt');
  s.programRequests = [ProgramRequest(id: 'pq-1', programId: 'pg-art', studentId: 'st-sonamt', byId: pDechen, at: DateTime(2027, 3, 6, 19, 30))];

  // ---- admissions ------------------------------------------------------------------------
  s.applications = [
    Application(
      id: 'ap-1',
      schoolId: schoolA,
      parentId: pPema,
      childName: 'Dorji Wangchuk',
      dob: DateTime(2023, 6, 18),
      gender: 'M',
      cls: 'ELC',
      docs: {'Birth certificate': true, 'Passport size photo': false, 'Immunisation card': true},
      at: DateTime(2027, 3, 2, 20, 15),
      status: AppStatus.documentsMissing,
    )..history.addAll(['Tue 2 Mar: Submitted', 'Thu 4 Mar: Documents missing. Please add a passport size photo.']),
    Application(
      id: 'ap-2',
      schoolId: schoolA,
      parentId: pDechen,
      childName: 'Pelden Tenzin',
      dob: DateTime(2022, 1, 9),
      gender: 'F',
      cls: 'PP',
      docs: {'Birth certificate': true, 'Passport size photo': true, 'Immunisation card': true},
      at: DateTime(2027, 3, 6, 18, 40),
    )..history.add('Sat 6 Mar: Submitted'),
  ];

  // ---- staff attendance, leave, payslips, appraisal ------------------------------------------
  s.staffDays = [];
  final staffIds = s.staffAt(schoolA).map((p) => p.id).toList();
  for (var d = yearStart; !d.isAfter(today); d = d.add(const Duration(days: 1))) {
    if (d.weekday > 5) continue;
    for (final id in staffIds) {
      if (sameDay(d, today)) {
        if (id == 'p-kinley') {
          s.staffDays.add(StaffDay(personId: id, day: dayKey(d), mark: StaffMark.leave));
        } else if (id != pKarma && id != 'p-tshering' && id != pNamgay) {
          s.staffDays.add(StaffDay(personId: id, day: dayKey(d), mark: StaffMark.present, inAt: DateTime(2027, 3, 8, 7, 50 + r.nextInt(25))));
        }
        continue;
      }
      final leave = (id == pKarma && sameDay(d, DateTime(2027, 2, 22))) || (id == 'p-deki' && sameDay(d, DateTime(2027, 3, 1)));
      s.staffDays.add(
        StaffDay(
          personId: id,
          day: dayKey(d),
          mark: leave ? StaffMark.leave : StaffMark.present,
          inAt: leave ? null : DateTime(d.year, d.month, d.day, 7, 45 + r.nextInt(30)),
          byOffice: r.next() < 0.1,
        ),
      );
    }
  }

  s.leaveTypes = [
    LeaveType(id: 'lt-casual', name: 'Casual leave', perYear: 10),
    LeaveType(id: 'lt-medical', name: 'Medical leave', perYear: 10),
    LeaveType(id: 'lt-earned', name: 'Earned leave', perYear: 12, carriedForward: 4),
    LeaveType(id: 'lt-paternity', name: 'Paternity leave', perYear: 10),
    LeaveType(id: 'lt-maternity', name: 'Maternity leave', perYear: 180),
  ];
  s.leaveRequests = [
    LeaveRequest(
      id: 'lv-1',
      schoolId: schoolA,
      personId: pKarma,
      typeId: 'lt-medical',
      from: DateTime(2027, 2, 22),
      to: DateTime(2027, 2, 22),
      days: 1,
      reason: 'Fever, doctor visit.',
      at: DateTime(2027, 2, 22, 6, 30),
      status: LeaveStatus.approved,
    )..decidedById = pTshewang,
    LeaveRequest(
      id: 'lv-2',
      schoolId: schoolA,
      personId: 'p-deki',
      typeId: 'lt-casual',
      from: DateTime(2027, 3, 1),
      to: DateTime(2027, 3, 1),
      days: 1,
      reason: 'Family puja.',
      at: DateTime(2027, 2, 25, 17),
      status: LeaveStatus.approved,
    )..decidedById = pTshewang,
    LeaveRequest(
      id: 'lv-3',
      schoolId: schoolA,
      personId: 'p-kinley',
      typeId: 'lt-casual',
      from: DateTime(2027, 3, 8),
      to: DateTime(2027, 3, 9),
      days: 2,
      reason: 'Travelling to Trashigang for a family wedding.',
      at: DateTime(2027, 3, 2, 15),
      status: LeaveStatus.approved,
    )..decidedById = pTshewang,
    LeaveRequest(
      id: 'lv-4',
      schoolId: schoolA,
      personId: 'p-deki',
      typeId: 'lt-casual',
      from: DateTime(2027, 3, 12),
      to: DateTime(2027, 3, 12),
      days: 1,
      reason: 'Annual choku at home.',
      at: DateTime(2027, 3, 5, 16, 40),
    ),
    LeaveRequest(
      id: 'lv-5',
      schoolId: schoolA,
      personId: 'p-jigme',
      typeId: 'lt-earned',
      from: DateTime(2027, 3, 15),
      to: DateTime(2027, 3, 17),
      days: 3,
      reason: 'Taking my father for treatment in Mongar.',
      at: DateTime(2027, 3, 6, 9, 5),
    ),
  ];

  s.payslips = [];
  final basics = {pTshewang: 52000, pNamgay: 31000, 'p-admin': 26000, pUgyen: 34000, pKarma: 33500, pDechen: 36000};
  for (final id in staffIds) {
    final basic = basics[id] ?? 28000 + (id.hashCode % 6) * 1000;
    final isFac = s.person(id).roles[schoolA]!.contains(Role.facilitator);
    for (final m in [1, 2]) {
      final earn = [PayLine('Basic pay', basic), if (isFac) PayLine('Teaching allowance', (basic * 0.15).round()), const PayLine('House rent allowance', 3000)];
      final gross = earn.fold(0, (a, l) => a + l.amount);
      final ded = [
        PayLine('Provident fund (10%)', (basic * 0.10).round()),
        const PayLine('Group insurance', 500),
        PayLine('Health contribution (1%)', (gross * 0.01).round()),
        PayLine('Income tax (TDS)', ((gross - 25000).clamp(0, 999999) * 0.1).round()),
      ];
      s.payslips.add(Payslip(id: s.newId('ps'), personId: id, month: DateTime(2027, m), earnings: earn, deductions: ded, paidOn: DateTime(2027, m, m == 2 ? 26 : 28)));
    }
  }

  const criteria = ['Planning and preparation', 'Teaching and learning', 'Care for students', 'Working with parents', 'Teamwork and growth'];
  s.appraisals = [
    for (final id in staffIds.where((x) => x != pTshewang)) Appraisal(id: s.newId('ap'), personId: id, year: 2027, criteria: criteria, reviewerId: pTshewang),
    Appraisal(id: 'ap-k26', personId: pKarma, year: 2026, criteria: criteria, reviewerId: pTshewang, stage: AppraisalStage.done)
      ..self.addAll({for (final c in criteria) c: 4})
      ..review.addAll({criteria[0]: 4, criteria[1]: 5, criteria[2]: 4, criteria[3]: 3, criteria[4]: 4})
      ..selfComment = 'I started the maths games corner and want to improve how I talk with parents.'
      ..reviewComment = 'Strong classroom practice; students enjoy mathematics. Next year: more regular contact with parents.'
      ..finalRating = 'Very good',
  ];

  s.bills = [
    Bill(
      id: 'bl-1',
      schoolId: schoolA,
      supplier: 'Norling Stationery',
      description: 'Exam answer sheets and printer paper for Term 1',
      amount: 18400,
      date: DateTime(2027, 3, 4),
      raisedById: pNamgay,
      account: 'Stationery and printing',
    ),
    Bill(
      id: 'bl-2',
      schoolId: schoolA,
      supplier: 'Changzamtog Furniture Works',
      description: '10 student desks and chairs for III A',
      amount: 42000,
      date: DateTime(2027, 3, 5),
      raisedById: pNamgay,
      account: 'Furniture',
    ),
    Bill(
      id: 'bl-3',
      schoolId: schoolA,
      supplier: 'Druk Water Supplies',
      description: 'Water filter service, February',
      amount: 12500,
      date: DateTime(2027, 2, 26),
      raisedById: pNamgay,
      account: 'Repairs and maintenance',
      status: BillStatus.approved,
    ),
  ];

  // ---- discipline -------------------------------------------------------------------
  final iiiOthers = s.students.where((x) => x.sectionId == 'sec-III' && x.id != 'st-karmay' && x.id != 'st-chimi').toList();
  DisciplineRecord rec(String st, DateTime d, String cat, String text, String action, Severity sev, String by) =>
      DisciplineRecord(id: s.newId('dc'), studentId: st, date: d, category: cat, description: text, action: action, severity: sev, recordedById: by, at: DateTime(d.year, d.month, d.day, 14, 30));
  s.discipline = [
    rec('st-karmay', DateTime(2027, 2, 23), 'Homework not done', 'Mathematics homework not done two days in a row.', 'Spoken to', Severity.minor, pKarma)
      ..acknowledgedAt = DateTime(2027, 2, 23, 19, 40)
      ..acknowledgedById = pPema
      ..parentReply = 'Sorry, we were travelling. He will catch up this week.',
    rec('st-karmay', DateTime(2027, 3, 4), 'Disturbing the class', 'Talking and moving around during the Dzongkha lesson after being asked to stop.', 'Spoken to', Severity.minor, 'p-kinley'),
    rec(iiiOthers[0].id, DateTime(2027, 3, 2), 'Hurting others', 'Pushed a classmate during break. The classmate was not hurt.', 'Meeting with parents', Severity.serious, pKarma),
    rec(iiiOthers[1].id, DateTime(2027, 3, 5), 'Uniform', 'Came without the school gho on Friday.', 'Parents informed', Severity.minor, pKarma),
    rec('st-tandin', DateTime(2027, 2, 26), 'Mobile phone', 'Used a mobile phone in the ICT class.', 'Spoken to', Severity.minor, 'p-deki')
      ..acknowledgedAt = DateTime(2027, 2, 26, 20, 5)
      ..acknowledgedById = tg.id,
    rec(
      s.students.firstWhere((x) => x.sectionId == 'sec-VI').id,
      DateTime(2027, 3, 3),
      'Damage to property',
      'Broke a window latch while playing football in the corridor.',
      'Sent to the principal',
      Severity.serious,
      'p-jigme',
    ),
  ];

  // ---- notifications -------------------------------------------------------------------
  s.notifications = [];
  void n(String to, DateTime at, String title, String body, String kind, NotifTarget? target, {bool read = true, bool email = false, String school = schoolA, String? child}) =>
      s.notifications.add(AppNotification(id: s.newId('n'), personId: to, schoolId: school, title: title, body: body, at: at, kind: kind, target: target, read: read, email: email, studentId: child));
  n(
    pPema,
    DateTime(2027, 3, 3, 8, 52),
    'Karma is absent today',
    'Karma Yeshi was marked absent at roll call in III A, Wed 3 Mar. If this is wrong, call the school office.',
    'absence',
    const NotifTarget(HomeSection.parentAttendance),
    child: 'st-karmay',
  );
  n(
    pPema,
    DateTime(2027, 3, 5, 15, 20),
    'Marked: Fractions worksheet',
    'Karma Yeshi got 9 out of 10 in Mathematics.',
    'mark',
    const NotifTarget(HomeSection.parentWork),
    read: false,
    child: 'st-karmay',
  );
  n(pPema, DateTime(2027, 3, 5, 15, 30), 'Diary for Fri 5 Mar', 'III A: 5 entries and a note for you. ELC A: 2 entries.', 'diary', const NotifTarget(HomeSection.parentWork), read: false);
  n(
    pPema,
    DateTime(2027, 3, 6, 9),
    'Fees overdue',
    'Tashi Dema: March school fee Nu. 2,500 was due on 5 Mar. Karma Yeshi: Nu. 6,000 school fee overdue since 28 Feb.',
    'fee',
    const NotifTarget(HomeSection.parentFees),
    read: false,
    email: true,
  );
  n(
    pPema,
    DateTime(2027, 3, 4, 9, 10),
    'Admission update',
    'Dorji Wangchuk, ELC 2028: documents missing. Please add a passport size photo.',
    'admission',
    const NotifTarget(HomeSection.parentAdmissions),
  );
  n(
    pPema,
    DateTime(2027, 3, 4, 14, 30),
    'Discipline note: Karma',
    'Disturbing the class, Thu 4 Mar. Talking and moving around during the Dzongkha lesson after being asked to stop.',
    'discipline',
    const NotifTarget(HomeSection.parentDiscipline),
    read: false,
    child: 'st-karmay',
  );
  n(
    pPema,
    DateTime(2027, 3, 7, 8),
    'Book overdue',
    'Karma Yeshi: The Giving Tree was due back on Thu 4 Mar.',
    'library',
    const NotifTarget(HomeSection.parentLibrary),
    read: false,
    child: 'st-karmay',
  );
  n(pKarma, DateTime(2027, 2, 22, 7, 15), 'Leave approved', 'Medical leave on Mon 22 Feb was approved by Tshewang Rinzin.', 'leave', const NotifTarget(HomeSection.staffLeave));
  n(pKarma, DateTime(2027, 2, 26, 12), 'Payslip for February', 'Your February payslip is ready.', 'payslip', const NotifTarget(HomeSection.staffPayslips), read: false);
  n(pKarma, DateTime(2027, 3, 4, 19, 12), '15 of 18 handed in', 'Fractions worksheet, III A. 3 still to hand in.', 'assignment', const NotifTarget(HomeSection.facilitatorWork), read: false);
  n(pTshewang, DateTime(2027, 3, 6, 9, 5), 'Leave request', 'Jigme Namgyel asked for 3 days of earned leave, 15 to 17 Mar.', 'leave', const NotifTarget(HomeSection.principalApprovals), read: false);
  n(pTshewang, DateTime(2027, 3, 5, 16, 40), 'Leave request', 'Deki Pelden asked for 1 day of casual leave, Fri 12 Mar.', 'leave', const NotifTarget(HomeSection.principalApprovals), read: false);
  n(
    pTshewang,
    DateTime(2027, 3, 5, 11),
    'Bill needs approval',
    'Changzamtog Furniture Works, Nu. 42,000, raised by Namgay Om.',
    'approval',
    const NotifTarget(HomeSection.principalApprovals),
    read: false,
  );
  n(pTshewang, DateTime(2027, 3, 5, 12, 30), 'Results submitted', 'VII A Term 2 2026 results are ready for your approval.', 'approval', const NotifTarget(HomeSection.principalApprovals), read: false);
  n(pTandin, DateTime(2027, 3, 5, 14), 'Marked: Algebra exercise 4B', 'You got 17 out of 20 in Mathematics.', 'mark', const NotifTarget(HomeSection.studentWork), read: false, child: 'st-tandin');
  n(
    pTandin,
    DateTime(2027, 3, 5, 15, 30),
    'Class diary for Fri 5 Mar',
    'VII A. Homework: Science, Water cycle poster; English, Essay: My village; Social Studies, Dzongkhag map quiz.',
    'diary',
    const NotifTarget(HomeSection.studentWork),
    read: false,
    child: 'st-tandin',
  );
  final overdue = s.overdueLoans.length;
  n(
    pUgyen,
    DateTime(2027, 3, 8, 7, 30),
    '$overdue books overdue',
    'The overdue list has $overdue books. Send reminders from Overdue.',
    'library',
    const NotifTarget(HomeSection.librarianOverdue),
    read: false,
  );
  n(pNamgay, DateTime(2027, 2, 26, 12), 'Payslip for February', 'Your February payslip is ready.', 'payslip', const NotifTarget(HomeSection.staffPayslips), read: false);
  // Rinzin covers Kinley's periods today: the office tells him which ones.
  final covers = s.timetableForFacilitator(pRinzin, today);
  n(
    pRinzin,
    DateTime(2027, 3, 8, 7, 10),
    'You are covering today',
    'Kinley Wangchuk is on leave. You take ${covers.map((t) => '${s.section(t.sectionId).label} P${t.period}, ${ProtoStore.periodTimes[t.period - 1]}, ${t.subject.replaceAll(' (cover)', '')}').join('; ')}. Take period attendance from My periods today.',
    'leave',
    const NotifTarget(HomeSection.facilitatorToday),
    read: false,
  );
  // Karma's own library book is overdue; the librarian reminded him on Friday.
  final staffLoan = s.loans.firstWhere((l) => l.borrowerId == pKarma && l.due.isBefore(today));
  staffLoan.remindedAt = DateTime(2027, 3, 5, 8);
  n(
    pKarma,
    DateTime(2027, 3, 5, 8),
    'Book overdue',
    '${s.bookByAccession(staffLoan.accession)!.title} was due back on ${fmtDay(staffLoan.due)}. Please return it to the library.',
    'library',
    const NotifTarget(HomeSection.staffLibrary),
    read: false,
  );

  // ---- parents on each record, leave asked by parents, requests to add a parent ----------
  // Added last, with fixed ids, so the generated data above stays the same.
  const male = {'Dorji', 'Wangdi', 'Namgyel', 'Tobgay', 'Gyeltshen', 'Zangpo', 'Norbu', 'Tshering'};
  for (final st in s.students) {
    for (final id in st.guardianIds) {
      st.relations[id] = id == pPema ? Relation.mother : (male.contains(s.person(id).name.split(' ').last) ? Relation.father : Relation.mother);
    }
  }
  s.rollCallReminder = null;
  s.guardianRequests = [];
  final chimi = s.student('st-chimi');
  s.childLeaves = [
    ChildLeave(
      id: 'cl-1',
      studentId: chimi.id,
      byId: chimi.guardianIds.first,
      from: DateTime(2027, 3, 9),
      to: DateTime(2027, 3, 10),
      reason: ChildLeaveReason.family,
      note: 'Grandmother\'s puja in Punakha',
      at: DateTime(2027, 3, 7, 19, 10),
    ),
  ];
  n(
    pKarma,
    DateTime(2027, 3, 7, 19, 10),
    'Leave asked for Chimi Yangzom',
    '${s.person(chimi.guardianIds.first).name} asks leave for Chimi Yangzom (III A), Tue 9 Mar to Wed 10 Mar. Family: Grandmother\'s puja in Punakha.',
    'leave',
    const NotifTarget(HomeSection.facilitatorAttendance),
    read: false,
    child: chimi.id,
  );

  // ---- batch 4: a fee reminder about Tashi alone, and report cards already opened ----------
  n(pPema, DateTime(2027, 3, 1, 9), 'March school fee due', 'Tashi Dema: March school fee Nu. 2,500 is due on Fri 5 Mar.', 'fee', const NotifTarget(HomeSection.parentFees), email: true, child: 'st-tashi');
  // Every family has opened its Term 1 2026 report cards; Term 2 2026 is still new.
  s.reportCardsOpened = {
    for (final st in s.students)
      for (final p in s.familyOf(st.id)) '$p|${st.id}|t-2026-1',
  };
}

/// What was taught, by subject. Lower classes (ELC to III) and upper (IV to VII).
List<String> _taught(String subject, String cls, bool lower) {
  final early = cls == 'ELC' || cls == 'PP';
  return switch (subject) {
    'Mathematics' =>
      early
          ? ['Counting to 20 with beads.', 'Big and small: sorting toys.', 'Shapes: circle, square, triangle.', 'Numbers 1 to 10 in songs.', 'More and less with counters.']
          : lower
          ? [
              'Adding fractions with the same denominator.',
              'Fractions on the number line.',
              'The 6 and 7 times tables.',
              'Telling time to the quarter hour.',
              'Measuring length in centimetres.',
              'Word problems with money (Nu.).',
            ]
          : ['Algebra: simplifying expressions.', 'Solving linear equations.', 'Ratio and proportion.', 'Area of triangles and circles.', 'Percentages and simple interest.', 'Reading bar graphs.'],
    'English' =>
      early
          ? ['Letter sounds: s, a, t, p.', 'Story time: The Very Hungry Caterpillar.', 'Rhymes and action songs.', 'Naming things in the classroom.']
          : lower
          ? ['Reading: chapter 2 of the class reader.', 'Spelling list 4.', 'Nouns and verbs.', 'Writing three sentences about my family.', 'Reading aloud in pairs.']
          : ['Essay planning: introduction and paragraphs.', 'Poem: reading and discussion.', 'Direct and indirect speech.', 'Comprehension: a news report.', 'Debate practice.'],
    'Dzongkha' =>
      early
          ? ['Ka, kha, ga: letter songs.', 'Colours in Dzongkha.', 'Greetings and numbers to 10.']
          : ['Handwriting: page 12 of the reader.', 'New words: family and home.', 'Reading a short story aloud.', 'Spelling test practice.', 'Grammar: joining words.'],
    'Env. Studies' =>
      early
          ? ['Round and square things around us.', 'Animals and their sounds.', 'Our five senses.', 'Weather today: sunny or cloudy.']
          : ['Plants around us: parts of a plant.', 'Parts of a flower.', 'Water: where it comes from.', 'Our dzongkhag and its places.', 'Keeping our school clean.'],
    'Science' => ['The water cycle.', 'States of matter.', 'Simple circuits.', 'The human digestive system.', 'Forces and friction.', 'Experiment: dissolving salt and sugar.'],
    'Social Studies' => ['The 20 dzongkhags and their headquarters.', 'Rivers of Bhutan.', 'Our constitution: rights and duties.', 'Maps: reading a scale.', 'Trade along old routes.'],
    'Arts' => early ? ['Finger painting.', 'Colouring the mango.', 'Paper folding: a boat.'] : ['Drawing from nature: leaves.', 'Colour mixing.', 'Clay modelling.', 'Making a festival poster.'],
    'Health and PE' => ['Running games and warm up.', 'Ball skills: throwing and catching.', 'Healthy food: a balanced plate.', 'Yoga and stretching.', 'Archery basics with soft arrows.'],
    'Values Education' => ['Being kind to friends.', 'Respect for elders.', 'Sharing and taking turns.', 'Gross National Happiness: what it means.', 'Caring for the environment.'],
    'Reading' => ['Library book: reading together.', 'Picture story and questions.', 'Reading log: talking about a story.'],
    'ICT' => ['Typing practice.', 'Making a simple slideshow.', 'Staying safe online.', 'Using a spreadsheet: a class survey.'],
    'Library' => ['Choosing and borrowing books.', 'How the library is arranged.', 'Quiet reading.', 'Book talk: a favourite book.'],
    _ => ['Classwork in $subject.'],
  };
}

const _homework = {
  'Mathematics': ['Worksheet questions 1 to 10.', 'Learn the 7 times table.', 'Exercise 4B, page 58.'],
  'English': ['Read for 20 minutes and fill in the reading log.', 'Learn spelling list 4.', 'Write five sentences about your weekend.'],
  'Dzongkha': ['Handwriting practice, page 12.', 'Learn the new words for a short test.'],
  'Env. Studies': ['Bring a leaf from home.', 'Draw your favourite animal.'],
  'Science': ['Read chapter 3.', 'Draw and label the water cycle.'],
  'Social Studies': ['Learn five dzongkhags and their headquarters.'],
};
