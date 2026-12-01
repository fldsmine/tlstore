import 'dart:math' as math;

import 'package:cached_network_image/cached_network_image.dart';
import 'package:flutter/material.dart';
import 'package:review/services/media_url.dart';

import '../../../core/currency/money.dart';
import 'anim/illustrations.dart';
import 'anim/motion.dart';
import 'anim/section_heading.dart';

class Leaderboard extends StatelessWidget {
  final List<Map<String, dynamic>> leaders;

  const Leaderboard({super.key, required this.leaders});

  @override
  Widget build(BuildContext context) {
    if (leaders.isEmpty) return const SizedBox.shrink();
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final hasPodium = leaders.length >= 3;
    final remaining = hasPodium ? leaders.skip(3).take(4).toList() : leaders;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        SectionHeading(
          eyebrow: 'Community',
          title: 'Leaderboard',
          description: 'Meet the members completing the most tasks.',
          trailing: Container(
            padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
            decoration: BoxDecoration(
              color: colors.tertiaryContainer,
              borderRadius: BorderRadius.circular(999),
            ),
            child: Row(
              mainAxisSize: MainAxisSize.min,
              children: [
                Icon(Icons.emoji_events_rounded, size: 15, color: colors.tertiary),
                const SizedBox(width: 5),
                Text(
                  'Top members',
                  style: theme.textTheme.labelSmall?.copyWith(
                    color: colors.onTertiaryContainer,
                    fontWeight: FontWeight.w800,
                  ),
                ),
              ],
            ),
          ),
        ),
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 18),
          child: Container(
            padding: const EdgeInsets.fromLTRB(12, 16, 12, 12),
            decoration: BoxDecoration(
              color: colors.surfaceContainerLow,
              borderRadius: BorderRadius.circular(22),
              border: Border.all(color: colors.outlineVariant),
            ),
            child: InView(
              duration: const Duration(milliseconds: 2400),
              builder: (context, t) => Column(
                children: [
                  if (hasPodium) ...[
                    Stack(
                      children: [
                        const Positioned.fill(
                          child: IgnorePointer(
                            child: Art.fill(
                              paint: paintConfetti,
                              period: Duration(seconds: 7),
                            ),
                          ),
                        ),
                        Row(
                          crossAxisAlignment: CrossAxisAlignment.end,
                          children: [
                            Expanded(
                              child: _podiumItem(context, t, leaders[1],
                                  rank: 2, medal: const Color(0xFF9DA9B4), blockHeight: 48, begin: .12),
                            ),
                            const SizedBox(width: 8),
                            Expanded(
                              child: _podiumItem(context, t, leaders[0],
                                  rank: 1, medal: const Color(0xFFE9B949), blockHeight: 68, begin: .26),
                            ),
                            const SizedBox(width: 8),
                            Expanded(
                              child: _podiumItem(context, t, leaders[2],
                                  rank: 3, medal: const Color(0xFFCD8A52), blockHeight: 40, begin: 0),
                            ),
                          ],
                        ),
                      ],
                    ),
                    if (remaining.isNotEmpty) const SizedBox(height: 12),
                  ],
                  for (var index = 0; index < remaining.length; index++)
                    Rise(
                      t: t,
                      begin: .5 + index * .08,
                      end: .75 + index * .08,
                      dx: -26,
                      dy: 0,
                      child: _leaderRow(context, remaining[index], hasPodium ? index + 3 : index),
                    ),
                ],
              ),
            ),
          ),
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

  Widget _podiumItem(
    BuildContext context,
    double t,
    Map<String, dynamic> leader, {
    required int rank,
    required Color medal,
    required double blockHeight,
    required double begin,
  }) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final user = _asMap(leader['user']);
    final avatar = _image(user['avatar']);
    final name = _text(user['full_name'], _text(user['username'], 'Member'));
    final firstName = name.split(RegExp(r'\s+')).first;
    final score = _leaderScore(leader);

    // block grows first, then the member drops onto it, then the score counts
    final grow = segment(t, begin, begin + .4, Curves.elasticOut);
    final drop = segment(t, begin + .15, begin + .5, Curves.easeOutBack);
    final count = segment(t, begin + .2, begin + .65, Curves.easeOutCubic);
    final radius = rank == 1 ? 25.0 : 21.0;

    final avatarWidget = CircleAvatar(
      radius: radius,
      backgroundColor: medal.withValues(alpha: .2),
      foregroundImage: avatar.isEmpty ? null : CachedNetworkImageProvider(avatar),
      child: avatar.isEmpty
          ? Text(
              firstName.isEmpty ? '?' : firstName[0].toUpperCase(),
              style: TextStyle(color: colors.onSurface, fontWeight: FontWeight.w900),
            )
          : null,
    );

