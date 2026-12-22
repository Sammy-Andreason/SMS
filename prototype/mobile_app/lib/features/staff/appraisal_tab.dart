import 'package:flutter/material.dart';

import '../../core/models.dart';
import '../../core/store.dart';
import '../../core/theme.dart';
import '../../core/widgets.dart';
import 'staff_data.dart';

class MyAppraisalTab extends StatelessWidget {
  const MyAppraisalTab({super.key});

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final all = s.appraisalsOf(s.meId!);
    final current = all.where((a) => a.year == s.today.year).firstOrNull;
    final past = all.where((a) => a.stage == AppraisalStage.done && a != current).toList();
    return TabBody(
      children: [
        SectionHeader('${s.today.year} appraisal', subtitle: 'Criteria set by the school'),
        if (current == null) const EmptyState('No appraisal is open for you this year', icon: Icons.star_outline) else _CurrentCard(appraisal: current),
        const SectionHeader('Past appraisals'),
        if (past.isEmpty) const EmptyState('No finished appraisals yet', icon: Icons.history),
        if (past.isNotEmpty)
          ListCard([
            for (final a in past)
              RowTile(
                key: Key('appraisal-${a.id}'),
                title: '${a.year} appraisal',
                subtitle: 'Reviewed by ${s.person(a.reviewerId).name}',
                trailing: Row(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    if (a.finalRating != null) Pill(a.finalRating!, tone: Tone.good),
                    const Icon(Icons.chevron_right, color: AppColors.muted),
                  ],
                ),
                onTap: () => push(context, AppraisalScreen(appraisalId: a.id)),
              ),
          ]),
      ],
    );
  }
}

class _CurrentCard extends StatelessWidget {
  const _CurrentCard({required this.appraisal});
  final Appraisal appraisal;
  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final a = appraisal;
    final reviewer = s.person(a.reviewerId).name;
    final (pill, text) = switch (a.stage) {
      AppraisalStage.selfReview => (const Pill('Your self review is due', tone: Tone.warn), 'Rate yourself on each criterion and add a comment. Then $reviewer reviews it.'),
      AppraisalStage.withReviewer => (const Pill('With the reviewer', tone: Tone.info), 'You sent your self review. $reviewer reviews it next.'),
      AppraisalStage.done => (Pill(a.finalRating ?? 'Done', tone: Tone.good), 'Finished. See the reviewer\'s ratings and comments.'),
    };
    return ProtoCard(
      onTap: () => push(context, AppraisalScreen(appraisalId: a.id)),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          pill,
          const SizedBox(height: 8),
          Text(text),
          const SizedBox(height: 10),
          Align(
            alignment: Alignment.centerRight,
            child: Text(
              a.stage == AppraisalStage.selfReview ? 'Start self review' : 'Open',
              style: const TextStyle(color: AppColors.accent, fontWeight: FontWeight.w700),
            ),
          ),
        ],
      ),
    );
  }
}

/// Self review form while it is open; read-only once sent or finished.
class AppraisalScreen extends StatefulWidget {
  const AppraisalScreen({super.key, required this.appraisalId});
  final String appraisalId;
  @override
  State<AppraisalScreen> createState() => _AppraisalScreenState();
}

class _AppraisalScreenState extends State<AppraisalScreen> {
  final Map<String, int> _ratings = {};
  final _comment = TextEditingController();
  bool _tried = false;

