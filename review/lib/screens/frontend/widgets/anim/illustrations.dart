import 'dart:math' as math;

import 'package:flutter/material.dart';

import 'motion.dart';

// ── Palette used by every illustration (works on the dark landing theme) ──
const kGold = Color(0xFFFFC94D);
const kMint = Color(0xFF4ADE9C);
const kViolet = Color(0xFF9D8DFF);
const kPink = Color(0xFFFF7AB6);
const kSky = Color(0xFF59C3FF);

typedef ArtPaint = void Function(Canvas canvas, Size size, double t);

// ===========================================================================
// HERO: a phone being "reviewed" while reward chips orbit around it
// ===========================================================================

class HeroArt extends StatelessWidget {
  const HeroArt({super.key, this.height = 260});

  final double height;

  @override
  Widget build(BuildContext context) => SizedBox(
    height: height,
    child: FittedBox(
      fit: BoxFit.contain,
      child: SizedBox(
        width: 300,
        height: 260,
        child: Loop(
          period: const Duration(seconds: 10),
          builder: (context, t, _) => _frame(context, t),
        ),
      ),
    ),
  );

  Widget _frame(BuildContext context, double t) {
    const tau = 2 * math.pi;
    final colors = Theme.of(context).colorScheme;
    final orbiters = <(IconData, Color)>[
      (Icons.star_rounded, kGold),
      (Icons.savings_rounded, kMint),
      (Icons.campaign_rounded, const Color(0xFFFF7AB6)),
      (Icons.account_balance_wallet_rounded, const Color(0xFF7CC4FF)),
    ];

    final back = <Widget>[];
    final front = <Widget>[];
    for (var i = 0; i < orbiters.length; i++) {
      final a = tau * (t + i / orbiters.length);
      final depth = math.sin(a);
      final x = 150 + math.cos(a) * 118;
      final y = 132 + depth * 44;
      final scale = .84 + .16 * ((depth + 1) / 2);
      final chip = Positioned(
        left: x - 22,
        top: y - 22,
        child: Transform.scale(
          scale: scale,
          child: _chip(orbiters[i].$1, orbiters[i].$2),
        ),
      );
      (depth < 0 ? back : front).add(chip);
    }

    const labels = [r'+$0.45', '+₦250', '+₵5'];
    const spots = [Offset(214, 150), Offset(6, 118), Offset(200, 40)];
    final popups = <Widget>[];
    for (var j = 0; j < labels.length; j++) {
      final p = (t * 2 + j / labels.length) % 1;
      popups.add(
        Positioned(
          left: spots[j].dx,
          top: spots[j].dy - 46 * p,
          child: Opacity(
            opacity: clamp01(math.sin(math.pi * p)),
            child: _popup(labels[j]),
          ),
        ),
      );
    }

    return Stack(
      clipBehavior: Clip.none,
      children: [
        Positioned(
          left: 45,
          top: 28,
          child: Container(
            width: 210,
            height: 210,
            decoration: BoxDecoration(
              shape: BoxShape.circle,
              gradient: RadialGradient(
                colors: [
                  Colors.white.withValues(alpha: .28),
                  Colors.white.withValues(alpha: 0),
                ],
              ),
            ),
          ),
        ),
        const Positioned.fill(child: Sparkles(count: 14, seed: 11)),
        ...back,
        Positioned(
          left: 86,
          top: 22 + math.sin(tau * 2 * t) * 5,
          child: _phone(colors, t),
        ),
        ...front,
        ...popups,
      ],
    );
  }

  Widget _chip(IconData icon, Color color) => Container(
    width: 44,
    height: 44,
    decoration: BoxDecoration(
      color: Colors.white,
      shape: BoxShape.circle,
      boxShadow: [
        BoxShadow(
          color: Colors.black.withValues(alpha: .25),
          blurRadius: 12,
          offset: const Offset(0, 6),
        ),
      ],
    ),
    child: Icon(icon, color: color, size: 24),
  );

  Widget _popup(String label) => Container(
    padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
    decoration: BoxDecoration(
      color: kMint,
      borderRadius: BorderRadius.circular(999),
      boxShadow: [
        BoxShadow(
          color: kMint.withValues(alpha: .5),
          blurRadius: 12,
        ),
      ],
    ),
    child: Text(
      label,
      style: const TextStyle(
        color: Color(0xFF0B2A1E),
        fontWeight: FontWeight.w900,
        fontSize: 12,
      ),
    ),
  );

  Widget _bar(double width, double height, double alpha) => Container(
    width: width,
    height: height,
    decoration: BoxDecoration(
      color: Colors.white.withValues(alpha: alpha),
      borderRadius: BorderRadius.circular(4),
    ),
  );