    return Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        if (rank == 1)
          Loop(
            period: const Duration(seconds: 2),
            builder: (context, lt, _) => Transform.translate(
              offset: Offset(0, -3 * math.sin(lt * math.pi * 2)),
              child: Transform.rotate(
                angle: .12 * math.sin(lt * math.pi * 2),
                child: Icon(Icons.workspace_premium_rounded, color: medal, size: 22),
              ),
            ),
          ),
        Opacity(
          opacity: segment(t, begin + .15, begin + .35),
          child: Transform.translate(
            offset: Offset(0, -26 * (1 - drop)),
            child: rank == 1
                ? Loop(
                    period: const Duration(seconds: 4),
                    child: avatarWidget,
                    builder: (context, lt, child) => Container(
                      padding: const EdgeInsets.all(3),
                      decoration: BoxDecoration(
                        shape: BoxShape.circle,
                        gradient: SweepGradient(
                          transform: GradientRotation(lt * math.pi * 2),
                          colors: [medal, kPink, kSky, medal],
                        ),
                      ),
                      child: child,
                    ),
                  )
                : avatarWidget,
          ),
        ),
        const SizedBox(height: 5),
        Text(
          firstName,
          maxLines: 1,
          overflow: TextOverflow.ellipsis,
          style: theme.textTheme.labelMedium?.copyWith(fontWeight: FontWeight.w800),
        ),
        Text(
          '${(score * count).round()} tasks',
          maxLines: 1,
          style: theme.textTheme.labelSmall?.copyWith(color: colors.onSurfaceVariant),
        ),
        const SizedBox(height: 8),
        Container(
          height: blockHeight * grow.clamp(0.0, 1.3),
          width: double.infinity,
          decoration: BoxDecoration(
            gradient: LinearGradient(
              begin: Alignment.topCenter,
              end: Alignment.bottomCenter,
              colors: [medal.withValues(alpha: .35), medal.withValues(alpha: .12)],
            ),
            borderRadius: const BorderRadius.vertical(top: Radius.circular(10)),
          ),
          alignment: Alignment.center,
          clipBehavior: Clip.hardEdge,
          child: Opacity(
            opacity: segment(t, begin + .3, begin + .5),
            child: Text(
              '#$rank',
              style: theme.textTheme.titleLarge?.copyWith(
                color: colors.onSurface,
                fontWeight: FontWeight.w900,
              ),
            ),
          ),
        ),
      ],
    );
  }

  Widget _leaderRow(BuildContext context, Map<String, dynamic> leader, int index) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final user = _asMap(leader['user']);
    final avatar = _image(user['avatar']);
    final name = _text(user['full_name'], _text(user['username'], 'Member'));
    final rank = int.tryParse(leader['rank']?.toString() ?? '') ?? index + 1;
    final reviews = int.tryParse(leader['total_review']?.toString() ?? '') ?? 0;
    final shares = int.tryParse(leader['total_share']?.toString() ?? '') ?? 0;
    final score = _leaderScore(leader);

    return HoverLift(
      lift: 2,
      child: Container(
        margin: const EdgeInsets.only(bottom: 7),
        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 9),
        decoration: BoxDecoration(
          color: colors.surfaceContainerHighest.withValues(alpha: .55),
          borderRadius: BorderRadius.circular(14),
          border: Border.all(color: colors.outlineVariant.withValues(alpha: .55)),
        ),
        child: Row(
          children: [
            SizedBox(
              width: 30,
              child: Text(
                '#$rank',
                style: theme.textTheme.labelLarge?.copyWith(
                  color: colors.primary,
                  fontWeight: FontWeight.w900,
                ),
              ),
            ),
            CircleAvatar(
              radius: 17,
              backgroundColor: colors.primaryContainer,
              foregroundImage: avatar.isEmpty ? null : CachedNetworkImageProvider(avatar),
              child: avatar.isEmpty
                  ? Icon(Icons.person_rounded, size: 18, color: colors.onPrimaryContainer)
                  : null,
            ),
            const SizedBox(width: 10),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    name,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: theme.textTheme.bodyMedium?.copyWith(fontWeight: FontWeight.w800),
                  ),
                  Text(
                    '$reviews reviews · $shares shares',
                    style: theme.textTheme.bodySmall?.copyWith(color: colors.onSurfaceVariant),
                  ),
                ],
              ),
            ),
            const SizedBox(width: 8),
            Text(
              '${formatGroupedNumber(score, 0)} tasks',
              style: theme.textTheme.labelMedium?.copyWith(
                color: colors.secondary,
                fontWeight: FontWeight.w900,
              ),
            ),
          ],
        ),
      ),
    );
  }

  int _leaderScore(Map<String, dynamic> leader) {
    final explicit = int.tryParse(leader['total_score']?.toString() ?? '');
    if (explicit != null) return explicit;
    final reviews = int.tryParse(leader['total_review']?.toString() ?? '') ?? 0;
    final shares = int.tryParse(leader['total_share']?.toString() ?? '') ?? 0;
    return reviews + shares;
  }

  Map<String, dynamic> _asMap(Object? value) => value is Map
      ? value.map((key, value) => MapEntry(key.toString(), value))
      : <String, dynamic>{};
}
