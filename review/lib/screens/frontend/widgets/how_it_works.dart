import 'dart:math' as math;

import 'package:flutter/material.dart';

import 'anim/motion.dart';
import 'anim/section_heading.dart';

class HowItWorks extends StatelessWidget {
  final List<Map<String, dynamic>> steps;

  const HowItWorks({super.key, required this.steps});

  @override
  Widget build(BuildContext context) {
    if (steps.isEmpty) return const SizedBox.shrink();
    final theme = Theme.of(context);
    final colors = theme.colorScheme;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        SectionHeading(
          eyebrow: 'Getting started',
          title: 'How it works',
          description: 'Four clear steps from joining to earning rewards.',
          padding: const EdgeInsets.fromLTRB(20, 12, 20, 20),
          trailing: Container(
            padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
            decoration: BoxDecoration(
              color: colors.tertiary.withValues(alpha: .16),
              borderRadius: BorderRadius.circular(999),
            ),
            child: Row(
              mainAxisSize: MainAxisSize.min,
              children: [
                Icon(Icons.bolt_rounded, size: 15, color: colors.tertiary),
                const SizedBox(width: 5),
                Text(
                  '${steps.length} steps',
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
          padding: const EdgeInsets.fromLTRB(20, 0, 20, 18),
          child: LayoutBuilder(
            builder: (context, c) => InView(
              duration: Duration(milliseconds: 900 * steps.length),
              builder: (context, t) =>
                  c.maxWidth >= 720 ? _wide(context, t) : _narrow(context, t),
            ),
          ),
        ),
      ],
    );
  }

  // Each step owns a slice of the timeline: node pops, then its connector draws.
  double _nodeT(double t, int i) {
    final n = steps.length;
    return segment(t, i / n * .85, i / n * .85 + .14, Curves.easeOutBack);
  }

  double _lineT(double t, int i) {
    final n = steps.length;
    return segment(t, i / n * .85 + .1, (i + 1) / n * .85 + .04, Curves.easeInOut);
  }

  Widget _narrow(BuildContext context, double t) {
    final n = steps.length;
    return Column(
      children: [
        for (var i = 0; i < n; i++)
          IntrinsicHeight(
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                SizedBox(
                  width: 48,
                  child: Column(
                    children: [
                      _node(context, i, _nodeT(t, i)),
                      if (i < n - 1)
                        Expanded(
                          child: _flag(steps[i]['hasline'])
                              ? _Connector(
                                  vertical: true,
                                  progress: _lineT(t, i),
                                  color: _namedColor(context, steps[i]['color']?.toString()),
                                  phase: i / n,
                                )
                              : const SizedBox(height: 16),
                        ),
                    ],
                  ),
                ),
                const SizedBox(width: 14),
                Expanded(
                  child: Padding(
                    padding: EdgeInsets.only(bottom: i < n - 1 ? 22 : 0, top: 2),
                    child: Rise(
                      t: t,
                      begin: i / n * .85 + .04,
                      end: i / n * .85 + .24,
                      dx: 18,
                      dy: 0,
                      child: _content(context, i),
                    ),
                  ),
                ),
              ],
            ),
          ),
      ],
    );
  }

