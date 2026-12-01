import 'dart:math' as math;

import 'package:flutter/material.dart';
import 'package:review/core/currency/money.dart';

/// True when the OS asks for reduced motion. Every looping animation in the
/// landing page freezes on a pleasant still frame when this is true.
bool reduceMotionOf(BuildContext context) =>
    MediaQuery.maybeDisableAnimationsOf(context) ?? false;

/// Maps [t] (0..1) onto the window [begin]..[end] and applies [curve].
double segment(
  double t,
  double begin,
  double end, [
  Curve curve = Curves.linear,
]) {
  if (end <= begin) return t >= end ? 1.0 : 0.0;
  final v = ((t - begin) / (end - begin)).clamp(0.0, 1.0).toDouble();
  return curve.transform(v);
}

double lerpD(double a, double b, double t) => a + (b - a) * t;

/// Runs a one-shot 0..1 animation the first time this widget scrolls into
/// view. Rebuilds only while the animation is running.
class InView extends StatefulWidget {
  const InView({
    super.key,
    required this.builder,
    this.duration = const Duration(milliseconds: 1200),
    this.threshold = .9,
  });

  final Widget Function(BuildContext context, double t) builder;
  final Duration duration;

  /// Fraction of the viewport height the widget's top edge must pass.
  final double threshold;

  @override
  State<InView> createState() => _InViewState();
}

class _InViewState extends State<InView> with SingleTickerProviderStateMixin {
  late final AnimationController _c = AnimationController(
    vsync: this,
    duration: widget.duration,
  );
  ScrollPosition? _position;
  bool _started = false;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final next = Scrollable.maybeOf(context)?.position;
    if (next != _position) {
      _position?.removeListener(_check);
      _position = next;
      _position?.addListener(_check);
    }
    if (reduceMotionOf(context)) {
      _started = true;
      _c.value = 1;
      return;
    }
    WidgetsBinding.instance.addPostFrameCallback((_) => _check());
  }

  void _check() {
    if (_started || !mounted) return;
    final box = context.findRenderObject();
    if (box is! RenderBox || !box.attached || !box.hasSize) return;
    final top = box.localToGlobal(Offset.zero).dy;
    if (top < MediaQuery.sizeOf(context).height * widget.threshold) {
      _started = true;
      _c.forward();
    }
  }

  @override
  void dispose() {
    _position?.removeListener(_check);
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AnimatedBuilder(
    animation: _c,
    builder: (context, _) => widget.builder(context, _c.value),
  );
}

double clamp01(double v) => v < 0 ? 0 : (v > 1 ? 1 : v);

/// Builds a [Path] for a pointed star (4 points by default).
Path starPath(
  Offset c,
  double r, {
  int points = 4,
  double innerRatio = .28,
  double rotation = -math.pi / 2,
}) {
  final path = Path();
  final steps = points * 2;
  for (var i = 0; i < steps; i++) {
    final angle = rotation + i * math.pi / points;
    final radius = i.isEven ? r : r * innerRatio;
    final p = Offset(
      c.dx + math.cos(angle) * radius,
      c.dy + math.sin(angle) * radius,
    );
    if (i == 0) {
      path.moveTo(p.dx, p.dy);
    } else {
      path.lineTo(p.dx, p.dy);
    }
  }
  return path..close();
}


/// Twinkling four-point stars painted over its parent.
class Sparkles extends StatelessWidget {
  const Sparkles({
    super.key,
    this.count = 16,
    this.color = Colors.white,
    this.seed = 7,
    this.maxSize = 5,
  });

  final int count;
  final Color color;
  final int seed;
  final double maxSize;

  @override
  Widget build(BuildContext context) => IgnorePointer(
    child: Loop(
      period: const Duration(seconds: 6),
      builder: (context, t, _) => CustomPaint(
        size: Size.infinite,
        painter: _SparklePainter(t, count, color, seed, maxSize),
      ),
    ),
  );
}

class _SparklePainter extends CustomPainter {
  _SparklePainter(this.t, this.count, this.color, this.seed, this.maxSize);

  final double t;
  final int count;
  final Color color;
  final int seed;
  final double maxSize;

  @override
  void paint(Canvas canvas, Size size) {
    if (size.isEmpty) return;
    final random = math.Random(seed);
    final paint = Paint();
    for (var i = 0; i < count; i++) {
      final x = random.nextDouble() * size.width;
      final y = random.nextDouble() * size.height;
      final phase = random.nextDouble();
      final base = (.4 + random.nextDouble() * .6) * maxSize;
      final wave = (math.sin(2 * math.pi * (t * (1 + i % 2) + phase)) + 1) / 2;
      paint.color = color.withValues(alpha: .12 + .7 * wave);
      canvas.drawPath(starPath(Offset(x, y), base * (.45 + .55 * wave)), paint);
    }
  }

