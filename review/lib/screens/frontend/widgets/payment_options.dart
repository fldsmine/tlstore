import 'package:cached_network_image/cached_network_image.dart';
import 'package:flutter/material.dart';
import 'package:review/services/media_url.dart';

import 'anim/illustrations.dart';
import 'anim/motion.dart';
import 'anim/section_heading.dart';
import 'auto_marquee.dart';

class PaymentOptions extends StatelessWidget {
  const PaymentOptions({
    super.key,
    required this.options,
  });

  final List<Map<String, dynamic>> options;

  @override
  Widget build(BuildContext context) {
    if (options.isEmpty) return const SizedBox.shrink();

    final theme = Theme.of(context);
    final colors = theme.colorScheme;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        SectionHeading(
          eyebrow: 'Payment options',
          title: 'Accepted payment methods',
          padding: const EdgeInsets.fromLTRB(18, 4, 18, 6),
          trailing: const Art(
            paint: paintWalletCards,
            designSize: Size(120, 80),
            width: 96,
            period: Duration(seconds: 5),
          ),
        ),
        AutoMarquee(
          itemCount: options.length,
          height: 76,
          speed: 35,
          itemSpacing: 10,
          pauseOnTouch: true,
          padding: const EdgeInsets.symmetric(horizontal: 10),
          itemBuilder: (context, index) {
            final option = options[index];

            final name = option['name']?.toString().trim() ?? '';
            final rawLogo = option['logo']?.toString();
            final logo = MediaUrl.resolve(rawLogo) ?? '';

            return Center(
              child: ClipRRect(
                borderRadius: BorderRadius.circular(16),
                child: Stack(
                  children: [
                    Container(
                      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                      decoration: BoxDecoration(
                        color: colors.surfaceContainerLow,
                        borderRadius: BorderRadius.circular(16),
                        border: Border.all(color: colors.outlineVariant),
                      ),
                      child: Row(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          ClipRRect(
                            borderRadius: BorderRadius.circular(10),
                            child: SizedBox(
                              width: 44,
                              height: 44,
                              child: logo.isEmpty
                                  ? _fallbackLogo(colors)
                                  : CachedNetworkImage(
                                      imageUrl: logo,
                                      fit: BoxFit.contain,
                                      errorWidget: (context, url, error) =>
                                          _fallbackLogo(colors),
                                    ),
                            ),
                          ),
                          const SizedBox(width: 10),
                          ConstrainedBox(
                            constraints: const BoxConstraints(maxWidth: 160),
                            child: Text(
                              name.isEmpty ? 'Payment method' : name,
                              maxLines: 2,
                              overflow: TextOverflow.ellipsis,
                              style: theme.textTheme.titleSmall?.copyWith(
                                fontWeight: FontWeight.w800,
                              ),
                            ),
                          ),
                        ],
                      ),
                    ),
                    // A light glint crosses each method in turn, so the strip
                    // reads as "live" without pulling focus from the logos.
                    Positioned.fill(
                      child: IgnorePointer(
                        child: Art.fill(
                          period: const Duration(seconds: 5),
                          restT: .5,
                          paint: (c, s, t) => _glint(c, s, t, index),
                        ),
                      ),
                    ),
                  ],
                ),
              ),
            );
          },
        ),
      ],
    );
  }

  static void _glint(Canvas c, Size s, double t, int index) {
    final p = (t + (index % 6) * .16) % 1.0;
    if (p > .28) return;
    final v = p / .28;
    final w = s.width * .45;
    final x = -w + v * (s.width + w * 2);
    final rect = Rect.fromLTWH(x, 0, w, s.height);
    c.drawRect(
      rect,
      Paint()
        ..shader = LinearGradient(
          colors: [
            Colors.white.withValues(alpha: 0),
            Colors.white.withValues(alpha: .16),
            Colors.white.withValues(alpha: 0),
          ],
        ).createShader(rect),
    );
  }

  Widget _fallbackLogo(ColorScheme colors) {
    return ColoredBox(
      color: colors.primaryContainer,
      child: Icon(
        Icons.account_balance_wallet_rounded,
        color: colors.onPrimaryContainer,
      ),
    );
  }
}