  Widget _wide(BuildContext context, double t) {
    final n = steps.length;
    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        for (var i = 0; i < n; i++)
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                SizedBox(
                  height: 48,
                  child: Row(
                    children: [
                      _node(context, i, _nodeT(t, i)),
                      Expanded(
                        child: i < n - 1 && _flag(steps[i]['hasline'])
                            ? _Connector(
                                vertical: false,
                                progress: _lineT(t, i),
                                color: _namedColor(context, steps[i]['color']?.toString()),
                                phase: i / n,
                              )
                            : const SizedBox.shrink(),
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: 14),
                Padding(
                  padding: const EdgeInsets.only(right: 18),
                  child: Rise(
                    t: t,
                    begin: i / n * .85 + .06,
                    end: i / n * .85 + .26,
                    child: _content(context, i),
                  ),
                ),
              ],
            ),
          ),
      ],
    );
  }

  Widget _node(BuildContext context, int i, double pop) {
    final theme = Theme.of(context);
    final color = _namedColor(context, steps[i]['color']?.toString());
    return SizedBox(
      width: 48,
      height: 48,
      child: Transform.scale(
        scale: pop < 0 ? 0 : pop,
        child: Opacity(
          opacity: pop.clamp(0.0, 1.0).toDouble(),
          child: Loop(
            period: const Duration(seconds: 3),
            builder: (context, lt, child) => CustomPaint(
              painter: _PulsePainter(color, (lt + i * .25) % 1.0, active: pop >= 1),
              child: child,
            ),
            child: Center(
              child: Stack(
                clipBehavior: Clip.none,
                children: [
                  Container(
                    width: 46,
                    height: 46,
                    decoration: BoxDecoration(
                      color: color.withValues(alpha: .14),
                      shape: BoxShape.circle,
                      border: Border.all(color: color.withValues(alpha: .6), width: 1.5),
                    ),
                    child: Icon(
                      _namedIcon(steps[i]['icon']?.toString(), Icons.task_alt_rounded),
                      color: color,
                      size: 22,
                    ),
                  ),
                  Positioned(
                    right: -3,
                    top: -3,
                    child: Container(
                      width: 19,
                      height: 19,
                      alignment: Alignment.center,
                      decoration: BoxDecoration(color: color, shape: BoxShape.circle),
                      child: Text(
                        _text(steps[i]['number'], '${i + 1}'),
                        style: theme.textTheme.labelSmall?.copyWith(
                          color: Colors.white,
                          fontWeight: FontWeight.w900,
                          fontSize: 10,
                          height: 1,
                        ),
                      ),
                    ),
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }

  Widget _content(BuildContext context, int i) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(
          _text(steps[i]['title'], 'Next step'),
          style: theme.textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w800),
        ),
        const SizedBox(height: 5),
        Text(
          _text(steps[i]['description'], ''),
          style: theme.textTheme.bodySmall?.copyWith(
            color: colors.onSurfaceVariant,
            height: 1.45,
          ),
        ),
      ],
    );
  }

  String _text(Object? value, String fallback) {
    final text = value?.toString().trim() ?? '';
    return text.isEmpty || text == 'null' ? fallback : text;
  }

  /// Resolves the accent colour name supplied with each how-it-works step.
  Color _namedColor(BuildContext context, String? name) {
    final colors = Theme.of(context).colorScheme;
    return switch (name?.toLowerCase().trim() ?? '') {
      'primary' => colors.primary,
      'secondary' => colors.secondary,
      'tertiary' => colors.tertiary,
      'error' => colors.error,
      'success' => colors.tertiary,
      _ => colors.primary,
    };
  }

  /// Maps the icon name returned by the API to a Material icon.
  IconData _namedIcon(String? name, IconData fallback) =>
      switch (name?.toLowerCase().trim() ?? '') {
        'person_add_alt_1_rounded' || 'person_add' => Icons.person_add_alt_1_rounded,
        'workspace_premium_rounded' || 'workspace_premium' => Icons.workspace_premium_rounded,
        'task_alt_rounded' || 'task_alt' => Icons.task_alt_rounded,
        'account_balance_wallet_rounded' ||
        'account_balance_wallet' => Icons.account_balance_wallet_rounded,
        'campaign_rounded' || 'campaign' => Icons.campaign_rounded,
        'favorite_rounded' || 'favorite' => Icons.favorite_rounded,
        'help_outline_rounded' || 'help' => Icons.help_outline_rounded,
        _ => fallback,
      };

  bool _flag(Object? value) =>
      value is bool ? value : value.toString().toLowerCase() == 'true';
}

/// Ripple that leaves a step's node once the timeline has reached it.
class _PulsePainter extends CustomPainter {
  _PulsePainter(this.color, this.p, {required this.active});

  final Color color;
  final double p;
  final bool active;

  @override
  void paint(Canvas canvas, Size size) {
    if (!active) return;
    canvas.drawCircle(
      size.center(Offset.zero),
      23 + 9 * p,
      Paint()
        ..style = PaintingStyle.stroke
        ..strokeWidth = 1.6
        ..color = color.withValues(alpha: (1 - p) * .45),
    );
  }

  @override
  bool shouldRepaint(_PulsePainter old) => old.p != p || old.active != active;
}

/// Line that draws itself between two nodes, then carries a travelling spark.
class _Connector extends StatelessWidget {
  const _Connector({
    required this.vertical,
    required this.progress,
    required this.color,
    required this.phase,
  });

  final bool vertical;
  final double progress;
  final Color color;
  final double phase;

  @override
  Widget build(BuildContext context) => Loop(
    period: const Duration(milliseconds: 2400),
    builder: (context, t, _) => CustomPaint(
      painter: _ConnectorPainter(
        vertical: vertical,
        progress: progress,
        color: color,
        track: Theme.of(context).colorScheme.outlineVariant.withValues(alpha: .5),
        spark: (t + phase) % 1.0,
      ),
      child: const SizedBox.expand(),
    ),
  );
}

class _ConnectorPainter extends CustomPainter {
  _ConnectorPainter({
    required this.vertical,
    required this.progress,
    required this.color,
    required this.track,
    required this.spark,
  });

  final bool vertical;
  final double progress;
  final Color color;
  final Color track;
  final double spark;

  @override
  void paint(Canvas canvas, Size size) {
    const inset = 4.0;
    final a = vertical
        ? Offset(size.width / 2, inset)
        : Offset(inset, size.height / 2);
    final b = vertical
        ? Offset(size.width / 2, size.height - inset)
        : Offset(size.width - inset, size.height / 2);

    final trackPaint = Paint()
      ..color = track
      ..strokeWidth = 2
      ..strokeCap = StrokeCap.round;
    canvas.drawLine(a, b, trackPaint);
    if (progress <= 0) return;

    final end = Offset.lerp(a, b, progress)!;
    canvas.drawLine(
      a,
      end,
      Paint()
        ..shader = LinearGradient(
          colors: [color, color.withValues(alpha: .35)],
        ).createShader(Rect.fromPoints(a, b).inflate(1))
        ..strokeWidth = 2.5
        ..strokeCap = StrokeCap.round,
    );
    if (progress >= 1) {
      final o = Offset.lerp(a, b, spark)!;
      final alpha = math.sin(math.pi * spark);
      canvas.drawCircle(o, 6, Paint()..color = color.withValues(alpha: .22 * alpha));
      canvas.drawCircle(o, 3, Paint()..color = color.withValues(alpha: alpha));
    }
  }

  @override
  bool shouldRepaint(_ConnectorPainter old) =>
      old.progress != progress || old.spark != spark || old.color != color;
}
