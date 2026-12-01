import 'package:flutter/material.dart';

import 'anim/illustrations.dart';
import 'anim/motion.dart';
import 'anim/section_heading.dart';

class FaqSection extends StatelessWidget {
  final List<Map<String, dynamic>> faqs;

  const FaqSection({super.key, required this.faqs});

  @override
  Widget build(BuildContext context) {
    if (faqs.isEmpty) return const SizedBox.shrink();

    // Group FAQs by category.
    final Map<String, List<Map<String, dynamic>>> groupedFaqs = {};
    for (final faq in faqs) {
      final category = _text(faq['category'], 'General');
      groupedFaqs.putIfAbsent(category, () => []);
      groupedFaqs[category]!.add(faq);
    }
    final entries = groupedFaqs.entries.toList();

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        const SectionHeading(
          eyebrow: 'Helpful answers',
          title: 'Frequently asked questions',
          description: 'Select a category to browse its questions.',
          trailing: Art(
            paint: paintHelpBubbles,
            designSize: Size(90, 70),
            width: 78,
            period: Duration(seconds: 4),
          ),
        ),
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 18),
          child: InView(
            duration: const Duration(milliseconds: 1200),
            builder: (context, t) => Column(
              children: [
                for (var i = 0; i < entries.length; i++)
                  Rise(
                    t: t,
                    begin: i * .12,
                    end: i * .12 + .4,
                    child: _FaqCategory(
                      name: _label(entries[i].key),
                      icon: _categoryIcon(entries[i].key),
                      storageKey: entries[i].key,
                      items: entries[i].value,
                    ),
                  ),
              ],
            ),
          ),
        ),
        const SizedBox(height: 16),
      ],
    );
  }

  String _text(Object? value, String fallback) {
    final text = value?.toString().trim() ?? '';
    return text.isEmpty || text == 'null' ? fallback : text;
  }

  String _label(String value) {
    return value
        .split(RegExp(r'[_\-\s]+'))
        .where((part) => part.isNotEmpty)
        .map((part) => '${part[0].toUpperCase()}${part.substring(1)}')
        .join(' ');
  }

  IconData _categoryIcon(String category) {
    switch (category.toLowerCase()) {
      case 'general':
        return Icons.info_outline_rounded;
      case 'earnings':
        return Icons.monetization_on_outlined;
      case 'accounts':
        return Icons.person_outline_rounded;
      case 'wallets':
        return Icons.account_balance_wallet_outlined;
      default:
        return Icons.help_outline_rounded;
    }
  }
}

class _FaqCategory extends StatefulWidget {
  const _FaqCategory({
    required this.name,
    required this.icon,
    required this.storageKey,
    required this.items,
  });

  final String name;
  final IconData icon;
  final String storageKey;
  final List<Map<String, dynamic>> items;

  @override
  State<_FaqCategory> createState() => _FaqCategoryState();
}

class _FaqCategoryState extends State<_FaqCategory> {
  bool _open = false;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final items = widget.items;

    return Container(
      margin: const EdgeInsets.only(bottom: 12),
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(18),
        border: Border.all(color: _open ? colors.primary.withValues(alpha: .6) : colors.outlineVariant),
      ),
      child: Material(
        color: colors.surfaceContainerLow,
        borderRadius: BorderRadius.circular(18),
        clipBehavior: Clip.antiAlias,
        child: ExpansionTile(
          key: PageStorageKey('faq-category-${widget.storageKey}'),
          initiallyExpanded: false,
          onExpansionChanged: (v) => setState(() => _open = v),
          tilePadding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
          childrenPadding: const EdgeInsets.fromLTRB(12, 0, 12, 12),
          leading: AnimatedContainer(
            duration: const Duration(milliseconds: 260),
            curve: Curves.easeOutBack,
            width: 42,
            height: 42,
            transformAlignment: Alignment.center,
            transform: Matrix4.rotationZ(_open ? -.12 : 0),
            decoration: BoxDecoration(
              color: _open ? colors.primary : colors.primary.withValues(alpha: .15),
              borderRadius: BorderRadius.circular(_open ? 21 : 12),
            ),
            child: Icon(widget.icon, color: _open ? colors.onPrimary : colors.primary),
          ),
          title: Text(
            widget.name,
            style: theme.textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w800),
          ),
          subtitle: Text(
            '${items.length} ${items.length == 1 ? 'question' : 'questions'}',
            style: theme.textTheme.bodySmall?.copyWith(color: colors.onSurfaceVariant),
          ),
          // Questions appear when category is expanded.
          children: [
            for (var index = 0; index < items.length; index++)
              _FaqQuestion(item: items[index], index: index),
          ],
        ),
      ),
    );
  }
}

class _FaqQuestion extends StatefulWidget {
  const _FaqQuestion({required this.item, required this.index});

  final Map<String, dynamic> item;
  final int index;

  @override
  State<_FaqQuestion> createState() => _FaqQuestionState();
}

class _FaqQuestionState extends State<_FaqQuestion> {
  bool _open = false;

  String _text(Object? value, String fallback) {
    final text = value?.toString().trim() ?? '';
    return text.isEmpty || text == 'null' ? fallback : text;
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final item = widget.item;

    return TweenAnimationBuilder<double>(
      // Questions slide in one by one when their category opens.
      tween: Tween(begin: 0, end: 1),
      duration: reduceMotionOf(context)
          ? Duration.zero
          : Duration(milliseconds: 320 + widget.index * 70),
      curve: Curves.easeOutCubic,
      builder: (context, v, child) => Opacity(
        opacity: v,
        child: Transform.translate(offset: Offset(0, 14 * (1 - v)), child: child),
      ),
      child: Container(
        margin: const EdgeInsets.only(bottom: 8),
        decoration: BoxDecoration(
          borderRadius: BorderRadius.circular(12),
          border: Border.all(color: colors.outlineVariant),
        ),
        child: Material(
          color: colors.surface,
          borderRadius: BorderRadius.circular(12),
          clipBehavior: Clip.antiAlias,
          child: ExpansionTile(
            key: PageStorageKey('faq-question-${item['id'] ?? widget.index}'),
            onExpansionChanged: (v) => setState(() => _open = v),
            tilePadding: const EdgeInsets.symmetric(horizontal: 12, vertical: 4),
            childrenPadding: const EdgeInsets.fromLTRB(14, 0, 14, 14),
            leading: AnimatedSwitcher(
              duration: const Duration(milliseconds: 250),
              transitionBuilder: (child, anim) => ScaleTransition(
                scale: anim,
                child: RotationTransition(turns: Tween(begin: .85, end: 1.0).animate(anim), child: child),
              ),
              child: Icon(
                _open ? Icons.lightbulb_rounded : Icons.help_outline_rounded,
                key: ValueKey(_open),
                color: _open ? kGold : colors.primary,
                size: 21,
              ),
            ),
            title: Text(
              _text(item['question'], 'Frequently asked question'),
              style: theme.textTheme.titleSmall?.copyWith(fontWeight: FontWeight.w600, height: 1.35),
            ),
            children: [
              Align(
                alignment: Alignment.centerLeft,
                child: Text(
                  _text(item['answer'], ''),
                  style: theme.textTheme.bodyMedium?.copyWith(
                    color: colors.onSurfaceVariant,
                    height: 1.55,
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
