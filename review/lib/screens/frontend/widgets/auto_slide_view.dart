import 'dart:async';

import 'package:flutter/material.dart';

/// Auto-advancing PageView for landing-page content.
///
/// Cards ease in/out of focus as they pass the centre, autoplay pauses while
/// the user is touching, and an optional external [controller] lets sibling
/// buttons (prev/next arrows) drive the same pages.
class AutoSlideView extends StatefulWidget {
  const AutoSlideView({
    super.key,
    required this.itemCount,
    required this.itemBuilder,
    required this.height,
    required this.interval,
    this.viewportFraction = .88,
    this.padding = const EdgeInsets.symmetric(horizontal: 18),
    this.controller,
    this.onPageChanged,
  });

  final int itemCount;
  final IndexedWidgetBuilder itemBuilder;
  final double height;
  final Duration interval;
  final double viewportFraction;
  final EdgeInsetsGeometry padding;

  /// Optional. When supplied, its `viewportFraction` wins and the caller owns
  /// (and disposes) it.
  final PageController? controller;
  final ValueChanged<int>? onPageChanged;

  @override
  State<AutoSlideView> createState() => _AutoSlideViewState();
}

class _AutoSlideViewState extends State<AutoSlideView> {
  late final PageController _controller =
      widget.controller ?? PageController(viewportFraction: widget.viewportFraction);
  Timer? _timer;
  DateTime _pausedUntil = DateTime.fromMillisecondsSinceEpoch(0);
  int _page = 0;

  @override
  void initState() {
    super.initState();
    _startTimer();
  }

  @override
  void didUpdateWidget(covariant AutoSlideView oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.interval != widget.interval ||
        oldWidget.itemCount != widget.itemCount) {
      _timer?.cancel();
      if (_page >= widget.itemCount) _page = 0;
      _startTimer();
    }
  }

  void _startTimer() {
    if (widget.itemCount < 2) return;
    _timer = Timer.periodic(widget.interval, (_) {
      if (!mounted || !_controller.hasClients) return;
      if (DateTime.now().isBefore(_pausedUntil)) return;
      if (MediaQuery.maybeDisableAnimationsOf(context) ?? false) return;
      _controller.animateToPage(
        (_page + 1) % widget.itemCount,
        duration: const Duration(milliseconds: 600),
        curve: Curves.easeInOutCubic,
      );
    });
  }

  @override
  void dispose() {
    _timer?.cancel();
    if (widget.controller == null) _controller.dispose();
    super.dispose();
  }

  double _currentPage() {
    if (_controller.hasClients && _controller.position.haveDimensions) {
      return _controller.page ?? _page.toDouble();
    }
    return _page.toDouble();
  }

  @override
  Widget build(BuildContext context) {
    if (widget.itemCount == 0) return const SizedBox.shrink();
    final colors = Theme.of(context).colorScheme;

    return Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        SizedBox(
          height: widget.height,
          child: Listener(
            onPointerDown: (_) =>
                _pausedUntil = DateTime.now().add(widget.interval * 2),
            child: PageView.builder(
              controller: _controller,
              itemCount: widget.itemCount,
              onPageChanged: (value) {
                setState(() => _page = value);
                widget.onPageChanged?.call(value);
              },
              itemBuilder: (context, index) => AnimatedBuilder(
                animation: _controller,
                child: Padding(
                  padding: widget.padding,
                  child: widget.itemBuilder(context, index),
                ),
                builder: (context, child) {
                  final delta = (_currentPage() - index).abs().clamp(0.0, 1.0).toDouble();
                  return Transform.scale(
                    scale: 1 - delta * .07,
                    child: Opacity(opacity: 1 - delta * .4, child: child),
                  );
                },
              ),
            ),
          ),
        ),
        if (widget.itemCount > 1) ...[
          const SizedBox(height: 8),
          Row(
            mainAxisAlignment: MainAxisAlignment.center,
            children: List.generate(
              widget.itemCount,
              (index) => AnimatedContainer(
                duration: const Duration(milliseconds: 220),
                curve: Curves.easeOut,
                margin: const EdgeInsets.symmetric(horizontal: 3),
                width: index == _page ? 22 : 6,
                height: 6,
                decoration: BoxDecoration(
                  color: index == _page ? colors.primary : colors.outlineVariant,
                  borderRadius: BorderRadius.circular(99),
                ),
              ),
            ),
          ),
        ],
      ],
    );
  }
}
