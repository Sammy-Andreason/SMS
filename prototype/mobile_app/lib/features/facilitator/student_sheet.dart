import 'package:flutter/material.dart';

import '../discipline/discipline_screens.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';

/// The allergy flag for a student, with details only for those allowed to see them.
Widget? allergyFlagFor(ProtoStore s, Student st) {
  if (st.allergy == null) return null;
  return AllergyFlag(details: s.canSeeHealth(s.meId!, st) ? st.allergy : null);
}

/// A student's name with the allergy flag beside it, for list rows.
class StudentName extends StatelessWidget {
  const StudentName(this.student, {super.key, this.style});
  final Student student;
  final TextStyle? style;
  @override
  Widget build(BuildContext context) {
    final flag = allergyFlagFor(context.store, student);
    // A Wrap, so a long name pushes the flag to the next line on narrow phones.
    return Wrap(
      spacing: 6,
      runSpacing: 2,
      crossAxisAlignment: WrapCrossAlignment.center,
      children: [
        Text(student.name, style: style ?? const TextStyle(fontWeight: FontWeight.w600, fontSize: 16)),
        ?flag,
      ],
    );
  }
}

/// The student info sheet: class, parents and phones, the allergy flag, and
/// health details only for the class facilitator and the principal.
Future<void> showStudentSheet(BuildContext context, Student st) {
  return showSheet(
    context: context,
    isScrollControlled: true,
    builder: (c) {
      final s = c.store;
      final health = s.canSeeHealth(s.meId!, st);
      final family = st.guardianIds.map(s.person).toList();
      return SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.fromLTRB(20, 0, 20, 16),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Row(
                children: [
                  Avatar(st.name, size: 48),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(st.name, style: display(18)),
                        Muted('Class ${s.sectionOf(st).label} · ${st.admNo}'),
                      ],
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 12),
              KV('Class facilitator', s.person(s.sectionOf(st).classFacilitatorId).name),
              KV('Date of birth', fmtDateShort(st.dob)),
              const SizedBox(height: 10),
              const Eyebrow('Parents'),
              const SizedBox(height: 6),
              if (family.isEmpty) const Muted('No parent on record. Ask the school office.'),
              for (final g in family)
                ProtoCard(
                  padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
                  onTap: g.phone == null ? null : () => toast(c, 'Calling ${g.name} on ${g.phone}'),
                  child: Row(
                    children: [
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(g.name, style: const TextStyle(fontWeight: FontWeight.w600)),
                            Muted(g.phone ?? 'No phone'),
                          ],
                        ),
                      ),
                      if (g.phone != null) const Icon(Icons.call_outlined, color: AppColors.accent),
                    ],
                  ),
                ),
              const SizedBox(height: 12),
              StaffDisciplineSection(student: st),
              const SizedBox(height: 12),
              if (st.allergy != null) ...[
                Row(children: [AllergyFlag(details: health ? st.allergy : null)]),
                const SizedBox(height: 8),
              ],
              if (health) ...[
                if (st.allergy != null) Note('Allergy: ${st.allergy}', tone: Tone.bad, icon: Icons.warning_amber_rounded),
                if (st.healthNote != null) ...[const SizedBox(height: 8), Note('Health: ${st.healthNote}', icon: Icons.medical_information_outlined)],
                if (st.allergy == null && st.healthNote == null) const Muted('No health notes on record.'),
                const SizedBox(height: 6),
                const Muted('Only you and the principal see health details. Each view is logged.', size: 12),
              ] else if (st.allergy != null)
                const Muted('The class facilitator and the principal see the details.', size: 12),
            ],
          ),
        ),
      );
    },
  );
}