  Widget _phone(ColorScheme colors, double t) {
    final phase = (t * 2) % 1;
    final progress = phase / .6 * 5;
    final lit = math.min(5, math.max(0, progress.floor()));
    final frac = progress - progress.floor();
    final approved = clamp01((phase - .68) / .12);

    return Container(
      width: 128,
      height: 216,
      padding: const EdgeInsets.all(7),
      decoration: BoxDecoration(
        color: const Color(0xFF16132B),
        borderRadius: BorderRadius.circular(28),
        border: Border.all(color: Colors.white.withValues(alpha: .4), width: 2.5),
        boxShadow: [
          BoxShadow(
            color: Colors.black.withValues(alpha: .3),
            blurRadius: 24,
            offset: const Offset(0, 14),
          ),
        ],
      ),
      child: ClipRRect(
        borderRadius: BorderRadius.circular(21),
        child: Container(
          color: const Color(0xFF221E3F),
          padding: const EdgeInsets.all(8),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Container(
                    width: 20,
                    height: 20,
                    decoration: BoxDecoration(
                      shape: BoxShape.circle,
                      color: colors.primary,
                    ),
                    child: const Icon(
                      Icons.person_rounded,
                      size: 13,
                      color: Colors.white,
                    ),
                  ),
                  const SizedBox(width: 6),
                  _bar(44, 6, .55),
                ],
              ),
              const SizedBox(height: 10),
              Container(
                padding: const EdgeInsets.all(8),
                decoration: BoxDecoration(
                  color: Colors.white.withValues(alpha: .08),
                  borderRadius: BorderRadius.circular(12),
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      children: [
                        Container(
                          width: 26,
                          height: 26,
                          decoration: BoxDecoration(
                            borderRadius: BorderRadius.circular(8),
                            gradient: LinearGradient(
                              colors: [colors.primary, colors.secondary],
                            ),
                          ),
                          child: const Icon(
                            Icons.apps_rounded,
                            size: 15,
                            color: Colors.white,
                          ),
                        ),
                        const SizedBox(width: 6),
                        Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            _bar(40, 6, .65),
                            const SizedBox(height: 4),
                            _bar(26, 5, .3),
                          ],
                        ),
                      ],
                    ),
                    const SizedBox(height: 8),
                    Row(
                      children: [
                        for (var i = 0; i < 5; i++)
                          Transform.scale(
                            scale: i == lit - 1 && lit < 5
                                ? 1 + .35 * (1 - frac)
                                : 1,
                            child: Icon(
                              Icons.star_rounded,
                              size: 14,
                              color: i < lit
                                  ? kGold
                                  : Colors.white.withValues(alpha: .22),
                            ),
                          ),
                      ],
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 8),
              Container(
                padding: const EdgeInsets.all(8),
                decoration: BoxDecoration(
                  color: Colors.white.withValues(alpha: .05),
                  borderRadius: BorderRadius.circular(12),
                ),
                child: Row(
                  children: [
                    Container(
                      width: 20,
                      height: 20,
                      decoration: BoxDecoration(
                        color: Colors.white.withValues(alpha: .15),
                        borderRadius: BorderRadius.circular(6),
                      ),
                    ),
                    const SizedBox(width: 6),
                    _bar(36, 6, .3),
                  ],
                ),
              ),
              const Spacer(),
              Opacity(
                opacity: approved,
                child: Transform.translate(
                  offset: Offset(0, 6 * (1 - approved)),
                  child: Container(
                    padding: const EdgeInsets.symmetric(
                      horizontal: 8,
                      vertical: 5,
                    ),
                    decoration: BoxDecoration(
                      color: kMint.withValues(alpha: .22),
                      borderRadius: BorderRadius.circular(999),
                    ),
                    child: const Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Icon(Icons.check_circle_rounded, size: 12, color: kMint),
                        SizedBox(width: 4),
                        Text(
                          'Approved',
                          style: TextStyle(
                            color: kMint,
                            fontSize: 10,
                            fontWeight: FontWeight.w800,
                          ),
                        ),
                      ],
                    ),
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}


/// Draws an animated illustration. `t` loops 0..1; painters only use whole
/// multiples of t so the loop is seamless.
///
/// * `Art(paint: ..., designSize: Size(300, 320), height: 220)` scales a
///   fixed design box to fit.
/// * `Art.fill(paint: ...)` paints at the real size of its parent.
class Art extends StatelessWidget {
  const Art({
    super.key,
    required this.paint,
    this.designSize = const Size(100, 100),
    this.width,
    this.height,
    this.period = const Duration(seconds: 6),
    this.enabled = true,
    this.restT = .25,
  }) : fill = false;

  const Art.fill({
    super.key,
    required this.paint,
    this.period = const Duration(seconds: 8),
    this.enabled = true,
    this.restT = .25,
  }) : designSize = null,
       width = null,
       height = null,
       fill = true;

  final ArtPaint paint;
  final Size? designSize;
  final double? width;
  final double? height;
  final Duration period;
  final bool enabled;
  final double restT;
  final bool fill;

  @override
  Widget build(BuildContext context) {
    Size? box;
    if (!fill) {
      final d = designSize ?? const Size(100, 100);
      final w = width ?? (height != null ? height! * d.width / d.height : d.width);
      final h = height ?? w * d.height / d.width;
      box = Size(w, h);
    }
    return RepaintBoundary(
      child: Loop(
        period: period,
        enabled: enabled,
        restValue: restT,
        builder: (context, t, _) => CustomPaint(
          size: box ?? Size.infinite,
          painter: _ArtPainter(paint, fill ? null : designSize, t),
        ),
      ),
    );
  }
}

class _ArtPainter extends CustomPainter {
  _ArtPainter(this.fn, this.design, this.t);

  final ArtPaint fn;
  final Size? design;
  final double t;

  @override
  void paint(Canvas canvas, Size size) {
    final d = design;
    if (d == null) {
      fn(canvas, size, t);
      return;
    }
    final s = math.min(size.width / d.width, size.height / d.height);
    canvas.save();
    canvas.translate(
      (size.width - d.width * s) / 2,
      (size.height - d.height * s) / 2,
    );
    canvas.scale(s, s);
    fn(canvas, d, t);
    canvas.restore();
  }

  @override
  bool shouldRepaint(_ArtPainter old) =>
      old.t != t || old.fn != fn || old.design != design;
}

// ── Small drawing helpers ──────────────────────────────────────────────
double _s(double t, [double k = 1, double ph = 0]) =>
    math.sin((t * k + ph) * math.pi * 2);
double _p(double t, [double k = 1, double ph = 0]) => .5 + .5 * _s(t, k, ph);
double _seg(double t, double a, double b, [Curve c = Curves.linear]) =>
    segment(t, a, b, c);
double _frac(double v) => v - v.floorToDouble();

/// Deterministic pseudo-random 0..1.
double _h(num i, num salt) {
  final v = math.sin(i * 12.9898 + salt * 78.233) * 43758.5453;
  return v - v.floorToDouble();
}

Paint _fill(Color c) => Paint()..color = c;
Paint _stroke(Color c, double w) => Paint()
  ..color = c
  ..style = PaintingStyle.stroke
  ..strokeWidth = w
  ..strokeCap = StrokeCap.round
  ..strokeJoin = StrokeJoin.round;

Path _starPath(Offset c, double r, [double inner = .46]) {
  final p = Path();
  for (var i = 0; i < 10; i++) {
    final rad = i.isEven ? r : r * inner;
    final a = -math.pi / 2 + i * math.pi / 5;
    final pt = Offset(c.dx + rad * math.cos(a), c.dy + rad * math.sin(a));
    if (i == 0) {
      p.moveTo(pt.dx, pt.dy);
    } else {
      p.lineTo(pt.dx, pt.dy);
    }
  }
  return p..close();
}

void _fillStar(Canvas c, Offset ctr, double r, double f, Color on, Color off) {
  final path = _starPath(ctr, r);
  c.drawPath(path, _fill(off));
  if (f <= 0) return;
  c.save();
  c.clipRect(Rect.fromLTWH(ctr.dx - r, ctr.dy - r, 2 * r * f.clamp(0.0, 1.0), 2 * r));
  c.drawPath(path, _fill(on));
  c.restore();
}

void _sparkle(Canvas c, Offset o, double r, Color color) {
  if (r <= 0) return;
  final p = Path()
    ..moveTo(o.dx, o.dy - r)
    ..quadraticBezierTo(o.dx, o.dy, o.dx + r, o.dy)
    ..quadraticBezierTo(o.dx, o.dy, o.dx, o.dy + r)
    ..quadraticBezierTo(o.dx, o.dy, o.dx - r, o.dy)
    ..quadraticBezierTo(o.dx, o.dy, o.dx, o.dy - r)
    ..close();
  c.drawPath(p, _fill(color));
}

void _coin(Canvas c, Offset o, double r, {double spin = 0, double alpha = 1}) {
  if (r <= 0 || alpha <= 0) return;
  final rx = r * (.2 + .8 * math.cos(spin).abs());
  c.drawOval(
    Rect.fromCenter(center: o, width: rx * 2, height: r * 2),
    _fill(kGold.withValues(alpha: alpha)),
  );
  c.drawOval(
    Rect.fromCenter(center: o, width: rx * 1.35, height: r * 1.35),
    _stroke(const Color(0xFFB7791F).withValues(alpha: alpha), r * .14),
  );
}

void _dashedCircle(Canvas c, Offset o, double r, Paint p,
    {int dashes = 40, double rot = 0, double fill = .55}) {
  final step = math.pi * 2 / dashes;
  final rect = Rect.fromCircle(center: o, radius: r);
  for (var i = 0; i < dashes; i++) {
    c.drawArc(rect, rot + i * step, step * fill, false, p);
  }
}

void _label(Canvas c, String text, Offset center, double size, Color color) {
  final tp = TextPainter(
    text: TextSpan(
      text: text,
      style: TextStyle(
        fontSize: size,
        color: color,
        fontWeight: FontWeight.w900,
        height: 1,
      ),
    ),
    textDirection: TextDirection.ltr,
  )..layout();
  tp.paint(c, center - Offset(tp.width / 2, tp.height / 2));
  tp.dispose();
}

RRect _rr(double x, double y, double w, double h, double r) =>
    RRect.fromRectAndRadius(Rect.fromLTWH(x, y, w, h), Radius.circular(r));

// ═══════════════════════════ HERO ═══════════════════════════════════════
/// Soft drifting colour + twinkling dots behind the hero.
void paintAurora(Canvas c, Size s, double t) {
  const cols = [kViolet, kPink, kSky];
  for (var i = 0; i < 3; i++) {
    final a = (t + i / 3) * math.pi * 2;
    final o = Offset(
      s.width * (.18 + .32 * i + .1 * math.cos(a)),
      s.height * (.4 + .22 * math.sin(a + i)),
    );
    final r = s.shortestSide * (.7 + .1 * math.sin(a * 2));
    c.drawCircle(
      o,
      r,
      Paint()
        ..shader = RadialGradient(
          colors: [cols[i].withValues(alpha: .30), cols[i].withValues(alpha: 0)],
        ).createShader(Rect.fromCircle(center: o, radius: r)),
    );
  }
  for (var i = 0; i < 26; i++) {
    final a = .15 + .6 * _p(t, 1 + (i % 3), _h(i, 5)) * _p(t, 1, _h(i, 6));
    c.drawCircle(
      Offset(s.width * _h(i, 1), s.height * _h(i, 2)),
      .7 + 1.2 * _h(i, 3),
      _fill(Colors.white.withValues(alpha: a * .8)),
    );
  }
}

/// Phone being reviewed (stars fill, submit ticks) while coins fly into a wallet.
/// Design box: 300 x 320.
void paintHero(Canvas c, Size s, double t) {
  const cx = 150.0;
  final glowR = 118 + 8 * _s(t);
  c.drawCircle(
    Offset(cx, 165),
    glowR,
    Paint()
      ..shader = RadialGradient(
        colors: [
          Colors.white.withValues(alpha: .16),
          Colors.white.withValues(alpha: 0),
        ],
      ).createShader(Rect.fromCircle(center: Offset(cx, 165), radius: glowR)),
  );
  _dashedCircle(
    c,
    const Offset(cx, 165),
    124,
    _stroke(Colors.white.withValues(alpha: .28), 1.6),
    rot: t * math.pi * 2,
  );

  // Phone ----------------------------------------------------------------
  final bob = 6 * _s(t);
  c.drawOval(
    Rect.fromCenter(center: const Offset(cx, 296), width: 92 - bob * 2, height: 12),
    Paint()
      ..color = Colors.black.withValues(alpha: .25)
      ..maskFilter = const MaskFilter.blur(BlurStyle.normal, 6),
  );
  final body = Rect.fromCenter(center: Offset(cx, 166 + bob), width: 120, height: 206);
  final bodyR = RRect.fromRectAndRadius(body, const Radius.circular(24));
  c.drawRRect(
    bodyR,
    Paint()
      ..shader = const LinearGradient(
        begin: Alignment.topLeft,
        end: Alignment.bottomRight,
        colors: [Color(0xFF3B3470), Color(0xFF1D1A38)],
      ).createShader(body),
  );
  c.drawRRect(bodyR, _stroke(Colors.white.withValues(alpha: .4), 2));
  final screen = body.deflate(8);
  c.drawRRect(
    RRect.fromRectAndRadius(screen, const Radius.circular(17)),
    _fill(const Color(0xFF221E45)),
  );
  c.drawRRect(
    _rr(cx - 18, body.top + 11, 36, 8, 4),
    _fill(const Color(0xFF0F0D20)),
  );

  final sx = screen.left + 10;
  final sy = screen.top + 28;
  c.drawRRect(
    RRect.fromRectAndRadius(Rect.fromLTWH(sx, sy, 26, 26), const Radius.circular(8)),
    Paint()
      ..shader = const LinearGradient(colors: [kViolet, kPink])
          .createShader(Rect.fromLTWH(sx, sy, 26, 26)),
  );
  c.drawPath(_starPath(Offset(sx + 13, sy + 13.5), 7), _fill(Colors.white));
  c.drawRRect(_rr(sx + 33, sy + 4, 44, 6, 3), _fill(Colors.white.withValues(alpha: .85)));
  c.drawRRect(_rr(sx + 33, sy + 16, 30, 5, 2.5), _fill(Colors.white.withValues(alpha: .4)));

  final ph = (t * 2) % 1.0;
  final fade = 1 - _seg(ph, .9, 1.0);
  for (var i = 0; i < 5; i++) {
    var f = _seg(ph, .06 + i * .1, .16 + i * .1, Curves.easeOut);
    if (i == 4) f *= .8;
    final pop = f > 0 && f < 1 ? 1 + .3 * math.sin(math.pi * f) : 1.0;
    _fillStar(
      c,
      Offset(sx + 8.5 + i * 16.5, sy + 48),
      7 * pop,
      f,
      kGold.withValues(alpha: fade),
      Colors.white.withValues(alpha: .18),
    );
  }
  final hx = sx - 20 + _frac(t * 3) * 144;
  const widths = [84.0, 70.0, 56.0];
  for (var i = 0; i < 3; i++) {
    final line = _rr(sx, sy + 72 + i * 14, widths[i], 6, 3);
    c.drawRRect(line, _fill(Colors.white.withValues(alpha: .2)));
    c.save();
    c.clipRRect(line);
    c.drawRect(
      Rect.fromLTWH(hx, sy + 70 + i * 14, 18, 10),
      _fill(Colors.white.withValues(alpha: .28)),
    );
    c.restore();
  }
  final done = _seg(ph, .55, .7, Curves.easeOut);
  final btn = _rr(sx, screen.bottom - 40, 84, 26, 13);
  c.drawRRect(
    btn,
    _fill(Color.lerp(const Color(0xFF7C6CF6), const Color(0xFF34D399), done)!),
  );
  final bc = Offset(sx + 42, screen.bottom - 27);
  c.drawRRect(
    RRect.fromRectAndRadius(
      Rect.fromCenter(center: bc, width: 28, height: 5),
      const Radius.circular(2.5),
    ),
    _fill(Colors.white.withValues(alpha: .85 * (1 - done))),
  );
  if (done > 0) {
    final tick = Path()
      ..moveTo(bc.dx - 7, bc.dy)
      ..lineTo(bc.dx - 2, bc.dy + 5)
      ..lineTo(bc.dx + 7, bc.dy - 5);
    final m = tick.computeMetrics().first;
    c.drawPath(m.extractPath(0, m.length * done), _stroke(Colors.white, 2.6));
  }

  for (var k = 0; k < 3; k++) {
    final a = -t * math.pi * 2 + k * math.pi * 2 / 3;
    final o = Offset(cx + 124 * math.cos(a), 165 + 124 * math.sin(a));
    if (k == 0) {
      c.drawPath(_starPath(o, 8), _fill(kGold));
    } else {
      c.drawCircle(o, 6, _fill((k == 1 ? kSky : kPink).withValues(alpha: .25)));
      c.drawCircle(o, 3.5, _fill(k == 1 ? kSky : kPink));
    }
  }

  // Review bubble ----------------------------------------------------------
  final b2 = 5 * _s(t, 1, .5);
  c.drawRRect(_rr(24, 50 + b2, 80, 38, 12), _fill(Colors.white.withValues(alpha: .95)));
  c.drawPath(
    Path()
      ..moveTo(44, 87 + b2)
      ..lineTo(40, 100 + b2)
      ..lineTo(58, 87 + b2)
      ..close(),
    _fill(Colors.white.withValues(alpha: .95)),
  );
  for (var i = 0; i < 3; i++) {
    c.drawPath(
      _starPath(Offset(44 + i * 16.0, 69 + b2), 6),
      _fill(kGold.withValues(alpha: .6 + .4 * _p(t, 3, i * .2))),
    );
  }

  // Wallet + coins -----------------------------------------------------------
  final bump = math.pow(.5 + .5 * math.cos(math.pi * 2 * 18 * t), 10).toDouble();
  final wc = Offset(242, 70 + 3 * _s(t, 3));
  c.save();
  c.translate(wc.dx, wc.dy);
  c.scale(1 + .08 * bump, 1 - .06 * bump);
  final w = Rect.fromCenter(center: Offset.zero, width: 58, height: 44);
  c.drawRRect(
    RRect.fromRectAndRadius(w, const Radius.circular(11)),
    Paint()
      ..shader = const LinearGradient(
        begin: Alignment.topLeft,
        end: Alignment.bottomRight,
        colors: [kMint, Color(0xFF1FA970)],
      ).createShader(w),
  );
  c.drawRRect(_rr(-29, -22, 58, 14, 7), _fill(Colors.white.withValues(alpha: .22)));
  c.drawCircle(const Offset(17, 4), 6, _fill(const Color(0xFF0F6E48)));
  c.drawCircle(const Offset(17, 4), 2.4, _fill(Colors.white));
  c.restore();

  for (var i = 0; i < 6; i++) {
    final p = (t * 3 + i / 6) % 1.0;
    const a = Offset(190, 170);
    const b = Offset(278, 168);
    const e = Offset(238, 86);
    final q = 1 - p;
    final o = Offset(
      q * q * a.dx + 2 * q * p * b.dx + p * p * e.dx,
      q * q * a.dy + 2 * q * p * b.dy + p * p * e.dy,
    );
    final sc = p < .15 ? p / .15 : (p > .85 ? .4 + .6 * (1 - p) / .15 : 1.0);
    final al = p < .1 ? p / .1 : (p > .88 ? (1 - p) / .12 : 1.0);
    _coin(c, o, 9 * sc, spin: p * math.pi * 5, alpha: al);
  }

  const sp = [Offset(52, 170), Offset(262, 196), Offset(80, 264), Offset(236, 266), Offset(40, 122)];
  for (var i = 0; i < sp.length; i++) {
    final k = _p(t, 2, i * .21);
    _sparkle(c, sp[i], 3 + 6 * k * k, (i.isEven ? Colors.white : kGold).withValues(alpha: .4 + .6 * k));
  }
}


// ═══════════════════════════ SECTION ART ════════════════════════════════
/// Share network: packets travel from a hub to four members. 120 x 80.
void paintShareNetwork(Canvas c, Size s, double t) {
  const ctr = Offset(60, 40);
  const pts = [Offset(16, 16), Offset(104, 18), Offset(100, 64), Offset(20, 62)];
  const cols = [kPink, kSky, kGold, kMint];
  for (var i = 0; i < 4; i++) {
    c.drawLine(ctr, pts[i], _stroke(Colors.white.withValues(alpha: .18), 1.5));
    final p = (t * 2 + i * .25) % 1.0;
    final pos = Offset.lerp(ctr, pts[i], Curves.easeInOut.transform(p))!;
    c.drawCircle(pos, 2.8, _fill(cols[i]));
    final arr = _seg(p, .85, 1.0);
    c.drawCircle(pts[i], 6 + 9 * arr, _stroke(cols[i].withValues(alpha: (1 - arr) * .7), 1.6));
    c.drawCircle(pts[i], 6, _fill(cols[i]));
  }
  final r = 11 + 1.5 * _s(t, 2);
  c.drawCircle(ctr, r + 6, _fill(kViolet.withValues(alpha: .18)));
  c.drawCircle(ctr, r, _fill(const Color(0xFF7C6CF6)));
  const a = Offset(55, 40), b = Offset(65, 34), d = Offset(65, 46);
  c.drawLine(a, b, _stroke(Colors.white, 1.6));
  c.drawLine(a, d, _stroke(Colors.white, 1.6));
  for (final o in [a, b, d]) {
    c.drawCircle(o, 2.3, _fill(Colors.white));
  }
}

/// Fanned payment cards with a verified badge. 120 x 80.
void paintWalletCards(Canvas c, Size s, double t) {
  const grads = [
    [Color(0xFF6D5BE0), Color(0xFF9D8DFF)],
    [Color(0xFFEC5FA5), Color(0xFFFF9BC9)],
    [Color(0xFF1FB88A), Color(0xFF59E3B5)],
  ];
  const centers = [Offset(46, 36), Offset(54, 40), Offset(62, 44)];
  const base = [-.28, -.08, .12];
  for (var i = 0; i < 3; i++) {
    c.save();
    c.translate(centers[i].dx, centers[i].dy + 2 * _s(t, 1, i * .2));
    c.rotate(base[i] + .04 * _s(t, 1, i * .2 + .3));
    final r = Rect.fromCenter(center: Offset.zero, width: 68, height: 42);
    final rr = RRect.fromRectAndRadius(r, const Radius.circular(8));
    c.drawRRect(
      rr,
      Paint()
        ..shader = LinearGradient(colors: grads[i]).createShader(r),
    );
    c.drawRect(Rect.fromLTWH(-34, -6, 68, 6), _fill(Colors.black.withValues(alpha: .22)));
    c.drawRRect(_rr(-27, 6, 12, 9, 2), _fill(kGold));
    if (i == 2) {
      c.save();
      c.clipRRect(rr);
      final x = -60 + _frac(t * 2) * 130;
      c.drawRect(Rect.fromLTWH(x, -30, 14, 70), _fill(Colors.white.withValues(alpha: .28)));
      c.restore();
    }
    c.restore();
  }
  final bp = t % 1.0;
  final sc = _seg(bp, .05, .25, Curves.easeOutBack) * (1 - _seg(bp, .88, 1));
  if (sc > 0) {
    c.save();
    c.translate(98, 58);
    c.scale(sc, sc);
    c.drawCircle(Offset.zero, 12, _fill(kMint));
    c.drawCircle(Offset.zero, 12, _stroke(Colors.white.withValues(alpha: .6), 1.5));
    c.drawPath(
      Path()
        ..moveTo(-5, 0)
        ..lineTo(-1.5, 4)
        ..lineTo(5.5, -4),
      _stroke(Colors.white, 2.4),
    );
    c.restore();
  }
}

/// Speech bubbles with a "?" and a typing indicator. 90 x 70.
void paintHelpBubbles(Canvas c, Size s, double t) {
  final b1 = 3 * _s(t);
  c.drawRRect(_rr(6, 6 + b1, 42, 32, 13), _fill(const Color(0xFF7C6CF6)));
  c.drawPath(
    Path()
      ..moveTo(14, 36 + b1)
      ..lineTo(10, 46 + b1)
      ..lineTo(26, 37 + b1)
      ..close(),
    _fill(const Color(0xFF7C6CF6)),
  );
  _label(c, '?', Offset(27, 22 + b1), 20, Colors.white);
  final b2 = 3 * _s(t, 1, .5);
  c.drawRRect(_rr(42, 30 + b2, 42, 26, 13), _fill(Colors.white.withValues(alpha: .92)));
  c.drawPath(
    Path()
      ..moveTo(74, 54 + b2)
      ..lineTo(80, 64 + b2)
      ..lineTo(66, 55 + b2)
      ..close(),
    _fill(Colors.white.withValues(alpha: .92)),
  );
  for (var i = 0; i < 3; i++) {
    c.drawCircle(
      Offset(54 + i * 9.0, 43 + b2 - 3 * _p(t, 2, -i * .15) ),
      2.4,
      _fill(const Color(0xFF5B4BC9)),
    );
  }
  _sparkle(c, const Offset(70, 12), 3 + 4 * _p(t, 2), kGold);
}

/// Falling confetti behind the podium (fills its parent).
void paintConfetti(Canvas c, Size s, double t) {
  const palette = [kGold, kPink, kSky, kMint, kViolet];
  for (var i = 0; i < 22; i++) {
    final p = (t * (1 + i % 2) + _h(i, 1)) % 1.0;
    final x = s.width * (.06 + .88 * _h(i, 2)) + 8 * _s(t, 2, _h(i, 3));
    final y = -8 + (s.height + 16) * p;
    final a = p < .1 ? p / .1 : (p > .85 ? (1 - p) / .15 : 1.0);
    c.save();
    c.translate(x, y);
    c.rotate((t * (2 + i % 3) + _h(i, 4)) * math.pi * 2);
    c.drawRect(
      Rect.fromCenter(center: Offset.zero, width: 4, height: 7),
      _fill(palette[i % 5].withValues(alpha: .85 * a)),
    );
    c.restore();
  }
}

/// Paper plane crossing a dotted arc. 100 x 60.
void paintPlane(Canvas c, Size s, double t) {
  Offset at(double q) => Offset(8 + 84 * q, 42 - 26 * math.sin(q * math.pi));
  for (var i = 0; i <= 20; i++) {
    c.drawCircle(at(i / 20), 1, _fill(Colors.white.withValues(alpha: .18)));
  }
  final vis = _seg(t, 0, .08) * (1 - _seg(t, .9, 1));
  for (var k = 1; k <= 8; k++) {
    final q = t - k * .035;
    if (q < 0) continue;
    c.drawCircle(at(q), 1.7, _fill(Colors.white.withValues(alpha: (1 - k / 9) * .6 * vis)));
  }
  final pos = at(t);
  final ang = math.atan2(-26 * math.pi * math.cos(t * math.pi), 84);
  c.save();
  c.translate(pos.dx, pos.dy);
  c.rotate(ang);
  c.scale(1.4, 1.4);
  final plane = Path()
    ..moveTo(9, 0)
    ..lineTo(-8, -6)
    ..lineTo(-4, 0)
    ..lineTo(-8, 6)
    ..close();
  c.drawPath(plane, _fill(Colors.white.withValues(alpha: vis)));
  c.drawLine(const Offset(9, 0), const Offset(-4, 0), _stroke(kViolet.withValues(alpha: vis), 1));
  c.restore();
}

/// Orbiting dots around a pulsing star, used while the page loads. 80 x 80.
void paintLoader(Canvas c, Size s, double t) {
  const o = Offset(40, 40);
  c.drawCircle(o, 26, _stroke(kViolet.withValues(alpha: .25), 2));
  const cols = [kViolet, kPink, kGold];
  for (var i = 0; i < 3; i++) {
    final a = (t + i / 3) * math.pi * 2 - math.pi / 2;
    final pos = o + Offset(math.cos(a), math.sin(a)) * 26;
    c.drawCircle(pos, 7, _fill(cols[i].withValues(alpha: .25)));
    c.drawCircle(pos, 4.2, _fill(cols[i]));
  }
  c.drawPath(_starPath(o, 11 + 2 * _s(t, 2)), _fill(kGold));
}

/// Page-wide soft colour blobs (fills its parent).
void paintAmbient(Canvas c, Size s, double t) {
  const cols = [Color(0xFF7C6CF6), Color(0xFFFF7AB6), Color(0xFF59C3FF)];
  for (var i = 0; i < 3; i++) {
    final a = (t + i / 3) * math.pi * 2;
    final o = Offset(
      s.width * (.2 + .3 * i + .08 * math.cos(a)),
      s.height * (.25 + .25 * i + .06 * math.sin(a)),
    );
    final r = s.shortestSide * .75;
    c.drawCircle(
      o,
      r,
      Paint()
        ..shader = RadialGradient(
          colors: [cols[i].withValues(alpha: .13), cols[i].withValues(alpha: 0)],
        ).createShader(Rect.fromCircle(center: o, radius: r)),
    );
  }
}

/// Footer waves and rising bubbles (fills its parent).
void paintFooterFx(Canvas c, Size s, double t) {
  for (var w = 0; w < 3; w++) {
    final base = 12.0 + w * 7;
    final path = Path()..moveTo(0, 0)..lineTo(0, base);
    for (var x = 0.0; x <= s.width + 6; x += 6) {
      path.lineTo(
        x,
        base + (4.0 + w * 2) * math.sin((x / s.width * (2 + w) + t * (w + 1)) * math.pi * 2),
      );
    }
    path..lineTo(s.width, 0)..close();
    c.drawPath(path, _fill(Colors.white.withValues(alpha: .04 + .02 * w)));
  }
  for (var i = 0; i < 14; i++) {
    final p = (t * (1 + i % 2) + _h(i, 1)) % 1.0;
    c.drawCircle(
      Offset(s.width * _h(i, 2), s.height * (1 - p)),
      1.5 + 2.5 * _h(i, 3),
      _fill(Colors.white.withValues(alpha: math.sin(math.pi * p) * .3)),
    );
  }
}

// ═══════════════════════════ SERVICES ═══════════════════════════════════
void _tri(Canvas c, Offset o, double r, bool up, Paint p) {
  final d = up ? -1.0 : 1.0;
  c.drawPath(
    Path()
      ..moveTo(o.dx, o.dy + d * r)
      ..lineTo(o.dx - r, o.dy - d * r * .7)
      ..lineTo(o.dx + r, o.dy - d * r * .7)
      ..close(),
    p,
  );
}

/// One small scene per VAS service key. 100 x 72.
void paintService(Canvas c, Size s, double t, String kind, Color color) {
  switch (kind) {
    case 'airtime':
      final body = RRect.fromRectAndRadius(
        Rect.fromCenter(center: const Offset(44, 38), width: 32, height: 56),
        const Radius.circular(8),
      );
      c.drawRRect(body, _fill(color.withValues(alpha: .18)));
      c.drawRRect(body, _stroke(color, 2.2));
      for (var i = 0; i < 9; i++) {
        final l = _p(t, 1, -i / 9);
        c.drawCircle(
          Offset(34 + (i % 3) * 10.0, 27 + (i ~/ 3) * 9.0),
          2.2,
          _fill(color.withValues(alpha: .25 + .75 * l * l * l)),
        );
      }
      c.drawCircle(const Offset(44, 58), 3, _fill(kMint));
      for (var j = 0; j < 3; j++) {
        final p = (t + j / 3) % 1.0;
        c.drawArc(
          Rect.fromCircle(center: const Offset(60, 22), radius: 6 + 20 * p),
          -math.pi / 2,
          math.pi / 2,
          false,
          _stroke(color.withValues(alpha: (1 - p) * .85), 2),
        );
      }
    case 'data':
      const o = Offset(50, 58);
      c.drawCircle(o, 3.6, _fill(color));
      for (var i = 0; i < 3; i++) {
        final l = _p(t, 1, -i * .14);
        c.drawArc(
          Rect.fromCircle(center: o, radius: 14.0 + i * 12),
          -math.pi * .75,
          math.pi * .5,
          false,
          _stroke(color.withValues(alpha: .2 + .8 * l * l), 3.4),
        );
      }
      final u = (t * 2) % 1.0;
      final d = (t * 2 + .5) % 1.0;
      _tri(c, Offset(14, 62 - 46 * u), 4, true, _fill(kMint.withValues(alpha: math.sin(math.pi * u))));
      _tri(c, Offset(86, 16 + 46 * d), 4, false, _fill(kPink.withValues(alpha: math.sin(math.pi * d))));
    case 'tv':
      c.drawLine(const Offset(50, 17), const Offset(38, 5), _stroke(color, 2));
      c.drawLine(const Offset(50, 17), const Offset(62, 5), _stroke(color, 2));
      final tv = _rr(16, 17, 68, 42, 9);
      c.drawRRect(tv, _fill(color.withValues(alpha: .15)));
      c.drawRRect(tv, _stroke(color, 2.2));
      final screen = _rr(22, 23, 56, 30, 5);
      c.drawRRect(screen, _fill(const Color(0xFF0E0C22)));
      c.save();
      c.clipRRect(screen);
      const bars = [kPink, kGold, kMint, kSky, kViolet];
      for (var i = 0; i < 5; i++) {
        final h = 6 + 20 * _p(t, 2, i * .21);
        c.drawRect(Rect.fromLTWH(25 + i * 10.5, 51 - h, 8, h), _fill(bars[i].withValues(alpha: .9)));
      }
      c.drawRect(Rect.fromLTWH(22, 23 + 30 * ((t * 2) % 1.0), 56, 2), _fill(Colors.white.withValues(alpha: .22)));
      c.restore();
      c.drawLine(const Offset(30, 59), const Offset(26, 66), _stroke(color, 2));
      c.drawLine(const Offset(70, 59), const Offset(74, 66), _stroke(color, 2));
    case 'electricity':
      final g = _p(t, 2);
      c.drawCircle(
        const Offset(50, 36),
        28 + 4 * g,
        Paint()
          ..shader = RadialGradient(
            colors: [color.withValues(alpha: .35 + .15 * g), color.withValues(alpha: 0)],
          ).createShader(Rect.fromCircle(center: const Offset(50, 36), radius: 32)),
      );
      final bolt = Path()
        ..moveTo(56, 4)
        ..lineTo(30, 40)
        ..lineTo(47, 40)
        ..lineTo(40, 68)
        ..lineTo(70, 28)
        ..lineTo(53, 28)
        ..close();
      c.drawPath(bolt, _fill(color.withValues(alpha: .75 + .25 * _p(t, 5))));
      c.drawPath(bolt, _stroke(Colors.white.withValues(alpha: .7), 1.4));
      for (var i = 0; i < 4; i++) {
        final a = -math.pi / 2 + i * math.pi / 2 + math.pi / 4;
        final l = 4 + 6 * _p(t, 3, i * .25);
        final from = Offset(50 + 26 * math.cos(a), 36 + 26 * math.sin(a));
        c.drawLine(from, from + Offset(math.cos(a), math.sin(a)) * l,
            _stroke(Colors.white.withValues(alpha: .6), 1.6));
      }
    case 'education':
      c.save();
      c.translate(0, 2.5 * _s(t));
      final capBody = Path()
        ..moveTo(30, 34)
        ..lineTo(30, 48)
        ..quadraticBezierTo(50, 60, 70, 48)
        ..lineTo(70, 34)
        ..quadraticBezierTo(50, 46, 30, 34)
        ..close();
      c.drawPath(capBody, _fill(color.withValues(alpha: .55)));
      final top = Path()
        ..moveTo(50, 12)
        ..lineTo(88, 28)
        ..lineTo(50, 44)
        ..lineTo(12, 28)
        ..close();
      c.drawPath(top, _fill(color));
      c.drawPath(top, _stroke(Colors.white.withValues(alpha: .5), 1.4));
      final sway = 3 * _s(t, 2);
      c.drawLine(const Offset(80, 31), Offset(84 + sway, 48), _stroke(kGold, 2));
      c.drawCircle(Offset(84 + sway, 50), 3, _fill(kGold));
      c.restore();
      _sparkle(c, const Offset(20, 12), 2 + 5 * _p(t, 2), Colors.white);
      _sparkle(c, const Offset(88, 10), 2 + 5 * _p(t, 2, .5), kGold);
    default:
      c.drawCircle(const Offset(50, 36), 16 + 3 * _s(t, 2), _stroke(color.withValues(alpha: .6), 2));
      _sparkle(c, const Offset(50, 36), 10 + 4 * _p(t, 2), color);
  }
}

// ═══════════════════════════ SHARED WIDGETS ═════════════════════════════
/// Five stars that fill left to right to [rating] when first shown.
class RatingStars extends StatelessWidget {
  const RatingStars({
    super.key,
    required this.rating,
    this.size = 15,
    this.color = kGold,
  });

  final double rating;
  final double size;
  final Color color;

  @override
  Widget build(BuildContext context) {
    final off = Theme.of(context).colorScheme.outlineVariant;
    final gap = size * .15;
    return TweenAnimationBuilder<double>(
      tween: Tween(begin: 0, end: 1),
      duration: reduceMotionOf(context) ? Duration.zero : const Duration(milliseconds: 1100),
      curve: Curves.easeOutCubic,
      builder: (context, v, _) => CustomPaint(
        size: Size(size * 5 + gap * 4, size),
        painter: _StarsPainter(rating * v, color, off, gap),
      ),
    );
  }
}

class _StarsPainter extends CustomPainter {
  _StarsPainter(this.value, this.on, this.off, this.gap);

  final double value;
  final Color on;
  final Color off;
  final double gap;

  @override
  void paint(Canvas canvas, Size size) {
    final r = size.height / 2;
    for (var i = 0; i < 5; i++) {
      _fillStar(canvas, Offset(r + i * (2 * r + gap), r), r,
          (value - i).clamp(0.0, 1.0).toDouble(), on, off);
    }
  }

  @override
  bool shouldRepaint(_StarsPainter old) => old.value != value;
}

IconData featureIcon(String value) {
  final f = value.toLowerCase();
  if (f.contains('review')) return Icons.rate_review_rounded;
  if (f.contains('share') || f.contains('sponsor')) return Icons.campaign_rounded;
  if (f.contains('referral')) return Icons.people_alt_rounded;
  if (f.contains('reward') || f.contains('earn')) {
    return Icons.account_balance_wallet_rounded;
  }
  if (f.contains('location')) return Icons.location_on_rounded;
  if (f.contains('human') || f.contains('verif')) return Icons.verified_user_rounded;
  if (f.contains('support')) return Icons.support_agent_rounded;
  return Icons.check_circle_rounded;
}
