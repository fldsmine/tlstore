import 'dart:math' as math;
import 'dart:ui' show FontFeature;

import 'package:flutter/material.dart';

import 'anim/motion.dart';
import 'anim/section_heading.dart';

class PlatformStats extends StatelessWidget {
  final List<Map<String, dynamic>> stats;

  const PlatformStats({super.key, required this.stats});

  @override
  Widget build(BuildContext context) {
    if (stats.isEmpty) return const SizedBox.shrink();
    final theme = Theme.of(context);
    final colors = theme.colorScheme;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        SectionHeading(
          title: 'Platform Stats',
          description: 'Whats keeps us outstanding',
          trailing: Container(
            padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
            decoration: BoxDecoration(
              color: colors.tertiary.withValues(alpha: .3),
              borderRadius: BorderRadius.circular(999),
            ),
            child: Row(
              mainAxisSize: MainAxisSize.min,
              children: [
                Icon(Icons.trending_up_rounded, size: 15, color: colors.tertiary),
                const SizedBox(width: 5),
                Text(
                  'Our Growth',
                  style: theme.textTheme.labelSmall?.copyWith(
                    color: colors.tertiary,
                    fontWeight: FontWeight.w800,
                  ),
                ),
              ],
            ),
          ),
        ),
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 18),
          child: LayoutBuilder(
            builder: (context, constraints) {
              final columns = constraints.maxWidth >= 760 ? 4 : 2;
              final width = (constraints.maxWidth - 12 * (columns - 1)) / columns;
              return InView(
                duration: const Duration(milliseconds: 2200),
                builder: (context, t) => Wrap(
                  spacing: 12,
                  runSpacing: 12,
                  children: [
                    for (var i = 0; i < stats.length; i++)
                      SizedBox(
                        width: width,
                        child: Pop(
                          t: t,
                          begin: i * .08,
                          end: i * .08 + .35,
                          child: _StatCard(
                            stat: stats[i],
                            // numbers count up slightly after the card lands
                            progress: segment(t, i * .08 + .1, i * .08 + .75, Curves.easeOutCubic),
                            seed: i,
                          ),
                        ),
                      ),
                  ],
                ),
              );
            },
          ),
        ),
        const SizedBox(height: 8),
      ],
    );
  }
}

class _StatCard extends StatelessWidget {
  const _StatCard({required this.stat, required this.progress, required this.seed});

  final Map<String, dynamic> stat;
  final double progress;
  final int seed;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;

    return HoverLift(
      child: ClipRRect(
        borderRadius: BorderRadius.circular(18),
        child: Container(
          decoration: BoxDecoration(
            color: colors.surfaceContainerLow,
            borderRadius: BorderRadius.circular(18),
            border: Border.all(color: colors.outlineVariant),
          ),
          child: Stack(
            children: [
              Positioned(
                right: 10,
                bottom: 8,
                width: 74,
                height: 38,
                child: IgnorePointer(
                  child: Loop(
                    period: const Duration(seconds: 3),
                    builder: (context, lt, _) => CustomPaint(
                      painter: _BarsPainter(progress, lt, colors.primary, seed),
                    ),
                  ),
                ),
              ),
              Padding(
                padding: const EdgeInsets.all(16),
                child: Row(
                  children: [
                    SizedBox(
                      width: 52,
                      height: 52,
                      child: CustomPaint(
                        painter: _RingPainter(progress, colors.primary),
                        child: Center(
                          child: Container(
                            width: 40,
                            height: 40,
                            decoration: BoxDecoration(
                              color: colors.primary.withValues(alpha: .18),
                              shape: BoxShape.circle,
                            ),
                            child: Icon(
                              _statIcon(stat['icon']?.toString()),
                              color: colors.primary,
                              size: 21,
                            ),
                          ),
                        ),
                      ),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            countUpText(_text(stat['value'], '—'), progress),
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: theme.textTheme.titleLarge?.copyWith(
                              fontWeight: FontWeight.w900,
                              fontFeatures: const [FontFeature.tabularFigures()],
                            ),
                          ),
                          Text(
                            _text(stat['label'], 'Platform activity'),
                            maxLines: 2,
                            overflow: TextOverflow.ellipsis,
                            style: theme.textTheme.bodySmall?.copyWith(
                              color: colors.onSurfaceVariant,
                            ),
                          ),
                        ],
                      ),
                    ),
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  String _text(Object? value, String fallback) {
    final text = value?.toString().trim() ?? '';
    return text.isEmpty || text == 'null' ? fallback : text;
  }

  IconData _statIcon(String? key) => switch (key?.toLowerCase()) {
    'users' => Icons.groups_rounded,
    'image' => Icons.task_alt_rounded,
    'dollar' => Icons.savings_rounded,
    'globe' => Icons.public_rounded,
    _ => Icons.insights_rounded,
  };
}

/// Ring that sweeps around the icon while the number counts up.
class _RingPainter extends CustomPainter {
  _RingPainter(this.progress, this.color);

  final double progress;
  final Color color;

  @override
  void paint(Canvas canvas, Size size) {
    final rect = (Offset.zero & size).deflate(2);
    canvas.drawArc(
      rect,
      0,
      math.pi * 2,
      false,
      Paint()
        ..style = PaintingStyle.stroke
        ..strokeWidth = 3
        ..color = color.withValues(alpha: .15),
    );
    canvas.drawArc(
      rect,
      -math.pi / 2,
      math.pi * 2 * .78 * progress,
      false,
      Paint()
        ..style = PaintingStyle.stroke
        ..strokeCap = StrokeCap.round
        ..strokeWidth = 3
        ..color = color,
    );
  }

  @override
  bool shouldRepaint(_RingPainter old) => old.progress != progress || old.color != color;
}

/// Faint growth bars that rise with the count and then breathe.
class _BarsPainter extends CustomPainter {
  _BarsPainter(this.progress, this.t, this.color, this.seed);

  final double progress;
  final double t;
  final Color color;
  final int seed;

  @override
  void paint(Canvas canvas, Size size) {
    const n = 6;
    final bw = size.width / (n * 1.6);
    for (var i = 0; i < n; i++) {
      final base = .3 + .7 * ((math.sin((i + seed * 3) * 12.9898) * 43758.5453).abs() % 1);
      final target = (i / (n - 1)) * .5 + base * .5; // trends upward
      final breathe = 1 + .08 * math.sin((t + i / n) * math.pi * 2);
      final h = size.height * target * progress * breathe;
      canvas.drawRRect(
        RRect.fromRectAndRadius(
          Rect.fromLTWH(i * bw * 1.6, size.height - h, bw, h),
          const Radius.circular(2),
        ),
        Paint()..color = color.withValues(alpha: .12 + .14 * (i / n)),
      );
    }
  }

  @override
  bool shouldRepaint(_BarsPainter old) => old.progress != progress || old.t != t;
}
