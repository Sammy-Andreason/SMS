import 'package:flutter/material.dart';

import '../../core/theme.dart';
import '../../core/widgets.dart';

/// A thin horizontal bar, [value] from 0 to 1. No chart package.
class Bar extends StatelessWidget {
  const Bar(this.value, {super.key, this.tone = Tone.accent, this.height = 8});
  final double value;
  final Tone tone;
  final double height;
  @override
  Widget build(BuildContext context) => Container(
    height: height,
    decoration: BoxDecoration(color: AppColors.surface2, borderRadius: BorderRadius.circular(height)),
    alignment: Alignment.centerLeft,
    child: FractionallySizedBox(
      widthFactor: value.clamp(0, 1).toDouble(),
      child: Container(
        decoration: BoxDecoration(color: tone.fg, borderRadius: BorderRadius.circular(height)),
      ),
    ),
  );
}

/// Label, a bar and a value on one row.
class BarRow extends StatelessWidget {
  const BarRow({super.key, required this.label, required this.value, required this.text, this.tone = Tone.accent, this.sub, this.labelWidth = 64});
  final String label;
  final double value;
  final String text;
  final Tone tone;
  final String? sub;
  final double labelWidth;
  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 5),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Row(
          children: [
            SizedBox(
              width: labelWidth,
              child: Text(
                label,
                overflow: TextOverflow.ellipsis,
                style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 14),
              ),
            ),
            Expanded(child: Bar(value, tone: tone)),
            const SizedBox(width: 10),
            SizedBox(
              width: 64,
              child: Text(
                text,
                textAlign: TextAlign.right,
                style: const TextStyle(fontSize: 14, fontWeight: FontWeight.w600, fontFeatures: [FontFeature.tabularFigures()]),
              ),
            ),
          ],
        ),
        if (sub != null)
          Padding(
            padding: EdgeInsets.only(left: labelWidth, top: 2),
            child: Muted(sub!, size: 12),
          ),
      ],
    ),
  );
}

/// Tone for an attendance or signing rate.
Tone rateTone(double r) => r >= .9 ? Tone.good : (r >= .75 ? Tone.warn : Tone.bad);
