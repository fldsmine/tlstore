import 'dart:math' as math;

import 'package:cached_network_image/cached_network_image.dart';
import 'package:flutter/material.dart';
import 'package:review/services/auth_api.dart';
import 'package:review/services/media_url.dart';

import '../../../../core/currency/money.dart';
import 'anim/illustrations.dart';
import 'anim/motion.dart';
import 'anim/section_heading.dart';
import 'auto_marquee.dart';

class AdShare extends StatelessWidget {

  final List<Map<String, dynamic>> ads;
  final AuthApi api;

  /// Called when a visitor taps a campaign card; guests are offered
  /// registration/log-in by the landing page.
  final ValueChanged<Map<String, dynamic>>? onOpenAd;

  const AdShare({
    super.key, 
    required this.ads, 
    required this.api, 
    this.onOpenAd,
  });

  @override
  Widget build(BuildContext context) {
    if (ads.isEmpty) return const SizedBox.shrink();
    final colors = Theme.of(context).colorScheme;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        const SectionHeading(
          eyebrow: 'Sponsored sharing',
          title: 'Featured tasks',
          description: 'See a sample of the public sharing opportunities.',
          trailing: Art(
            paint: paintShareNetwork,
            designSize: Size(120, 80),
            width: 96,
            period: Duration(seconds: 4),
          ),
        ),
        AutoMarquee(
          itemCount: ads.length,
          height: 226,
          speed: 30,
          itemSpacing: 12,
          pauseOnTouch: true,
          padding: const EdgeInsets.symmetric(horizontal: 18),

          itemBuilder: (context, index) {
            final ad = ads[index];
            final image = _image(ad['creative_path']);
            final currency = _text(ad['currency'], 'USD');
            final price = double.tryParse(ad['price']?.toString() ?? '') ?? 0;

            final fallback = ColoredBox(
              color: colors.secondaryContainer,
              child: Icon(
                Icons.campaign_rounded,
                size: 38,
                color: colors.onSecondaryContainer,
              ),
            );

            return SizedBox(
              width: 285,
              child: HoverLift(
                child: Card(
                  margin: EdgeInsets.zero,
                  clipBehavior: Clip.antiAlias,
                  elevation: 0,
                  color: colors.surfaceContainerLow,
                  shape: RoundedRectangleBorder(
                    borderRadius: BorderRadius.circular(22),
                    side: BorderSide(color: colors.outlineVariant),
                  ),
                  child: InkWell(
					  onTap: onOpenAd == null ? null : () => onOpenAd!(ad),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        SizedBox(
                          height: 124,
                          width: double.infinity,
                          child: Stack(
                            fit: StackFit.expand,
                            children: [
                              // Slow push-in keeps the creative alive.
                              ClipRect(
                                child: Loop(
                                  period: Duration(seconds: 9 + index % 3),
                                  builder: (context, t, child) => Transform.scale(
                                    scale: 1.06 + .05 * math.sin(t * math.pi * 2),
                                    child: child,
                                  ),
                                  child: image.isEmpty
                                      ? fallback
                                      : CachedNetworkImage(
                                          imageUrl: image,
                                          fit: BoxFit.cover,
                                          errorWidget: (context, url, error) => fallback,
                                        ),
                                ),
                              ),
                              Positioned(
                                top: 10,
                                right: 10,
                                child: _ShareChip(color: colors.primary),
                              ),
                            ],
                          ),
                        ),
                        Padding(
                          padding: const EdgeInsets.fromLTRB(14, 10, 14, 12),
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(
                                _text(ad['title'], 'Sponsored task'),
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                                style: Theme.of(context).textTheme.titleMedium
                                    ?.copyWith(fontWeight: FontWeight.w800),
                              ),
                              const SizedBox(height: 4),
                              Text(
                                _text(ad['description'], 'Share this campaign publicly.'),
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                                style: Theme.of(context).textTheme.bodySmall
                                    ?.copyWith(color: colors.onSurfaceVariant),
                              ),
                              const SizedBox(height: 6),
                              Row(
                                children: [
                                  Text(
                                    formatMajorMoney(price, currency),
                                    style: Theme.of(context).textTheme.titleSmall?.copyWith(
                                      color: colors.primary,
                                      fontWeight: FontWeight.w900,
                                    ),
                                  ),
                                  const Spacer(),
                                  Icon(Icons.open_in_new_rounded, size: 17, color: colors.primary),
                                ],
                              ),
                            ],
                          ),
                        ),
                      ],
                    ),
                  ),
                ),
              ),
            );
          },
        ),
        const SizedBox(height: 18),
      ],
    );
  }

  String _text(Object? value, String fallback) {
    final text = value?.toString().trim() ?? '';
    return text.isEmpty || text == 'null' ? fallback : text;
  }

  String _image(Object? value) => MediaUrl.resolve(value?.toString()) ?? '';
}

/// "Share & earn" chip whose icon pulses outward.
class _ShareChip extends StatelessWidget {
  const _ShareChip({required this.color});

  final Color color;

  @override
  Widget build(BuildContext context) => Loop(
    period: const Duration(milliseconds: 2200),
    builder: (context, t, _) {
      final p = Curves.easeOut.transform(t);
      return Container(
        padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 5),
        decoration: BoxDecoration(
          color: Colors.black.withValues(alpha: .55),
          borderRadius: BorderRadius.circular(99),
          boxShadow: [
            BoxShadow(color: color.withValues(alpha: .5 * (1 - p)), spreadRadius: 6 * p),
          ],
        ),
        child: const Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(Icons.ios_share_rounded, size: 13, color: Colors.white),
            SizedBox(width: 4),
            Text(
              'Share & earn',
              style: TextStyle(color: Colors.white, fontSize: 11, fontWeight: FontWeight.w800),
            ),
          ],
        ),
      );
    },
  );
}
