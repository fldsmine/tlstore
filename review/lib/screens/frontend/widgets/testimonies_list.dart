import 'dart:math' as math;

import 'package:cached_network_image/cached_network_image.dart';
import 'package:flutter/material.dart';
import 'package:review/services/media_url.dart';

import 'anim/motion.dart';
import 'anim/section_heading.dart';
import 'auto_slide_view.dart';

class TestimoniesList extends StatefulWidget {
  final List<Map<String, dynamic>> testimonies;

  const TestimoniesList({super.key, required this.testimonies});

  @override
  State<TestimoniesList> createState() => _TestimoniesListState();
}

class _TestimoniesListState extends State<TestimoniesList> {
  int _testimonialPage = 0;
  final _testimonialController = PageController(viewportFraction: .91);

  @override
  void dispose() {
    _testimonialController.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    if (widget.testimonies.isEmpty) return const SizedBox.shrink();
    final theme = Theme.of(context);
    final colors = theme.colorScheme;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        SectionHeading(
          eyebrow: 'Member stories',
          title: 'What members say',
          trailing: Row(
            children: [
              IconButton.filledTonal(
                tooltip: 'Previous story',
                onPressed: _testimonialPage == 0
                    ? null
                    : () => _testimonialController.previousPage(
                        duration: const Duration(milliseconds: 250),
                        curve: Curves.easeOut,
                      ),
                icon: const Icon(Icons.chevron_left_rounded),
              ),
              const SizedBox(width: 4),
              IconButton.filledTonal(
                tooltip: 'Next story',
                onPressed: _testimonialPage >= widget.testimonies.length - 1
                    ? null
                    : () => _testimonialController.nextPage(
                        duration: const Duration(milliseconds: 250),
                        curve: Curves.easeOut,
                      ),
                icon: const Icon(Icons.chevron_right_rounded),
              ),
            ],
          ),
        ),
        AutoSlideView(
          controller: _testimonialController,
          onPageChanged: (index) => setState(() => _testimonialPage = index),
          height: 238,
          interval: const Duration(seconds: 6),
          padding: const EdgeInsets.fromLTRB(6, 2, 6, 8),
          itemCount: widget.testimonies.length,
          itemBuilder: (context, index) {
            final review = widget.testimonies[index];
            final avatar = _image(review['avatar']);
            final rating = ((review['rating'] as num?)?.toInt() ?? 5).clamp(0, 5).toInt();
            final active = index == _testimonialPage;
            return Card(
              margin: EdgeInsets.zero,
              clipBehavior: Clip.antiAlias,
              elevation: 0,
              color: colors.surfaceContainerLow,
              shape: RoundedRectangleBorder(
                borderRadius: BorderRadius.circular(24),
                side: BorderSide(color: colors.outlineVariant),
              ),
              child: Stack(
                children: [
                  Positioned(
                    right: 14,
                    top: 8,
                    child: Loop(
                      period: Duration(seconds: 5 + index % 3),
                      builder: (context, t, child) => Transform.translate(
                        offset: Offset(0, 4 * math.sin(t * math.pi * 2)),
                        child: Transform.rotate(angle: .08 * math.sin(t * math.pi * 2), child: child),
                      ),
                      child: Icon(
                        Icons.format_quote_rounded,
                        size: 64,
                        color: colors.primary.withValues(alpha: .16),
                      ),
                    ),
                  ),
                  Padding(
                    padding: const EdgeInsets.all(20),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        _PopStars(count: rating, active: active, color: colors.tertiary),
                        const SizedBox(height: 12),
                        Expanded(
                          child: Text(
                            '“${_text(review['content'], 'A great experience with TLStore.')}”',
                            maxLines: 5,
                            overflow: TextOverflow.ellipsis,
                            style: theme.textTheme.bodyLarge?.copyWith(
                              height: 1.45,
                              fontWeight: FontWeight.w500,
                            ),
                          ),
                        ),
                        Row(
                          children: [
                            _AvatarHalo(
                              active: active,
                              color: colors.primary,
                              child: CircleAvatar(
                                radius: 17,
                                backgroundColor: colors.primaryContainer,
                                foregroundImage: avatar.isEmpty ? null : CachedNetworkImageProvider(avatar),
                                child: avatar.isEmpty
                                    ? Icon(Icons.person_rounded, color: colors.onPrimaryContainer)
                                    : null,
                              ),
                            ),
                            const SizedBox(width: 10),
                            Expanded(
                              child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              mainAxisSize: MainAxisSize.min,
                              children: [
                                Text(
                                _text(review['name'], 'TLStore member'),
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                                style: theme.textTheme.titleSmall?.copyWith(
                                  fontWeight: FontWeight.w800,
                                ),
                                ),
                                Text(
                                _text(review['role'], 'Reviewer'),
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                                style: theme.textTheme.bodySmall?.copyWith(
                                  color: theme.colorScheme.onSurfaceVariant,
                                ),
                                ),
                              ],
                              ),
                            ),
                          ],
                        ),
                      ],
                    ),
                  ),
                ],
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

/// Stars pop in one after another each time their card becomes the active one.
class _PopStars extends StatelessWidget {
  const _PopStars({required this.count, required this.active, required this.color});

  final int count;
  final bool active;
  final Color color;

  @override
  Widget build(BuildContext context) {
    return TweenAnimationBuilder<double>(
      tween: Tween(begin: 0, end: active ? 1.0 : 0.0),
      duration: reduceMotionOf(context)
          ? Duration.zero
          : Duration(milliseconds: active ? 900 : 300),
      builder: (context, v, _) => Row(
        children: [
          for (var i = 0; i < count; i++)
            Builder(
              builder: (context) {
                final pop = segment(v, i / (count + 1) * .7, i / (count + 1) * .7 + .3, Curves.easeOutBack);
                return Opacity(
                  opacity: (.35 + .65 * pop).clamp(0.0, 1.0).toDouble(),
                  child: Transform.scale(
                    scale: .75 + .25 * pop,
                    child: Icon(Icons.star_rounded, size: 18, color: color),
                  ),
                );
              },
            ),
        ],
      ),
    );
  }
}

/// Soft ring that breathes around the active author's avatar.
class _AvatarHalo extends StatelessWidget {
  const _AvatarHalo({required this.child, required this.active, required this.color});

  final Widget child;
  final bool active;
  final Color color;

  @override
  Widget build(BuildContext context) => Loop(
    enabled: active,
    period: const Duration(seconds: 2),
    child: child,
    builder: (context, t, child) {
      final p = active ? .5 + .5 * math.sin(t * math.pi * 2) : 0.0;
      return Container(
        padding: const EdgeInsets.all(2),
        decoration: BoxDecoration(
          shape: BoxShape.circle,
          border: Border.all(color: color.withValues(alpha: .25 + .5 * p), width: 1.5),
        ),
        child: child,
      );
    },
  );
}