  @override
  void dispose() {
    _comment.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final s = context.store;
    final a = s.appraisals.firstWhere((x) => x.id == widget.appraisalId);
    final editing = a.stage == AppraisalStage.selfReview && a.personId == s.meId;
    final missing = a.criteria.where((c) => !_ratings.containsKey(c)).toList();
    final commentErr = _tried && _comment.text.trim().isEmpty ? 'Please add a short comment about your year.' : null;
    return ProtoPage(
      title: '${a.year} appraisal',
      stage: 5,
      bottom: editing
          ? FilledButton(
              key: const Key('submit-self-review'),
              onPressed: () async {
                setState(() => _tried = true);
                if (missing.isNotEmpty || _comment.text.trim().isEmpty) return;
                if (!needOnline(context)) return;
                final st = context.storeRead;
                final ok = await confirmSheet(
                  context,
                  title: 'Send your self review?',
                  body: 'You cannot change it after sending. ${st.person(a.reviewerId).name} reviews it next.',
                  confirm: 'Send self review',
                );
                if (!ok) return;
                st.submitSelfReview(a.id, Map.of(_ratings), _comment.text);
                if (context.mounted) toast(context, 'Self review sent.');
              },
              child: const Text('Send to the reviewer'),
            )
          : null,
      children: [
        if (editing) const Note('1 Needs support · 2 Developing · 3 Good · 4 Very good · 5 Excellent'),
        for (final c in a.criteria)
          ProtoCard(
            accent: editing && _tried && !_ratings.containsKey(c) ? AppColors.bad : null,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(c, style: const TextStyle(fontWeight: FontWeight.w700)),
                const SizedBox(height: 8),
                if (editing) ...[
                  Wrap(
                    spacing: 6,
                    runSpacing: 6,
                    children: [
                      for (var n = 1; n <= 5; n++)
                        ChoiceChip(
                          key: Key('rate-${a.criteria.indexOf(c)}-$n'),
                          label: Text('$n'),
                          selected: _ratings[c] == n,
                          showCheckmark: false,
                          onSelected: (_) => setState(() => _ratings[c] = n),
                        ),
                    ],
                  ),
                  const SizedBox(height: 4),
                  if (_ratings[c] != null) Muted(ratingLabels[_ratings[c]]!, size: 12),
                  if (_tried && !_ratings.containsKey(c)) const Text('Pick a rating.', style: TextStyle(color: AppColors.bad, fontSize: 12)),
                ] else ...[
                  _RatingLine(label: 'You', value: a.self[c]),
                  if (a.stage == AppraisalStage.done) _RatingLine(label: 'Reviewer', value: a.review[c]),
                ],
              ],
            ),
          ),
        if (editing)
          Field(
            key: const Key('self-comment'),
            label: 'Your comment',
            controller: _comment,
            maxLines: 4,
            error: commentErr,
            hint: 'What went well this year, and what you want to grow in',
            onChanged: (_) {
              if (_tried) setState(() {});
            },
          )
        else ...[
          ProtoCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [const Eyebrow('Your comment'), const SizedBox(height: 4), Text(a.selfComment.isEmpty ? 'No comment.' : a.selfComment)],
            ),
          ),
          if (a.stage == AppraisalStage.done)
            ProtoCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Eyebrow('Reviewer: ${s.person(a.reviewerId).name}'),
                  const SizedBox(height: 4),
                  Text(a.reviewComment.isEmpty ? 'No comment.' : a.reviewComment),
                  const SizedBox(height: 10),
                  Row(
                    children: [
                      const Expanded(
                        child: Text('Final rating', style: TextStyle(fontWeight: FontWeight.w700)),
                      ),
                      Pill(a.finalRating ?? 'Not set', tone: Tone.good),
                    ],
                  ),
                ],
              ),
            )
          else
            Note('With ${s.person(a.reviewerId).name} for review. You will see the ratings and final rating here when it is finished.'),
        ],
      ],
    );
  }
}

class _RatingLine extends StatelessWidget {
  const _RatingLine({required this.label, required this.value});
  final String label;
  final int? value;
  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 2),
    child: Row(
      children: [
        SizedBox(width: 72, child: Muted(label)),
        for (var n = 1; n <= 5; n++)
          Padding(
            padding: const EdgeInsets.only(right: 2),
            child: Icon(value != null && n <= value! ? Icons.star : Icons.star_border, size: 18, color: value != null && n <= value! ? AppColors.saffron : AppColors.line),
          ),
        const SizedBox(width: 6),
        Expanded(
          child: Text(value == null ? 'Not rated' : ratingLabels[value]!, overflow: TextOverflow.ellipsis, style: const TextStyle(fontSize: 12)),
        ),
      ],
    ),
  );
}
