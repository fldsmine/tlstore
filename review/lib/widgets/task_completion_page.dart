import 'dart:math' as math;

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:share_plus/share_plus.dart';

import '../core/links/referral_link.dart';
import '../services/auth_api.dart';
import 'auth_components.dart';

/// Shared celebration and referral prompt shown after a task is submitted.
///
/// The referral code comes straight from the session user
/// ([user]`['referral_code']`), so the page never has to call the API to build
/// the link or to share it.
class TaskCompletionPage extends StatefulWidget {
  const TaskCompletionPage({
    super.key,
    required this.api,
    required this.token,
    required this.user,
    required this.taskLabel,
  });

  final AuthApi api;
  final String token;
  final Map<String, dynamic> user;
  final String taskLabel;

  @override
  State<TaskCompletionPage> createState() => _TaskCompletionPageState();
}

class _TaskCompletionPageState extends State<TaskCompletionPage>
    with TickerProviderStateMixin {
  /// Runs once: pops the medallion in and slides the greeting up.
  late final AnimationController _intro = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 900),
  )..forward();

  /// Loops: medallion bob, halo rings and orbiting sparkles.
  late final AnimationController _loop = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 3400),
  )..repeat();

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    // Respect "reduce motion": keep one frame and stop ticking.
    final reduceMotion = MediaQuery.disableAnimationsOf(context);
    if (reduceMotion && _loop.isAnimating) {
      _loop.stop();
      _intro.value = 1;
    } else if (!reduceMotion && !_loop.isAnimating) {
      _loop.repeat();
    }
  }

  @override
  void dispose() {
    _intro.dispose();
    _loop.dispose();
    super.dispose();
  }

  String get _referralCode =>
      (widget.user['referral_code']?.toString() ?? '').trim();

  String? get _referralLink => _referralCode.isEmpty
      ? null
      : ReferralLink.referralWebLink(_referralCode).toString();

  Future<void> _copyLink() async {
    final link = _referralLink;
    if (link == null) return;
    await Clipboard.setData(ClipboardData(text: link));
    if (mounted) showAuthMessage(context, 'Referral link copied.');
  }

  Future<void> _shareLink() async {
    if (_referralCode.isEmpty) return;
    await SharePlus.instance.share(
      ShareParams(
        text: ReferralLink.shareMessage(_referralCode),
        subject: 'Join Trust Lens Store',
      ),
    );
  }

  void _closeToHome() {
    Navigator.of(context).popUntil((route) => route.isFirst);
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final fullName = widget.user['full_name']?.toString().trim() ?? '';
    final firstName = fullName.isEmpty
        ? (widget.user['username']?.toString().trim().isNotEmpty == true
            ? widget.user['username'].toString().trim()
            : 'there')
        : fullName.split(RegExp(r'\s+')).first;
    final referralLink = _referralLink;

    return Scaffold(
      backgroundColor: colors.surfaceContainerLow,
      body: Stack(
        children: [
          SafeArea(
            child: Column(
              children: [
                Expanded(
                  child: ListView(
                    padding: const EdgeInsets.fromLTRB(20, 8, 20, 18),
                    children: [
                      Align(
                        alignment: Alignment.centerRight,
                        child: IconButton.filledTonal(
                          tooltip: 'Close and return to home',
                          onPressed: _closeToHome,
                          icon: const Icon(Icons.close_rounded),
                        ),
                      ),
                      const SizedBox(height: 4),
                      Row(
                        crossAxisAlignment: CrossAxisAlignment.center,
                        children: [
                          Expanded(
                            flex: 4,
                            child: _CompletionHero(intro: _intro, loop: _loop),
                          ),
                          const SizedBox(width: 18),
                          Expanded(
                            flex: 5,
                            child: _IntroSlide(
                              animation: _intro,
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  Text(
                                    'Nice work, $firstName!',
                                    style: theme.textTheme.titleLarge?.copyWith(
                                      fontWeight: FontWeight.w900,
                                    ),
                                  ),
                                  const SizedBox(height: 7),
                                  Text(
                                    'Your ${widget.taskLabel.toLowerCase()} has been submitted.',
                                    style: theme.textTheme.bodyMedium?.copyWith(
                                      color: colors.onSurfaceVariant,
                                      height: 1.4,
                                    ),
                                  ),
                                ],
                              ),
                            ),
                          ),
                        ],
                      ),
                      const SizedBox(height: 26),
                      Text(
                        'What’s next?',
                        style: theme.textTheme.titleLarge?.copyWith(
                          fontWeight: FontWeight.w900,
                        ),
                      ),
                      const SizedBox(height: 7),
                      Text(
                        'Our team will review your submission. Your reward will be added after it is approved.',
                        style: theme.textTheme.bodyMedium?.copyWith(
                          color: colors.onSurfaceVariant,
                          height: 1.45,
                        ),
                      ),
                      const SizedBox(height: 22),
                      Card(
                        margin: EdgeInsets.zero,
                        color: colors.surface,
                        elevation: 0,
                        shape: RoundedRectangleBorder(
                          borderRadius: BorderRadius.circular(22),
                          side: BorderSide(color: colors.outlineVariant),
                        ),
                        child: Padding(
                          padding: const EdgeInsets.all(18),
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Row(
                                children: [
                                  Container(
                                    width: 54,
                                    height: 54,
                                    decoration: BoxDecoration(
                                      color: colors.secondaryContainer,
                                      borderRadius: BorderRadius.circular(16),
                                    ),
                                    child: Icon(
                                      Icons.people_alt_rounded,
                                      color: colors.onSecondaryContainer,
                                      size: 29,
                                    ),
                                  ),
                                  const SizedBox(width: 13),
                                  Expanded(
                                    child: Text(
                                      'Earn extra by inviting friends',
                                      style: theme.textTheme.titleMedium
                                          ?.copyWith(
                                            fontWeight: FontWeight.w900,
                                          ),
                                    ),
                                  ),
                                ],
                              ),
                              const SizedBox(height: 12),
                              Text(
                                'Invite friends to TL Store with your personal link. You can earn referral rewards when they subscribe or complete eligible tasks.',
                                style: theme.textTheme.bodyMedium?.copyWith(
                                  color: colors.onSurfaceVariant,
                                  height: 1.45,
                                ),
                              ),
                              const SizedBox(height: 17),
                              Text(
                                'Share this link',
                                style: theme.textTheme.labelLarge?.copyWith(
                                  fontWeight: FontWeight.w800,
                                ),
                              ),
                              const SizedBox(height: 8),
                              if (referralLink != null)
                                Container(
                                  padding: const EdgeInsets.fromLTRB(
                                    12,
                                    9,
                                    5,
                                    9,
                                  ),
                                  decoration: BoxDecoration(
                                    color: colors.surfaceContainerHighest,
                                    borderRadius: BorderRadius.circular(13),
                                  ),
                                  child: Row(
                                    children: [
                                      Expanded(
                                        child: SelectableText(
                                          referralLink,
                                          maxLines: 2,
                                          style: theme.textTheme.bodySmall
                                              ?.copyWith(
                                                fontWeight: FontWeight.w700,
                                              ),
                                        ),
                                      ),
                                      const SizedBox(width: 6),
                                      IconButton.filledTonal(
                                        tooltip: 'Copy referral link',
                                        onPressed: _copyLink,
                                        icon: const Icon(Icons.copy_rounded),
                                      ),
                                    ],
                                  ),
                                )
                              else
                                Text(
                                  'Your referral code is not available on this session. You can find your link later on the Refer & earn page.',
                                  style: theme.textTheme.bodySmall?.copyWith(
                                    color: colors.onSurfaceVariant,
                                  ),
                                ),
                              if (referralLink != null) ...[
                                const SizedBox(height: 12),
                                SizedBox(
                                  width: double.infinity,
                                  child: FilledButton.icon(
                                    onPressed: _shareLink,
                                    icon: const Icon(Icons.share_rounded),
                                    label: const Text('Share with friends'),
                                  ),
                                ),
                              ],
                            ],
                          ),
                        ),
                      ),
                    ],
                  ),
                ),
                Padding(
                  padding: const EdgeInsets.fromLTRB(20, 8, 20, 14),
                  child: SizedBox(
                    width: double.infinity,
                    child: FilledButton(
                      onPressed: _closeToHome,
                      style: FilledButton.styleFrom(
                        minimumSize: const Size.fromHeight(54),
                      ),
                      child: const Text('Continue to Home'),
                    ),
                  ),
                ),
              ],
            ),
          ),
          // Ribbons drop over the congratulations page. IgnorePointer keeps the
          // whole page usable while they fall.
          Positioned.fill(
            child: IgnorePointer(
              child: _RibbonRain(
                palette: [
                  colors.primary,
                  colors.secondary,
                  colors.tertiary,
                  const Color(0xFFFDE047),
                  const Color(0xFFFBCFE8),
                  const Color(0xFFA7F3D0),
                ],
              ),
            ),
          ),
        ],
      ),
    );
  }
}

