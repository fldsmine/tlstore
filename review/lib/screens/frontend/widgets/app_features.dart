import 'dart:math' as math;

import 'package:flutter/material.dart';

import 'anim/illustrations.dart';
import 'anim/motion.dart';
import 'anim/section_heading.dart';

class AppFeatures extends StatelessWidget {
  final List<String> features;

  const AppFeatures({super.key, required this.features});

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.only(bottom: 14),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const SectionHeading(
            eyebrow: 'Why TLStore',
            title: 'A simple way to take part',
            description: 'Choose tasks, follow clear steps, and track the outcome.',
          ),
          if (features.length >= 3) _FeatureOrbit(features: features),
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: 18),
            child: LayoutBuilder(
              builder: (context, constraints) {
                final columns = constraints.maxWidth >= 760 ? 3 : 2;
                const gap = 10.0;
                final width = (constraints.maxWidth - gap * (columns - 1)) / columns;
                return InView(
                  duration: const Duration(milliseconds: 1400),
                  builder: (context, t) => Wrap(
                    spacing: gap,
                    runSpacing: gap,
                    children: [
                      for (var i = 0; i < features.length; i++)
                        SizedBox(
                          width: width,
                          child: Pop(
                            t: t,
                            begin: i * .09,
                            end: i * .09 + .4,
                            child: _FeatureTile(label: features[i], index: i),
                          ),
                        ),
                    ],
                  ),
                );
              },
            ),
          ),
        ],
      ),
    );
  }
}

const _accents = [kViolet, kPink, kSky, kGold, kMint, Color(0xFFFF9F68)];

class _FeatureTile extends StatelessWidget {
  const _FeatureTile({required this.label, required this.index});

  final String label;
  final int index;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final accent = _accents[index % _accents.length];
    return HoverLift(
      lift: 3,
      child: Container(
        padding: const EdgeInsets.all(12),
        decoration: BoxDecoration(
          color: colors.surfaceContainerLow,
          borderRadius: BorderRadius.circular(16),
          border: Border.all(color: colors.outlineVariant.withValues(alpha: .8)),
        ),
        child: Row(
          children: [
            Loop(
              period: Duration(milliseconds: 2600 + index * 300),
              builder: (context, t, child) => Transform.translate(
                offset: Offset(0, -2 * math.sin((t + index * .13) * math.pi * 2)),
                child: child,
              ),
              child: Container(
                width: 40,
                height: 40,
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  gradient: LinearGradient(
                    begin: Alignment.topLeft,
                    end: Alignment.bottomRight,
                    colors: [accent.withValues(alpha: .45), accent.withValues(alpha: .12)],
                  ),
                ),
                child: Icon(featureIcon(label), size: 20, color: accent),
              ),
            ),
            const SizedBox(width: 10),
            Expanded(
              child: Text(
                label,
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
                style: theme.textTheme.labelLarge?.copyWith(fontWeight: FontWeight.w800),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// Feature icons circling a glowing core; nearer icons are larger and brighter.
class _FeatureOrbit extends StatelessWidget {
  const _FeatureOrbit({required this.features});

  final List<String> features;

  @override
  Widget build(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    const h = 232.0;
    final n = features.length;

    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: ExcludeSemantics(
        child: SizedBox(
          height: h,
          child: LayoutBuilder(
            builder: (context, box) {
              final w = box.maxWidth;
              final cx = w / 2;
              final cy = h / 2;
              final rx = math.min(w * .38, 280.0);
              const ry = 78.0;
              return Loop(
                period: const Duration(seconds: 36),
                builder: (context, t, _) {
                  final items = <(double, Widget)>[];
                  for (var i = 0; i < n; i++) {
                    final a = math.pi * 2 * (t + i / n) + math.pi / 2;
                    final depth = (math.sin(a) + 1) / 2; // 1 = front
                    final size = 42 * (.78 + .34 * depth);
                    final accent = _accents[i % _accents.length];
                    items.add((
                      depth,
                      Positioned(
                        left: cx + rx * math.cos(a) - size / 2,
                        top: cy + ry * math.sin(a) - size / 2,
                        child: Opacity(
                          opacity: .5 + .5 * depth,
                          child: Container(
                            width: size,
                            height: size,
                            decoration: BoxDecoration(
                              shape: BoxShape.circle,
                              color: colors.surfaceContainerHigh,
                              border: Border.all(color: accent.withValues(alpha: .7), width: 1.5),
                              boxShadow: [
                                BoxShadow(color: accent.withValues(alpha: .3 * depth), blurRadius: 14),
                              ],
                            ),
                            child: Icon(featureIcon(features[i]), size: size * .5, color: accent),
                          ),
                        ),
                      ),
                    ));
                  }
                  items.sort((a, b) => a.$1.compareTo(b.$1));
                  final pulse = .5 + .5 * math.sin(t * 12 * math.pi * 2);
                  return Stack(
                    children: [
                      Positioned.fill(
                        child: CustomPaint(
                          painter: _RingPainter(colors.primary, t, rx, ry),
                        ),
                      ),
                      Positioned(
                        left: cx - 34,
                        top: cy - 34,
                        child: Container(
                          width: 68,
                          height: 68,
                          decoration: BoxDecoration(
                            shape: BoxShape.circle,
                            gradient: LinearGradient(
                              begin: Alignment.topLeft,
                              end: Alignment.bottomRight,
                              colors: [colors.primary, colors.secondary],
                            ),
                            boxShadow: [
                              BoxShadow(
                                color: colors.primary.withValues(alpha: .3 + .25 * pulse),
                                blurRadius: 18 + 14 * pulse,
                                spreadRadius: 2 + 4 * pulse,
                              ),
                            ],
                          ),
                          child: const Icon(Icons.auto_awesome_rounded, color: Colors.white, size: 30),
                        ),
                      ),
                      for (final item in items) item.$2,
                    ],
                  );
                },
              );
            },
          ),
        ),
      ),
    );
  }
}

class _RingPainter extends CustomPainter {
  _RingPainter(this.color, this.t, this.rx, this.ry);

  final Color color;
  final double t;
  final double rx;
  final double ry;

  @override
  void paint(Canvas canvas, Size size) {
    final c = size.center(Offset.zero);
    for (var i = 0; i < 2; i++) {
      final k = 1 - i * .28;
      canvas.drawOval(
        Rect.fromCenter(center: c, width: rx * 2 * k, height: ry * 2 * k),
        Paint()
          ..style = PaintingStyle.stroke
          ..strokeWidth = 1.2
          ..color = color.withValues(alpha: .28 - i * .1),
      );
    }
    final a = t * math.pi * 2 * 3;
    final o = c + Offset(rx * math.cos(a), ry * math.sin(a));
    canvas.drawCircle(o, 5, Paint()..color = color.withValues(alpha: .25));
    canvas.drawCircle(o, 2.5, Paint()..color = color);
  }

  @override
  bool shouldRepaint(_RingPainter old) => old.t != t;
}
