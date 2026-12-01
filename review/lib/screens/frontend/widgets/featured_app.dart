import 'dart:math' as math;

import 'package:flutter/material.dart';
import 'package:cached_network_image/cached_network_image.dart';
import 'package:review/services/media_url.dart';

import 'anim/illustrations.dart';
import 'anim/motion.dart';
import 'anim/section_heading.dart';
import 'auto_slide_view.dart';

class FeaturedApp extends StatefulWidget {
  final List<Map<String, dynamic>> apps;

  /// Called when a visitor opens an app card. The landing page uses it to
  /// offer registration/log-in to guests.
  final ValueChanged<Map<String, dynamic>>? onOpenApp;

  const FeaturedApp({super.key, required this.apps, this.onOpenApp});

  @override
  State<FeaturedApp> createState() => _FeaturedAppState();
}

class _FeaturedAppState extends State<FeaturedApp> {
  int _appsPage = 0;
  final _appsController = PageController(viewportFraction: .75);

  @override
  void dispose() {
    _appsController.dispose();
    super.dispose();
  }


  @override
  Widget build(BuildContext context) {
    if (widget.apps.isEmpty) return const SizedBox.shrink();
    final theme = Theme.of(context);
    final colors = theme.colorScheme;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        SectionHeading(
          eyebrow: 'Discover',
          title: 'Featured apps',
          description: 'Explore apps that are currently featured on TLStore.',
          trailing: Row(
            children: [
              IconButton.filledTonal(
                tooltip: 'Previous story',
                onPressed: _appsPage == 0
                    ? null
                    : () => _appsController.previousPage(
                        duration: const Duration(milliseconds: 250),
                        curve: Curves.easeOut,
                      ),
                icon: const Icon(Icons.chevron_left_rounded),
              ),
              const SizedBox(width: 4),
              IconButton.filledTonal(
                tooltip: 'Next story',
                onPressed: _appsPage >= widget.apps.length - 1
                    ? null
                    : () => _appsController.nextPage(
                        duration: const Duration(milliseconds: 250),
                        curve: Curves.easeOut,
                      ),
                icon: const Icon(Icons.chevron_right_rounded),
              ),
            ],
          ),
        ),
        AutoSlideView(
          controller: _appsController,
          onPageChanged: (i) => setState(() => _appsPage = i),
          height: 232,
          interval: const Duration(seconds: 4),
          viewportFraction: .75,
          padding: const EdgeInsets.symmetric(horizontal: 6),
          itemCount: widget.apps.length,
          itemBuilder: (context, index) {
            final app = widget.apps[index];
            final image = _image(app['cover_image']);
            final rating = double.tryParse(app['rating']?.toString() ?? '');
            final reviews = int.tryParse(app['total_reviews']?.toString() ?? '');
            return HoverLift(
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
                  onTap: widget.onOpenApp == null
                    ? null
                    : () => widget.onOpenApp!(app),
                  child: Stack(
                    children: [
                      Positioned.fill(
                        child: IgnorePointer(
                          child: Art.fill(
                            period: Duration(seconds: 7 + index % 3),
                            paint: (c, s, t) => _drift(c, s, t, colors.primary, index),
                          ),
                        ),
                      ),
                      Padding(
                        padding: const EdgeInsets.all(15),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Row(
                              children: [
                                _GlowThumb(
                                  glow: colors.primary,
                                  child: _mediaThumb(context, image, Icons.apps_rounded),
                                ),
                                const SizedBox(width: 12),
                                Expanded(
                                  child: Column(
                                    crossAxisAlignment: CrossAxisAlignment.start,
                                    children: [
                                      Text(
                                        _text(app['name'], 'Featured app'),
                                        maxLines: 2,
                                        overflow: TextOverflow.ellipsis,
                                        style: theme.textTheme.titleMedium
                                            ?.copyWith(fontWeight: FontWeight.w800),
                                      ),
                                      const SizedBox(height: 4),
                                      Text(
                                        _text(app['title'], 'App store'),
                                        maxLines: 1,
                                        overflow: TextOverflow.ellipsis,
                                        style: theme.textTheme.bodySmall
                                            ?.copyWith(color: colors.onSurfaceVariant),
                                      ),
                                    ],
                                  ),
                                ),
                              ],
                            ),
                            const SizedBox(height: 12),
                            Expanded(
                              child: Text(
                                _text(
                                  app['description'],
                                  'Tap to learn more about this featured app.',
                                ),
                                maxLines: 2,
                                overflow: TextOverflow.ellipsis,
                                style: theme.textTheme.bodySmall?.copyWith(height: 1.4),
                              ),
                            ),
                            Row(
                              children: [
                                if (rating != null) ...[
                                  RatingStars(rating: rating, size: 14),
                                  const SizedBox(width: 6),
                                  Text(
                                    rating.toStringAsFixed(1),
                                    style: theme.textTheme.labelMedium
                                        ?.copyWith(fontWeight: FontWeight.w800),
                                  ),
                                  if (reviews != null)
                                    Text(
                                      ' ($reviews)',
                                      style: theme.textTheme.labelSmall
                                          ?.copyWith(color: colors.onSurfaceVariant),
                                    ),
                                ] else ...[
                                  Icon(Icons.star_rounded, size: 17, color: colors.tertiary),
                                  const SizedBox(width: 3),
                                  Text(_text(app['rating'], 'New')),
                                ],
                                const Spacer(),
                                TextButton.icon(
                                  onPressed: widget.onOpenApp == null
                                    ? null
                                    : () => widget.onOpenApp!(app),
                                  icon: const Icon(Icons.arrow_forward_rounded),
                                  label: const Text('Details'),
                                ),
                              ],
                            ),
                          ],
                        ),
                      ),
                    ],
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

  Widget _mediaThumb(BuildContext context, String url, IconData fallback) {
    final colors = Theme.of(context).colorScheme;
    return ClipRRect(
      borderRadius: BorderRadius.circular(15),
      child: SizedBox(
        width: 58,
        height: 58,
        child: url.isEmpty
            ? ColoredBox(
                color: colors.primaryContainer,
                child: Icon(fallback, color: colors.onPrimaryContainer),
              )
            : CachedNetworkImage(
                imageUrl: url,
                fit: BoxFit.cover,
                errorWidget: (context, url, error) => ColoredBox(
                  color: colors.primaryContainer,
                  child: Icon(fallback, color: colors.onPrimaryContainer),
                ),
              ),
      ),
    );
  }
}

/// Slow rising sparkles + a corner glow behind each featured card.
void _drift(Canvas c, Size s, double t, Color color, int seed) {
  c.drawCircle(
    Offset(s.width * .95, s.height * .05),
    s.width * .55,
    Paint()
      ..shader = RadialGradient(
        colors: [color.withValues(alpha: .16), color.withValues(alpha: 0)],
      ).createShader(
        Rect.fromCircle(center: Offset(s.width * .95, s.height * .05), radius: s.width * .55),
      ),
  );
  for (var i = 0; i < 7; i++) {
    final h = (math.sin((i + seed * 7) * 12.9898) * 43758.5453).abs() % 1;
    final p = (t + h) % 1.0;
    final o = Offset(
      s.width * (.1 + .8 * ((h * 7.3) % 1)) + 6 * math.sin((t * 2 + h) * math.pi * 2),
      s.height * (1.05 - 1.1 * p),
    );
    final r = 2 + 2.5 * h;
    c.drawCircle(o, r, Paint()..color = color.withValues(alpha: math.sin(math.pi * p) * .35));
  }
}

/// Soft pulsing halo around the app icon.
class _GlowThumb extends StatelessWidget {
  const _GlowThumb({required this.child, required this.glow});

  final Widget child;
  final Color glow;

  @override
  Widget build(BuildContext context) => Loop(
    period: const Duration(seconds: 3),
    child: child,
    builder: (context, t, child) {
      final p = .5 + .5 * math.sin(t * math.pi * 2);
      return DecoratedBox(
        decoration: BoxDecoration(
          borderRadius: BorderRadius.circular(15),
          boxShadow: [
            BoxShadow(
              color: glow.withValues(alpha: .15 + .25 * p),
              blurRadius: 10 + 10 * p,
              spreadRadius: 1 + 2 * p,
            ),
          ],
        ),
        child: child,
      );
    },
  );
}