/// Fades and lifts its child as the page opens.
class _IntroSlide extends StatelessWidget {
  const _IntroSlide({required this.animation, required this.child});

  final Animation<double> animation;
  final Widget child;

  @override
  Widget build(BuildContext context) {
    return AnimatedBuilder(
      animation: animation,
      builder: (context, built) {
        final t = Curves.easeOutCubic.transform(
          math.min(1.0, math.max(0.0, animation.value)),
        );
        return Opacity(
          opacity: t,
          child: Transform.translate(
            offset: Offset(0, 12 * (1 - t)),
            child: built,
          ),
        );
      },
      child: child,
    );
  }
}

/// Animated medal in a gradient tile: halo rings expand, sparkles orbit and the
/// medal bobs while a tick badge pops in on arrival.
class _CompletionHero extends StatelessWidget {
  const _CompletionHero({required this.intro, required this.loop});

  final Animation<double> intro;
  final Animation<double> loop;

  @override
  Widget build(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    return SizedBox(
      height: 150,
      child: AnimatedBuilder(
        animation: Listenable.merge([intro, loop]),
        builder: (context, _) {
          final pop = Curves.easeOutBack.transform(
            math.min(1.0, math.max(0.0, intro.value)),
          );
          return _tile(colors, pop, loop.value);
        },
      ),
    );
  }

