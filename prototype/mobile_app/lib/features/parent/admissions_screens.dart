import 'package:flutter/material.dart';

import '../../core/format.dart';
import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import 'family_store.dart';
import 'family_widgets.dart';

Tone appTone(AppStatus s) => switch (s) {
  AppStatus.submitted => Tone.info,
  AppStatus.documentsMissing => Tone.warn,
  AppStatus.approved => Tone.good,
  AppStatus.rejected => Tone.bad,
  AppStatus.waitlisted => Tone.mute,
};

class AdmissionsScreen extends StatelessWidget {
  const AdmissionsScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final apps = s.myApplications;
    return ProtoPage(
      title: 'Admissions',
      stage: 5,
      bottom: FilledButton.icon(
        onPressed: () {
          if (needOnline(context)) push(context, const NewApplicationScreen());
        },
        icon: const Icon(Icons.add),
        label: const Text('Apply for a child'),
      ),
      children: [
        Muted('Applications to ${s.school.name}'),
        if (apps.isEmpty)
          const EmptyState('No applications yet', message: 'Apply for a brother or sister here, and follow it step by step.', icon: Icons.how_to_reg_outlined)
        else
          for (final a in apps)
            ProtoCard(
              accent: a.status == AppStatus.documentsMissing ? AppColors.warn : null,
              onTap: () => push(context, ApplicationScreen(appId: a.id)),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  CardTitle(a.childName),
                  Muted('Class ${a.cls} · sent ${fmtDay(a.at)}'),
                  const SizedBox(height: 6),
                  PillWrap([
                    Pill(a.status.label, tone: appTone(a.status)),
                    if (a.docs.values.any((v) => !v)) Pill('${a.docs.values.where((v) => !v).length} to upload', tone: Tone.warn, icon: Icons.upload_file_outlined),
                  ]),
                ],
              ),
            ),
        const Muted('You are told in the app each time the status changes.', size: 12),
      ],
    );
  }
}

class ApplicationScreen extends StatelessWidget {
  const ApplicationScreen({super.key, required this.appId});
  final String appId;

  Future<void> _upload(BuildContext context, String doc) async {
    if (!needOnline(context)) return;
    final ok = await confirmSheet(context, title: 'Upload $doc?', body: 'In the app this opens the camera. Photos are made smaller on the phone before upload.', confirm: 'Take photo and upload');
    if (!ok || !context.mounted) return;
    context.storeRead.uploadAdmissionDoc(appId, doc);
    toast(context, '$doc uploaded.');
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final a = s.application(appId);
    return ProtoPage(
      title: a.childName,
      stage: 5,
      children: [
        PillWrap([Pill(a.status.label, tone: appTone(a.status))]),
        ProtoCard(
          child: Column(
            children: [
              KV('Class applied for', a.cls),
              KV('Date of birth', fmtDate(a.dob)),
              KV('Gender', a.gender == 'F' ? 'Girl' : 'Boy'),
              if (a.previousSchool != null) KV('Previous school', a.previousSchool!),
              KV('Sent', fmtDayTime(a.at)),
            ],
          ),
        ),
        const SectionHeader('Documents'),
        ListCard([
          for (final e in a.docs.entries)
            RowTile(
              leading: Icon(e.value ? Icons.check_circle : Icons.error_outline, color: e.value ? AppColors.good : AppColors.warn),
              title: e.key,
              subtitle: e.value ? 'Uploaded' : 'Missing',
              trailing: e.value ? null : TextButton(key: Key('upload-${e.key}'), onPressed: () => _upload(context, e.key), child: const Text('Upload')),
            ),
        ]),
        const SectionHeader('History'),
        ProtoCard(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              for (final h in a.history.reversed)
                Padding(
                  padding: const EdgeInsets.symmetric(vertical: 4),
                  child: Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const Padding(
                        padding: EdgeInsets.only(top: 5),
                        child: Icon(Icons.circle, size: 8, color: AppColors.accent),
                      ),
                      const SizedBox(width: 10),
                      Expanded(child: Text(h)),
                    ],
                  ),
                ),
            ],
          ),
        ),
        if (a.status == AppStatus.approved) const Note('Approved. The office will assign a class and section. The admission fee appears first in Fees.', tone: Tone.good),
      ],
    );
  }
}

