import 'package:flutter/material.dart';

import 'anim/illustrations.dart';
import 'anim/motion.dart';
import 'anim/section_heading.dart';

class VasServicesSection extends StatelessWidget {
  const VasServicesSection({
    super.key,
    required this.data,
  });

  final Map<String, dynamic> data;

  @override
  Widget build(BuildContext context) {
    final services = data['services'] is List
        ? (data['services'] as List)
            .whereType<Map>()
            .map((row) => row.map((key, value) => MapEntry(key.toString(), value)))
            .toList()
        : <Map<String, dynamic>>[];

    if (services.isEmpty) return const SizedBox.shrink();

    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final active = data['enabled'] == true;

    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 18),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          SectionHeading(
            eyebrow: 'Everyday services',
            title: 'Value added services',
            description: 'Take care of everyday payments and essential services in one place.',
            padding: const EdgeInsets.fromLTRB(2, 12, 2, 18),
            trailing: Container(
              padding: const EdgeInsets.symmetric(horizontal: 11, vertical: 8),
              decoration: BoxDecoration(
                color: colors.primaryContainer,
                borderRadius: BorderRadius.circular(14),
              ),
              child: Column(
                children: [
                  Text(
                    '${services.length}',
                    style: theme.textTheme.titleLarge?.copyWith(
                      color: colors.onPrimaryContainer,
                      fontWeight: FontWeight.w900,
                    ),
                  ),
                  Text(
                    'SERVICES',
                    style: theme.textTheme.labelSmall?.copyWith(
                      color: colors.onPrimaryContainer,
                      fontSize: 9,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                ],
              ),
            ),
          ),
          LayoutBuilder(
            builder: (context, constraints) {
              final columns = constraints.maxWidth >= 760 ? 3 : 2;
              const spacing = 12.0;
              final itemWidth =
                  (constraints.maxWidth - spacing * (columns - 1)) / columns;

              return InView(
                duration: const Duration(milliseconds: 1500),
                builder: (context, t) => Wrap(
                  spacing: spacing,
                  runSpacing: spacing,
                  children: [
                    for (var index = 0; index < services.length; index++)
                      SizedBox(
                        width: index == services.length - 1 && services.length.isOdd
                            ? constraints.maxWidth
                            : itemWidth,
                        child: Pop(
                          t: t,
                          begin: index * .1,
                          end: index * .1 + .45,
                          child: _ServiceCard(
                            service: services[index],
                            isAvailable: active && services[index]['available'] == true,
                            expanded: index == services.length - 1 && services.length.isOdd,
                          ),
                        ),
                      ),
                  ],
                ),
              );
            },
          ),
          const SizedBox(height: 20),
        ],
      ),
    );
  }
}

class _ServiceCard extends StatelessWidget {
  const _ServiceCard({
    required this.service,
    required this.isAvailable,
    this.expanded = false,
  });

  final Map<String, dynamic> service;
  final bool isAvailable;
  final bool expanded;

  /// Maps the API `icon` key to an illustration kind and its accent colour.
  (String, Color) get _scene => switch (service['icon']?.toString()) {
    'phone_android' => ('airtime', kViolet),
    'wifi' => ('data', kSky),
    'tv' => ('tv', kPink),
    'bolt' => ('electricity', kGold),
    'school' => ('education', kMint),
    _ => ('default', kViolet),
  };

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final title = service['label']?.toString() ?? 'Service';
    final description = service['description']?.toString() ?? '';
    final statusColor = isAvailable ? colors.tertiary : colors.onSurfaceVariant;
    final (kind, accent) = _scene;

    final art = _ArtPanel(
      kind: kind,
      accent: accent,
      animate: isAvailable,
      width: expanded ? 124 : null,
    );

    return HoverLift(
      child: Container(
        constraints: BoxConstraints(minHeight: expanded ? 120 : 158),
        padding: const EdgeInsets.all(12),
        decoration: BoxDecoration(
          color: colors.surfaceContainerLow,
          borderRadius: BorderRadius.circular(20),
          border: Border.all(color: colors.outlineVariant.withValues(alpha: .8)),
        ),
        child: expanded
            ? Row(
                children: [
                  art,
                  const SizedBox(width: 14),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      mainAxisAlignment: MainAxisAlignment.center,
                      children: [
                        Text(
                          title,
                          style: theme.textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w900),
                        ),
                        const SizedBox(height: 4),
                        Text(
                          description,
                          maxLines: 2,
                          overflow: TextOverflow.ellipsis,
                          style: theme.textTheme.bodySmall?.copyWith(
                            color: colors.onSurfaceVariant,
                            height: 1.4,
                          ),
                        ),
                        const SizedBox(height: 8),
                        _status(context, statusColor),
                      ],
                    ),
                  ),
                ],
              )
            : Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  art,
                  const SizedBox(height: 12),
                  Padding(
                    padding: const EdgeInsets.symmetric(horizontal: 3),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Row(
                          children: [
                            Expanded(
                              child: Text(
                                title,
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                                style: theme.textTheme.titleMedium?.copyWith(
                                  fontWeight: FontWeight.w900,
                                ),
                              ),
                            ),
                          ],
                        ),
                        const SizedBox(height: 5),
                        Text(
                          description,
                          maxLines: 2,
                          overflow: TextOverflow.ellipsis,
                          style: theme.textTheme.bodySmall?.copyWith(
                            color: colors.onSurfaceVariant,
                            height: 1.4,
                          ),
                        ),
                        const SizedBox(height: 10),
                        _status(context, statusColor),
                      ],
                    ),
                  ),
                ],
              ),
      ),
    );
  }

  Widget _status(BuildContext context, Color statusColor) {
    final theme = Theme.of(context);
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 5),
      decoration: BoxDecoration(
        color: statusColor.withValues(alpha: .10),
        borderRadius: BorderRadius.circular(30),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Icon(
            isAvailable ? Icons.check_circle_rounded : Icons.schedule_rounded,
            size: 12,
            color: statusColor,
          ),
          const SizedBox(width: 4),
          Text(
            isAvailable ? 'Available' : 'Coming soon',
            style: theme.textTheme.labelSmall?.copyWith(
              color: statusColor,
              fontWeight: FontWeight.w800,
            ),
          ),
        ],
      ),
    );
  }
}

/// Tinted stage holding one service scene. Unavailable services stay still
/// and muted, so motion itself signals "live".
class _ArtPanel extends StatelessWidget {
  const _ArtPanel({
    required this.kind,
    required this.accent,
    required this.animate,
    this.width,
  });

  final String kind;
  final Color accent;
  final bool animate;
  final double? width;

  @override
  Widget build(BuildContext context) {
    return Opacity(
      opacity: animate ? 1 : .55,
      child: Container(
        width: width ?? double.infinity,
        height: 88,
        decoration: BoxDecoration(
          borderRadius: BorderRadius.circular(14),
          gradient: LinearGradient(
            begin: Alignment.topLeft,
            end: Alignment.bottomRight,
            colors: [accent.withValues(alpha: .24), accent.withValues(alpha: .06)],
          ),
        ),
        alignment: Alignment.center,
        child: Art(
          designSize: const Size(100, 72),
          height: 74,
          enabled: animate,
          period: const Duration(seconds: 4),
          paint: (c, s, t) => paintService(c, s, t, kind, accent),
        ),
      ),
    );
  }
}