  Widget _tile(ColorScheme colors, double pop, double t) {
    return Container(
      decoration: BoxDecoration(
        gradient: LinearGradient(
          begin: Alignment.topLeft,
          end: Alignment.bottomRight,
          colors: [colors.primary, colors.secondary],
        ),
        borderRadius: BorderRadius.circular(28),
        boxShadow: [
          BoxShadow(
            color: colors.primary.withValues(alpha: .26),
            blurRadius: 22,
            offset: const Offset(0, 10),
          ),
        ],
      ),
      child: ClipRRect(
        borderRadius: BorderRadius.circular(28),
        child: Stack(
          alignment: Alignment.center,
          children: [
            Positioned.fill(
              child: DecoratedBox(
                decoration: BoxDecoration(
                  gradient: RadialGradient(
                    center: const Alignment(0, -.2),
                    radius: .95,
                    colors: [
                      Colors.white.withValues(alpha: .20),
                      Colors.transparent,
                    ],
                  ),
                ),
              ),
            ),
            // Expanding halo rings.
            for (var i = 0; i < 3; i++) _halo((t + i / 3) % 1),
            // Sparkles circling the medal.
            for (var i = 0; i < 3; i++) _sparkle(t, i),
            Transform.translate(
              offset: Offset(0, math.sin(t * math.pi * 2) * 3.5),
              child: Transform.scale(scale: .72 + .28 * pop, child: _medal(colors, pop)),
            ),
          ],
        ),
      ),
    );
  }

  Widget _halo(double progress) => Transform.scale(
    scale: .55 + progress * .95,
    child: Container(
      width: 96,
      height: 96,
      decoration: BoxDecoration(
        shape: BoxShape.circle,
        border: Border.all(
          color: Colors.white.withValues(alpha: .22 * (1 - progress)),
          width: 1.4,
        ),
      ),
    ),
  );

  Widget _sparkle(double t, int index) {
    final angle = t * math.pi * 2 + index * (math.pi * 2 / 3);
    final pulse = .65 + .45 * (.5 + .5 * math.sin(t * math.pi * 2 + index * 1.7));
    return Align(
      alignment: Alignment(math.cos(angle) * .66, math.sin(angle) * .58),
      child: Transform.rotate(
        angle: angle,
        child: Transform.scale(
          scale: pulse,
          child: Icon(
            Icons.auto_awesome_rounded,
            size: 13,
            color: Colors.white.withValues(alpha: .9),
          ),
        ),
      ),
    );
  }