/// A new application for another child.
class NewApplicationScreen extends StatefulWidget {
  const NewApplicationScreen({super.key});
  @override
  State<NewApplicationScreen> createState() => _NewApplicationScreenState();
}

class _NewApplicationScreenState extends State<NewApplicationScreen> {
  final _name = TextEditingController();
  final _prev = TextEditingController();
  DateTime? _dob;
  String? _gender;
  String _cls = 'ELC';
  final Map<String, bool> _docs = {};
  String? _nameErr, _dobErr, _genderErr, _docsErr;

  @override
  void dispose() {
    _name.dispose();
    _prev.dispose();
    super.dispose();
  }

  List<String> get _needed => FamilyStore.docsNeededFor(_cls);

  Future<void> _pickDob() async {
    final s = context.storeRead;
    final d = await showDatePicker(context: context, initialDate: _dob ?? DateTime(s.today.year - 4, 1, 1), firstDate: DateTime(s.today.year - 15), lastDate: DateTime(s.today.year - 2, 12, 31));
    if (d != null && mounted) setState(() => (_dob = d, _dobErr = null));
  }

  void _submit() {
    final s = context.storeRead;
    setState(() {
      _nameErr = _name.text.trim().length < 3 ? 'Enter the child\'s full name.' : null;
      _dobErr = _dob == null ? 'Choose the date of birth.' : null;
      _genderErr = _gender == null ? 'Choose one.' : null;
      final missing = _needed.where((d) => _docs[d] != true).toList();
      _docsErr = missing.isEmpty ? null : 'Add ${missing.join(', ')}.';
    });
    if (_nameErr != null || _dobErr != null || _genderErr != null || _docsErr != null) return;
    if (!needOnline(context)) return;
    final a = s.submitApplication(childName: _name.text, dob: _dob!, gender: _gender!, cls: _cls, docs: {for (final d in _needed) d: true}, previousSchool: _prev.text);
    Navigator.pop(context);
    toast(context, 'Application for ${a.childName} sent. You are told when the office replies.');
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    return ProtoPage(
      title: 'Apply for a child',
      stage: 5,
      bottom: FilledButton(onPressed: _submit, child: const Text('Send application')),
      children: [
        Muted('${s.school.name} decides which documents it needs.'),
        Field(label: 'Child\'s full name', controller: _name, error: _nameErr, onChanged: (_) => setState(() => _nameErr = null)),
        const Text('Date of birth', style: TextStyle(fontWeight: FontWeight.w600, fontSize: 14)),
        OutlinedButton.icon(
          style: OutlinedButton.styleFrom(alignment: Alignment.centerLeft, foregroundColor: AppColors.ink),
          onPressed: _pickDob,
          icon: const Icon(Icons.event_outlined),
          label: Text(_dob == null ? 'Choose the date' : fmtDate(_dob!)),
        ),
        if (_dobErr != null) Text(_dobErr!, style: const TextStyle(color: AppColors.bad, fontSize: 12)),
        Picker<String>(label: 'Gender', value: _gender, items: const {'F': 'Girl', 'M': 'Boy'}, error: _genderErr, onChanged: (v) => setState(() => (_gender = v, _genderErr = null))),
        Picker<String>(
          label: 'Class applied for',
          value: _cls,
          items: {for (final c in ProtoStore.classOrder) c: c == 'ELC' ? 'ELC (early learning)' : 'Class $c'},
          onChanged: (v) => setState(() => _cls = v ?? 'ELC'),
        ),
        if (_cls != 'ELC') Field(label: 'Previous school (optional)', controller: _prev),
        const SectionHeader('Documents', subtitle: 'Take a photo of each one'),
        ListCard([
          for (final d in _needed)
            RowTile(
              leading: Icon(_docs[d] == true ? Icons.check_circle : Icons.add_a_photo_outlined, color: _docs[d] == true ? AppColors.good : AppColors.muted),
              title: d,
              subtitle: _docs[d] == true ? 'Attached' : 'Not added yet',
              trailing: TextButton(
                onPressed: () => setState(() {
                  _docs[d] = !(_docs[d] ?? false);
                  _docsErr = null;
                }),
                child: Text(_docs[d] == true ? 'Remove' : 'Add'),
              ),
            ),
        ]),
        if (_docsErr != null) Text(_docsErr!, style: const TextStyle(color: AppColors.bad, fontSize: 12)),
        const Muted('Photos are made smaller on the phone before upload.', size: 12),
      ],
    );
  }
}