  @override
  bool shouldRepaint(_SparklePainter old) => old.t != t;
}


/// Repeats a 0..1 animation forever. Freezes on [restValue] when disabled or
/// when the user prefers reduced motion.
class Loop extends StatefulWidget {
  const Loop({
    super.key,
    required this.builder,
    this.period = const Duration(seconds: 6),
    this.child,
    this.enabled = true,
    this.restValue = .25,
  });

  final Widget Function(BuildContext context, double t, Widget? child) builder;
  final Duration period;
  final Widget? child;
  final bool enabled;
  final double restValue;

  @override
  State<Loop> createState() => _LoopState();
}

class _LoopState extends State<Loop> with SingleTickerProviderStateMixin {
  late final AnimationController _c = AnimationController(
    vsync: this,
    duration: widget.period,
  );

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    _sync();
  }

  @override
  void didUpdateWidget(covariant Loop oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.period != widget.period) _c.duration = widget.period;
    _sync();
  }

  void _sync() {
    final run = widget.enabled && !reduceMotionOf(context);
    if (run) {
      if (!_c.isAnimating) _c.repeat();
    } else {
      _c.stop();
      _c.value = widget.restValue;
    }
  }

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AnimatedBuilder(
    animation: _c,
    child: widget.child,
    builder: (context, child) => widget.builder(context, _c.value, child),
  );
}

/// Fade + slide for staged entrances driven by an [InView] progress value.
class Rise extends StatelessWidget {
  const Rise({
    super.key,
    required this.t,
    required this.child,
    this.begin = 0,
    this.end = 1,
    this.dx = 0,
    this.dy = 18,
  });

  final double t;
  final double begin;
  final double end;
  final double dx;
  final double dy;
  final Widget child;

  @override
  Widget build(BuildContext context) {
    final o = segment(t, begin, end, Curves.easeOut);
    final m = segment(t, begin, end, Curves.easeOutCubic);
    return Opacity(
      opacity: o,
      child: Transform.translate(
        offset: Offset(dx * (1 - m), dy * (1 - m)),
        child: child,
      ),
    );
  }
}

/// Springy scale-in for badges, nodes and icons.
class Pop extends StatelessWidget {
  const Pop({
    super.key,
    required this.t,
    required this.child,
    this.begin = 0,
    this.end = 1,
    this.curve = Curves.easeOutBack,
  });

  final double t;
  final double begin;
  final double end;
  final Curve curve;
  final Widget child;

  @override
  Widget build(BuildContext context) {
    final s = segment(t, begin, end, curve);
    return Opacity(
      opacity: segment(t, begin, end, Curves.easeOut),
      child: Transform.scale(scale: s < 0 ? 0 : s, child: child),
    );
  }
}

/// Lift + scale on hover (web/desktop) and press (touch). Not decorative on
/// its own: it answers the pointer.
class HoverLift extends StatefulWidget {
  const HoverLift({super.key, required this.child, this.lift = 4});

  final Widget child;
  final double lift;

  @override
  State<HoverLift> createState() => _HoverLiftState();
}

class _HoverLiftState extends State<HoverLift> {
  bool _hover = false;
  bool _down = false;

  @override
  Widget build(BuildContext context) => MouseRegion(
    onEnter: (_) => setState(() => _hover = true),
    onExit: (_) => setState(() => _hover = false),
    child: Listener(
      onPointerDown: (_) => setState(() => _down = true),
      onPointerUp: (_) => setState(() => _down = false),
      onPointerCancel: (_) => setState(() => _down = false),
      child: AnimatedContainer(
        duration: const Duration(milliseconds: 180),
        curve: Curves.easeOut,
        transform: Matrix4.translationValues(
          0,
          _hover && !_down ? -widget.lift : 0,
          0,
        ),
        child: AnimatedScale(
          scale: _down ? .97 : 1,
          duration: const Duration(milliseconds: 120),
          child: widget.child,
        ),
      ),
    ),
  );
}

final _numberPattern = RegExp(r'^([^0-9\-]*)(-?\d[\d,]*(?:\.\d+)?)(.*)$');

/// "$38" at progress .5 -> "$19". Text that holds no number is returned as is.
String countUpText(String text, double progress) {
  final m = _numberPattern.firstMatch(text.trim());
  if (m == null) return text;
  final raw = m.group(2)!;
  final clean = raw.replaceAll(',', '');
  final target = double.tryParse(clean);
  if (target == null) return text;
  final decimals = clean.contains('.') ? clean.split('.').last.length : 0;
  final v = target * progress.clamp(0.0, 1.0).toDouble();
  final body = raw.contains(',')
      ? formatGroupedNumber(v, decimals)
      : v.toStringAsFixed(decimals);
  return '${m.group(1)}$body${m.group(3)}';
}