  Widget _medal(ColorScheme colors, double pop) {
    return SizedBox(
      width: 82,
      height: 82,
      child: Stack(
        alignment: Alignment.center,
        children: [
          Container(
            width: 78,
            height: 78,
            alignment: Alignment.center,
            decoration: BoxDecoration(
              shape: BoxShape.circle,
              color: Colors.white.withValues(alpha: .16),
              border: Border.all(
                color: Colors.white.withValues(alpha: .55),
                width: 1.6,
              ),
            ),
            child: const Icon(
              Icons.emoji_events_rounded,
              size: 40,
              color: Colors.white,
            ),
          ),
          Positioned(
            right: 0,
            bottom: 0,
            child: Transform.scale(
              scale: math.min(1.0, math.max(0.0, pop)),
              child: Container(
                width: 27,
                height: 27,
                alignment: Alignment.center,
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  color: colors.tertiaryContainer,
                  border: Border.all(color: Colors.white, width: 1.6),
                ),
                child: Icon(
                  Icons.check_rounded,
                  size: 15,
                  color: colors.onTertiaryContainer,
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }
}

/// Ribbons drifting down the whole page.
class _RibbonRain extends StatefulWidget {
  const _RibbonRain({required this.palette});

  final List<Color> palette;

  @override
  State<_RibbonRain> createState() => _RibbonRainState();
}

class _RibbonRainState extends State<_RibbonRain>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 2800),
  )..repeat();

  static final List<_RibbonPiece> _pieces = _buildPieces();

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (MediaQuery.disableAnimationsOf(context) && _controller.isAnimating) {
      _controller.stop();
    }
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return RepaintBoundary(
      child: AnimatedBuilder(
        animation: _controller,
        builder: (context, _) => CustomPaint(
          painter: _RibbonPainter(
            progress: _controller.value,
            pieces: _pieces,
            palette: widget.palette,
          ),
          child: const SizedBox.expand(),
        ),
      ),
    );
  }

  static List<_RibbonPiece> _buildPieces() {
    final random = math.Random(20260115);
    return List<_RibbonPiece>.generate(30, (index) {
      return _RibbonPiece(
        x: random.nextDouble(),
        phase: random.nextDouble(),
        width: 4 + random.nextDouble() * 5,
        height: 9 + random.nextDouble() * 14,
        sway: 8 + random.nextDouble() * 26,
        spin: (random.nextDouble() - .5) * 2.2,
        tilt: random.nextDouble() * math.pi,
        colorIndex: index,
      );
    });
  }
}

class _RibbonPiece {
  const _RibbonPiece({
    required this.x,
    required this.phase,
    required this.width,
    required this.height,
    required this.sway,
    required this.spin,
    required this.tilt,
    required this.colorIndex,
  });

  final double x;
  final double phase;
  final double width;
  final double height;
  final double sway;
  final double spin;
  final double tilt;
  final int colorIndex;
}

class _RibbonPainter extends CustomPainter {
  _RibbonPainter({
    required this.progress,
    required this.pieces,
    required this.palette,
  });

  final double progress;
  final List<_RibbonPiece> pieces;
  final List<Color> palette;

  @override
  void paint(Canvas canvas, Size size) {
    if (palette.isEmpty) return;
    final paint = Paint();
    for (final piece in pieces) {
      final fall = (progress + piece.phase) % 1.0;
      final y = -26 + fall * (size.height + 52);
      final swayPhase = fall * math.pi * 2 + piece.phase * math.pi * 2;
      final x = piece.x * size.width + math.sin(swayPhase) * piece.sway;
      final angle = piece.tilt + fall * piece.spin * math.pi;
      final alpha = math.min(
        math.min(1.0, fall / .08),
        math.min(1.0, (1 - fall) / .12),
      );
      if (alpha <= .01) continue;

      final color = palette[piece.colorIndex % palette.length];
      paint.color = color.withValues(alpha: .85 * alpha);
      canvas.save();
      canvas.translate(x, y);
      canvas.rotate(angle);
      canvas.drawRRect(
        RRect.fromRectAndRadius(
          Rect.fromCenter(
            center: Offset.zero,
            width: piece.width,
            height: piece.height,
          ),
          Radius.circular(piece.width / 2),
        ),
        paint,
      );
      canvas.restore();
    }
  }

  @override
  bool shouldRepaint(covariant _RibbonPainter oldDelegate) =>
      oldDelegate.progress != progress ||
      oldDelegate.pieces != pieces ||
      oldDelegate.palette != palette;
}
