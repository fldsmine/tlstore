import 'dart:async';

import 'package:cached_network_image/cached_network_image.dart';
import 'package:flutter/material.dart';
import 'package:review/services/media_url.dart';

import 'anim/illustrations.dart';
import 'anim/motion.dart';

class BannerSection extends StatelessWidget {
  final Map<String, dynamic> banner;
  final Map<String, dynamic> user;
  final VoidCallback onPrimaryAction;
  final VoidCallback onSecondaryAction;

  /// Fired when the logo row is tapped. The landing page uses it as a home
  /// button: members land back on their dashboard instead of scrolling up.
  final VoidCallback? onTopBarTap;
  /// Short phrases (e.g. the platform features) that rotate under the subtitle.
  final List<String> highlights;

  const BannerSection({
    super.key,
    required this.banner,
    required this.user,
    required this.onPrimaryAction,
    required this.onSecondaryAction,
    this.onTopBarTap,
    this.highlights = const [],
  });

  @override
  Widget build(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    final image = _image(banner['image']);
    final isLoggin = user['status'] == 'active';
    const radius = BorderRadius.only(
      bottomLeft: Radius.circular(30),
      bottomRight: Radius.circular(30),
    );

    return ClipRRect(
      borderRadius: radius,
      child: DecoratedBox(
        decoration: BoxDecoration(
          gradient: LinearGradient(
            colors: [colors.primary, colors.secondary],
            begin: Alignment.topLeft,
            end: Alignment.bottomRight,
          ),
        ),
        child: Stack(
          children: [
            if (image.isNotEmpty)
              Positioned.fill(
                child: Opacity(
                  opacity: .22,
                  child: CachedNetworkImage(
                    imageUrl: image,
                    fit: BoxFit.cover,
                    color: Colors.black.withValues(alpha: .4),
                    colorBlendMode: BlendMode.darken,
                    errorWidget: (context, url, error) => const SizedBox.shrink(),
                  ),
                ),
              ),
            const Positioned.fill(
              child: IgnorePointer(
                child: Art.fill(paint: paintAurora, period: Duration(seconds: 18)),
              ),
            ),
            LayoutBuilder(
              builder: (context, c) {
                final wide = c.maxWidth >= 760;
                return InView(
                  duration: const Duration(milliseconds: 1700),
                  threshold: 1.2,
                  builder: (context, t) {
                    final text = _text(context, t, colors, isLoggin, wide);

                    return Padding(
                      padding: const EdgeInsets.fromLTRB(24, 20, 24, 32),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          _topBar(),
                          const SizedBox(height: 12),
                          if (wide)
                            Row(
                              crossAxisAlignment: CrossAxisAlignment.center,
                              children: [
                                Expanded(flex: 6, child: text),
                                const SizedBox(width: 16),
                                const Expanded(flex: 5, child: HeroArt(height: 340)),
                              ],
                            )
                          else ...[
                            text,
                            const SizedBox(height: 8),
                            const Center(child: HeroArt(height: 250)),
                          ],
                        ],
                      ),
                    );
                  },
                );
              },
            ),
          ],
        ),
      ),
    );
  }

  /// Logo row of the banner. The whole row is tappable so the brand mark works
  /// as a home button ([onTopBarTap]); the search button keeps its own tap.
  Widget _topBar() => Material(
    type: MaterialType.transparency,
    child: InkWell(
      onTap: onTopBarTap,
      borderRadius: BorderRadius.circular(18),
      splashColor: Colors.white.withValues(alpha: .12),
      highlightColor: Colors.white.withValues(alpha: .06),
      child: Semantics(
        button: onTopBarTap != null,
        label: 'Back to home',
        child: Row(
          children: [
            Image.asset(
              'assets/others/logo.png',
              fit: BoxFit.cover,
              height: 64,
              errorBuilder: (context, error, stack) => const Text(
                'TLStore',
                style: TextStyle(
                  color: Colors.white,
                  fontSize: 22,
                  fontWeight: FontWeight.w900,
                ),
              ),
            ),
            const Spacer(),
            IconButton.filledTonal(
              tooltip: 'search user',
              style: IconButton.styleFrom(
                backgroundColor: Colors.black38.withValues(alpha: .3),
              ),
              icon: const Icon(Icons.search_rounded, color: Colors.white),
              onPressed: () {},
            ),
          ],
        ),
      ),
    ),
  );

  Widget _text(
    BuildContext context,
    double t,
    ColorScheme colors,
    bool isLoggin,
    bool wide,
  ) {
    final words = _text2(banner['title'], 'Review. Share. Earn.').split(RegExp(r'\s+'));
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Wrap(
          spacing: wide ? 12 : 8,
          runSpacing: 0,
          children: [
            for (var i = 0; i < words.length; i++)
              Rise(
                t: t,
                begin: .04 * i,
                end: .04 * i + .3,
                dy: 22,
                child: Text(
                  words[i],
                  style: TextStyle(
                    color: Colors.white,
                    fontSize: wide ? 44 : 31,
                    fontWeight: FontWeight.w900,
                    height: 1.12,
                    letterSpacing: -.8,
                  ),
                ),
              ),
          ],
        ),
        const SizedBox(height: 14),
        Rise(
          t: t,
          begin: .32,
          end: .6,
          child: Text(
            _text2(
              banner['subtitle'],
              'A community marketplace for app feedback and sponsored sharing.',
            ),
            style: const TextStyle(
              color: Colors.white,
              fontSize: 16,
              fontWeight: FontWeight.w600,
              height: 1.35,
            ),
          ),
        ),
        if (highlights.isNotEmpty) ...[
          const SizedBox(height: 10),
          Rise(
            t: t,
            begin: .42,
            end: .7,
            child: _RotatingHighlight(items: highlights),
          ),
        ],
        const SizedBox(height: 12),
        Rise(
          t: t,
          begin: .5,
          end: .78,
          child: Text(
            _text2(
              banner['description'],
              'Discover opportunities, complete tasks, and earn rewards after approval.',
            ),
            style: const TextStyle(color: Colors.white70, fontSize: 14, height: 1.5),
            maxLines: 3,
            overflow: TextOverflow.ellipsis,
          ),
        ),
        const SizedBox(height: 22),
        Rise(
          t: t,
          begin: .62,
          end: .95,
          child: Wrap(
            spacing: 12,
            runSpacing: 10,
            children: [
              Loop(
                period: const Duration(milliseconds: 2600),
                restValue: 0,
                builder: (context, lt, child) {
                  final r = Curves.easeOut.transform(lt);
                  return Container(
                    decoration: BoxDecoration(
                      borderRadius: BorderRadius.circular(25),
                      boxShadow: [
                        BoxShadow(
                          color: Colors.white.withValues(alpha: .35 * (1 - r)),
                          spreadRadius: 10 * r,
                        ),
                      ],
                    ),
                    child: child,
                  );
                },
                child: ElevatedButton(
                  onPressed: onPrimaryAction,
                  style: ElevatedButton.styleFrom(
                    backgroundColor: Colors.white,
                    foregroundColor: colors.primary,
                    padding: const EdgeInsets.symmetric(horizontal: 26, vertical: 14),
                    shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(25)),
                  ),
                  child: Text(
                    isLoggin ? 'Dashboard' : _text2(banner['cta_text'], 'Register'),
                    style: const TextStyle(fontSize: 14, fontWeight: FontWeight.bold),
                  ),
                ),
              ),
              OutlinedButton(
                onPressed: onSecondaryAction,
                style: OutlinedButton.styleFrom(
                  foregroundColor: Colors.white,
                  side: const BorderSide(color: Colors.white),
                  padding: const EdgeInsets.symmetric(horizontal: 26, vertical: 14),
                  shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(25)),
                ),
                child: Text(
                  isLoggin ? 'Profile' : 'Sign In',
                  style: const TextStyle(fontSize: 14, fontWeight: FontWeight.bold),
                ),
              ),
            ],
          ),
        ),
      ],
    );
  }

  String _text2(Object? value, String fallback) {
    final text = value?.toString().trim() ?? '';
    return text.isEmpty || text == 'null' ? fallback : text;
  }

  String _image(Object? value) => MediaUrl.resolve(value?.toString()) ?? '';
}

