import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/sample_data.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import 'prototype_controls.dart';

/// Passwordless sign-in by email or phone (PRD §6.2). The real app then asks
/// for a 6-digit code sent by email; the prototype leaves that step out
/// (owner's ruling, 2026-12-18) and signs in straight away.
class SignInScreen extends StatefulWidget {
  const SignInScreen({super.key});
  @override
  State<SignInScreen> createState() => _SignInScreenState();
}

class _SignInScreenState extends State<SignInScreen> {
  final _c = TextEditingController();
  String? _err;

  void _send() {
    final v = _c.text.trim();
    if (v.isEmpty) return setState(() => _err = 'Enter your email or phone number.');
    if (!isEmail(v) && !isBhutanMobile(v)) {
      return setState(() => _err = '"$v" is not an email or a Bhutanese mobile number. Use 8 digits starting 16, 17 or 77.');
    }
    if (!context.storeRead.online) return setState(() => _err = 'You are offline. Signing in needs a connection.');
    setState(() => _err = null);
    final s = context.storeRead;
    final p = s.findByContact(v);
    if (p == null) {
      push(context, const NoSchoolsScreen());
    } else if (p.email == null) {
      push(context, NoEmailScreen(identifier: v));
    } else {
      s.signIn(p.id);
    }
  }

  @override
  Widget build(BuildContext context) {
    final personas = <(String, String, String)>[
      (pPema, 'Pema Choki', 'Parent of Tashi (ELC A) and Karma (III A)'),
      (pKarma, 'Karma Tenzin', 'Facilitator, class facilitator of III A'),
      (pTshewang, 'Tshewang Rinzin', 'Principal'),
      (pTandin, 'Tandin Wangmo', 'Student in VII A with her own login'),
      (pUgyen, 'Ugyen Dorji', 'Facilitator and librarian'),
      (pNamgay, 'Namgay Om', 'Accountant: in the app as staff only'),
      (pDechen, 'Dechen Wangmo', 'Facilitator, class facilitator of ELC A, and a parent'),
      (pRinzin, 'Rinzin Dorji', 'Facilitator covering Kinley\'s periods and V A today'),
    ];
    final s = context.store;
    // Parents the office added in the prototype controls.
    for (final r in s.guardianRequests.where((r) => r.status == GuardianRequestStatus.added && r.personId != null)) {
      if (personas.any((p) => p.$1 == r.personId)) continue;
      personas.add((r.personId!, s.person(r.personId!).name, '${r.relation.label} of ${s.student(r.studentId).name}, added by the office'));
    }
    return Scaffold(
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.fromLTRB(20, 24, 20, 32),
          children: [
            Container(height: 4, width: 48, color: AppColors.brand),
            const SizedBox(height: 20),
            const Row(children: [SchoolLogo(size: 56, asset: 'assets/logo.png')]),
            const SizedBox(height: 16),
            Text('Sign in', style: display(28)),
            const SizedBox(height: 6),
            const Muted('Enter the email or phone number your school has for you. There is no password.', size: 16),
            const SizedBox(height: 20),
            Field(label: 'Email or phone number', controller: _c, error: _err, hint: '17 61 22 09', keyboard: TextInputType.emailAddress),
            const SizedBox(height: 14),
            FilledButton(onPressed: _send, child: const Text('Sign in')),
            const SizedBox(height: 28),
            const Divider(),
            const SizedBox(height: 12),
            Row(
              children: [
                const Expanded(child: Eyebrow('Prototype: sign in as', color: AppColors.saffron)),
                TextButton.icon(onPressed: () => openPrototypeControls(context), icon: const Icon(Icons.tune, size: 18), label: const Text('Controls')),
              ],
            ),
            const SizedBox(height: 6),
            ListCard([
              for (final p in personas)
                RowTile(
                  leading: Avatar(p.$2, size: 38),
                  title: p.$2,
                  subtitle: p.$3,
                  onTap: () {
                    _c.text = s.person(p.$1).contact.contains('@') ? s.person(p.$1).contact : s.person(p.$1).phone!;
                    _send();
                  },
                ),
            ]),
            const SizedBox(height: 8),
            const Muted('Try 17 00 00 00 to see a number no school has linked, or 77 30 22 45 for a phone with no email on file.', size: 12),
          ],
        ),
      ),
    );
  }
}

/// A phone number the school holds with no email: sign-in codes go by email
/// only, so the office has to add one first.
class NoEmailScreen extends StatelessWidget {
  const NoEmailScreen({super.key, required this.identifier});
  final String identifier;
  @override
  Widget build(BuildContext context) => ProtoPage(
    title: 'No email on file',
    stage: 2,
    children: [
      Text('The school has no email for +975 ${normaliseContact(identifier)}, so we cannot sign you in yet.', style: const TextStyle(fontSize: 16)),
      const Note('Ask the school office to add your email. Sign-in codes are sent by email only.', tone: Tone.warn, icon: Icons.mail_outline),
      OutlinedButton(onPressed: () => Navigator.pop(context), child: const Text('Use a different email or phone')),
    ],
  );
}

class NoSchoolsScreen extends StatelessWidget {
  const NoSchoolsScreen({super.key});
  @override
  Widget build(BuildContext context) => ProtoPage(
    title: 'Not linked yet',
    stage: 2,
    children: [
      const SizedBox(height: 20),
      const Icon(Icons.link_off, size: 48, color: AppColors.muted),
      Text("Your school hasn't linked this account yet.", style: display(18), textAlign: TextAlign.center),
      const Muted('Please contact the school office. They add your email to your child\'s record, and then you can sign in.', size: 16),
      OutlinedButton(onPressed: () => Navigator.pop(context), child: const Text('Sign out')),
    ],
  );
}