/// Cycles through short phrases so "Members can:" reads as a live sentence.
class _RotatingHighlight extends StatefulWidget {
  const _RotatingHighlight({required this.items});

  final List<String> items;

  @override
  State<_RotatingHighlight> createState() => _RotatingHighlightState();
}

class _RotatingHighlightState extends State<_RotatingHighlight> {
  Timer? _timer;
  int _i = 0;

  @override
  void initState() {
    super.initState();
    if (widget.items.length > 1) {
      _timer = Timer.periodic(const Duration(milliseconds: 2400), (_) {
        if (mounted) setState(() => _i = (_i + 1) % widget.items.length);
      });
    }
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final item = widget.items[_i % widget.items.length];
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 9),
      decoration: BoxDecoration(
        color: Colors.white.withValues(alpha: .16),
        borderRadius: BorderRadius.circular(99),
        border: Border.all(color: Colors.white.withValues(alpha: .3)),
      ),
      child: AnimatedSwitcher(
        duration: reduceMotionOf(context) ? Duration.zero : const Duration(milliseconds: 420),
        switchInCurve: Curves.easeOutCubic,
        transitionBuilder: (child, anim) => FadeTransition(
          opacity: anim,
          child: SlideTransition(
            position: Tween(begin: const Offset(0, .6), end: Offset.zero).animate(anim),
            child: child,
          ),
        ),
        layoutBuilder: (current, previous) => Stack(
          alignment: Alignment.centerLeft,
          children: [...previous, if (current != null) current],
        ),
        child: Row(
          key: ValueKey(item),
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(featureIcon(item), size: 18, color: kGold),
            const SizedBox(width: 8),
            Flexible(
              child: Text(
                item,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: const TextStyle(
                  color: Colors.white,
                  fontWeight: FontWeight.w800,
                  fontSize: 14,
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
