import 'dart:math' as math;

import 'package:flutter/material.dart';
import 'package:url_launcher/url_launcher.dart';

import '../core/currency/money.dart';
import '../core/utils/helper.dart';
import '../services/auth_api.dart';
import 'questionnaire_screen.dart';
import 'topup_screen.dart';

class SubscriptionsScreen extends StatefulWidget {
  const SubscriptionsScreen({
    super.key,
    required this.api,
    required this.token,
    this.user,
  });

  final AuthApi api;
  final String token;
  final Map<String, dynamic>? user;

  @override
  State<SubscriptionsScreen> createState() => _SubscriptionsScreenState();
}

class _SubscriptionsScreenState extends State<SubscriptionsScreen> {
  Map<String, dynamic> _user = const {};
  List<Map<String, dynamic>> _plans = const [];
  List<Map<String, dynamic>> _groups = const [];
  String? _selectedGroupKey;
  Map<String, dynamic>? _activeMarketplace;
  List<Map<String, dynamic>> _activeMarketplaces = const [];
  String? _error;
  bool _loading = true;
  int? _purchasing;

  @override
  void initState() {
    super.initState();
    _user = widget.user ?? const {};
    _applySnapshot(_user);
    _load();
  }

  void _applySnapshot(Map<String, dynamic> user) {
    _user = user;
    final context = _map(user['subscription_context']);
    final catalog = _map(context['catalog']);
    _groups = _rows(catalog['subscription_groups']);
    _plans = _groups
        .expand((group) {
          final groupKey = group['group_key']?.toString();
          return _rows(group['plans']).map((plan) {
            final item = Map<String, dynamic>.from(plan);
            item['group_key'] = groupKey;
            item['group_color_tag'] = group['color_tag'];
            return item;
          });
        })
        .toList(growable: false);
    _activeMarketplace = _mapOrNull(context['active_marketplace']);
    _activeMarketplaces = _rows(context['active_marketplaces']);
    if (_activeMarketplaces.isEmpty && _activeMarketplace != null) {
      _activeMarketplaces = [_activeMarketplace!];
    }
  }

  Map<String, dynamic>? get _selectedGroup {
    for (final group in _groups) {
      if (group['group_key']?.toString() == _selectedGroupKey) return group;
    }
    return null;
  }

  Map<String, dynamic>? _groupForKey(String? groupKey) {
    for (final group in _groups) {
      if (group['group_key']?.toString() == groupKey) return group;
    }
    return null;
  }

  String _groupName(Object? groupKey) {
    final key = groupKey?.toString();
    for (final group in _groups) {
      if (group['group_key']?.toString() == key) {
        final name = group['name']?.toString().trim();
        if (name != null && name.isNotEmpty) return name;
      }
    }
    return key?.replaceAll('_', ' ').toUpperCase() ?? 'PACKAGE';
  }

  /// Cheapest open package of a group, shown as "From …" on the group card.
  String? _startingPrice(Map<String, dynamic> group) {
    final preferred = widget.api.preferredCurrency;
    Map<String, dynamic>? best;
    var bestValue = double.infinity;
    for (final plan in _rows(group['plans'])) {
      if (_planStatus(plan) == _PlanStatus.soldOut) continue;
      final currency = plan['currency']?.toString().toUpperCase() ?? 'USD';
      final digits = _asInt(
        plan['currency_minor_units'],
        fallback: 2,
      ).clamp(0, 4);
      final discount = _asDouble(plan['discount']).clamp(0, 100);
      final major =
          _asInt(plan['price_minor']) /
          math.pow(10, digits) *
          (100 - discount) /
          100;
      final converted = currency == preferred.toUpperCase()
          ? major
          : widget.api.convertMajor(major, currency, preferred);
      if (converted == null) continue;
      if (converted < bestValue) {
        bestValue = converted;
        best = plan;
      }
    }
    if (best == null) return null;
    final currency = best['currency']?.toString() ?? 'USD';
    final digits = _asInt(
      best['currency_minor_units'],
      fallback: 2,
    ).clamp(0, 4);
    final discount = _asDouble(best['discount']).clamp(0, 100);
    final payable = (_asInt(best['price_minor']) * (100 - discount) / 100)
        .round();
    return moneyConverted(
      widget.api,
      payable,
      currency,
      digits,
      preferred,
      isMinor: true,
    );
  }

  String _subscriptionName(Map<String, dynamic> subscription) {
    final plan = _planForSubscription(subscription);
    return plan['name']?.toString() ??
        subscription['plan_name']?.toString() ??
        'Active package';
  }

  String? _subscriptionGroupKey(Map<String, dynamic> subscription) =>
      subscription['group_key']?.toString() ??
      _planForSubscription(subscription)['group_key']?.toString();

  Map<String, dynamic> _planForSubscription(
    Map<String, dynamic>? subscription,
  ) {
    final planId = _asInt(subscription?['subscription_plan_id']);
    for (final plan in _plans) {
      if (_asInt(plan['id']) == planId) return plan;
    }
    return const {};
  }

  Future<void> _load() async {
    final hasCachedData = _plans.isNotEmpty || _activeMarketplace != null;
    if (!hasCachedData && mounted) setState(() => _loading = true);
    setState(() => _error = null);
    try {
      await widget.api.loadExchangeRates(widget.token);
      final fresh = await widget.api.refreshUser(widget.token);

      if (!mounted) return;
      setState(() {
        _applySnapshot(fresh);
        _loading = false;
      });
    } on AuthException catch (error) {
      if (!mounted) return;
      setState(() {
        _error = _plans.isNotEmpty || _activeMarketplace != null
            ? null
            : error.message;
        _loading = false;
      });
    }
  }

  bool _isActivePlan(Map<String, dynamic> plan) => _activeMarketplaces.any(
    (subscription) =>
        _asInt(subscription['subscription_plan_id']) == _asInt(plan['id']),
  );

  Map<String, dynamic>? _subscriptionForPlan(Map<String, dynamic> plan) {
    for (final subscription in _activeMarketplaces) {
      if (_asInt(subscription['subscription_plan_id']) == _asInt(plan['id'])) {
        return subscription;
      }
    }
    return null;
  }

  Map<String, dynamic>? _subscriptionForGroup(String? groupKey) {
    if (groupKey == null) return null;
    for (final subscription in _activeMarketplaces) {
      final subscriptionGroup =
          subscription['group_key']?.toString() ??
          _planForSubscription(subscription)['group_key']?.toString();
      if (subscriptionGroup == groupKey) return subscription;
    }
    return null;
  }

  bool _isDowngrade(
    Map<String, dynamic> selectedPlan,
    Map<String, dynamic> activeSubscription,
  ) {
    final currentPlan = _planForSubscription(activeSubscription);
    if (currentPlan.isEmpty) return false;
    final selectedGroup = selectedPlan['group_key']?.toString();
    final selectedTier = _groupATier(selectedPlan);
    final currentTier = _groupATier(currentPlan);
    if (selectedGroup == 'group_a' &&
        selectedTier != null &&
        currentTier != null) {
      return selectedTier < currentTier;
    }

    final selectedCurrency =
        selectedPlan['currency']?.toString().toUpperCase() ?? 'USD';
    final currentCurrency =
        currentPlan['currency']?.toString().toUpperCase() ?? 'USD';
    final comparisonCurrency = selectedCurrency == currentCurrency
        ? selectedCurrency
        : 'USD';
    final selectedMonthly = _monthlyPackagePrice(
      selectedPlan,
      comparisonCurrency,
    );
    final currentMonthly = _monthlyPackagePrice(
      currentPlan,
      comparisonCurrency,
    );
    if (selectedMonthly == null || currentMonthly == null) return false;
    return selectedMonthly < currentMonthly - 0.005;
  }

  int? _groupATier(Map<String, dynamic> plan) {
    final key =
        plan['tier_key']?.toString().toLowerCase() ??
        plan['name']?.toString().toLowerCase();
    return switch (key) {
      'lite' => 0,
      'premium' => 1,
      'gold' => 2,
      _ => null,
    };
  }

  double? _monthlyPackagePrice(
    Map<String, dynamic> plan,
    String targetCurrency,
  ) {
    final currency = plan['currency']?.toString().toUpperCase() ?? 'USD';
    final digits = _asInt(
      plan['currency_minor_units'],
      fallback: currencyPrecision(currency),
    );
    final discount = _asDouble(plan['discount']).clamp(0, 100);
    final amount =
        _asInt(plan['price_minor']) /
        math.pow(10, digits) *
        (100 - discount) /
        100;
    final inTarget = currency == targetCurrency
        ? amount
        : widget.api.convertMajor(amount, currency, targetCurrency);
    if (inTarget == null) return null;

    final count = math.max(1, _asInt(plan['duration_count'], fallback: 1));
    final months = switch (plan['billing_interval']?.toString().toLowerCase()) {
      'weekly' => count / 4.345,
      'quarterly' => count * 3,
      'yearly' || 'annual' => count * 12,
      _ => count.toDouble(),
    };
    return inTarget / months;
  }

  bool _questionnaireComplete(String? groupKey) {
    if (groupKey != 'group_b' && groupKey != 'group_c') return true;
    final questionnaire = _map(_user['subscription_questionnaire']);
    final completed = questionnaire['completed_groups'];
    return completed is List &&
        completed.any((value) => value.toString() == groupKey);
  }

  Future<bool> _showQuestionnaire(String groupKey) async {
    // Presented as a dialog over the plans list (parent page blurred) instead
    // of pushing a separate page.
    final result = await showQuestionnaireDialog(
      context,
      api: widget.api,
      token: widget.token,
      groupKey: groupKey,
      user: _user,
    );
    if (!mounted || result != true) return false;
    final refreshed = await widget.api.refreshUser(widget.token);
    if (!mounted) return false;
    setState(() => _applySnapshot(refreshed));
    return _questionnaireComplete(groupKey);
  }

  Future<void> _ensureQuestionnaire(String? groupKey) async {
    if (groupKey != null &&
        (groupKey == 'group_b' || groupKey == 'group_c') &&
        !_questionnaireComplete(groupKey)) {
      await _showQuestionnaire(groupKey);
    }
  }

  /// A sold-out package is still readable, so the message explains the state
  /// and points the member at the packages that are open.
  Future<void> _showSoldOutPlanDialog(Map<String, dynamic> plan) {
    final name = plan['name']?.toString().trim();
    return showDialog<void>(
      context: context,
      builder: (dialogContext) {
        final colors = Theme.of(dialogContext).colorScheme;
        return AlertDialog(
          icon: Icon(Icons.error_outline_rounded, color: colors.error),
          title: const Text('Package sold out'),
          content: Text(
            '${name == null || name.isEmpty ? 'This package' : name} is sold out '
            'right now and cannot be purchased. Please try another package — the '
            'other packages below are open.',
          ),
          actions: [
            FilledButton(
              onPressed: () => Navigator.of(dialogContext).pop(),
              child: const Text('Try another package'),
            ),
          ],
        );
      },
    );
  }

  Future<void> _openPurchase(Map<String, dynamic> plan) async {
    if (_isActivePlan(plan)) {
      final activeSubscription = _subscriptionForPlan(plan)!;
      final groupKey = plan['group_key']?.toString();
      if (!_questionnaireComplete(groupKey)) {
        await _ensureQuestionnaire(groupKey);
      } else {
        _showActiveDetails(activeSubscription);
      }
      return;
    }

    // Only a sold-out package is refused: a `limited` one still sells, it is
    // just flagged on the card.
    if (_planStatus(plan) == _PlanStatus.soldOut) {
      await _showSoldOutPlanDialog(plan);
      return;
    }

    final groupKey = plan['group_key']?.toString();
    final currentInGroup = _subscriptionForGroup(groupKey);
    final switching = currentInGroup != null;
    if (currentInGroup != null && _isDowngrade(plan, currentInGroup)) {
      final currentPlan = _planForSubscription(currentInGroup);
      await showDialog<void>(
        context: context,
        builder: (dialogContext) => AlertDialog(
          icon: Icon(
            Icons.trending_down_rounded,
            color: Theme.of(dialogContext).colorScheme.error,
          ),
          title: const Text('Package downgrade unavailable'),
          content: Text(
            'You are currently on ${currentPlan['name'] ?? 'a higher package'}. '
            'You can switch to a package at the same or a higher level, but you cannot downgrade while this package is active.',
          ),
          actions: [
            FilledButton(
              onPressed: () => Navigator.of(dialogContext).pop(),
              child: const Text('Got it'),
            ),
          ],
        ),
      );
      return;
    }
    if (switching) {
      final currentPlan = _planForSubscription(currentInGroup);
      final confirmed = await showDialog<bool>(
        context: context,
        builder: (dialogContext) {
          final colors = Theme.of(dialogContext).colorScheme;
          final oldName =
              currentPlan['name']?.toString() ?? 'your current package';
          final newName = plan['name']?.toString() ?? 'this package';
          return AlertDialog(
            icon: Icon(Icons.swap_horiz_rounded, color: colors.primary),
            title: const Text('Switch package?'),
            content: Text(
              'You are currently active on $oldName in this package group. '
              'Do you want to switch to $newName?',
            ),
            actions: [
              TextButton(
                onPressed: () => Navigator.of(dialogContext).pop(false),
                child: const Text('Keep current'),
              ),
              FilledButton(
                onPressed: () => Navigator.of(dialogContext).pop(true),
                child: const Text('Switch package'),
              ),
            ],
          );
        },
      );
      if (confirmed != true || !mounted) return;
    }

    setState(() => _purchasing = _asInt(plan['id']));
    try {
      final result = await showPlanPurchaseSheet(
        context: context,
        api: widget.api,
        token: widget.token,
        user: _user,
        plan: plan,
      );
      if (!mounted) return;
      if (result == 'topup') {
        await Navigator.of(context).push(
          MaterialPageRoute<void>(
            builder: (_) => TopUpScreen(api: widget.api, token: widget.token),
          ),
        );
        await _load();
      }
      if (result == 'paid') {
        await _load();
        if (!_isActivePlan(plan)) return;
        if (groupKey == 'group_a') {
          await _showJoinedPackage(
            plan,
            switching: switching,
            currentInGroup: currentInGroup,
          );
        }
        if (groupKey != null) await _ensureQuestionnaire(groupKey);
      }
    } finally {
      if (mounted) setState(() => _purchasing = null);
    }
  }

  Future<void> _showJoinedPackage(
    Map<String, dynamic> plan, {
    required bool switching,
    Map<String, dynamic>? currentInGroup,
  }) async {
    if (!mounted) return;
    final currentPlan = currentInGroup == null
        ? const <String, dynamic>{}
        : _planForSubscription(currentInGroup);
    final newName = plan['name']?.toString() ?? 'your package';
    final oldName = currentPlan['name']?.toString() ?? 'your previous package';
    await showDialog<void>(
      context: context,
      barrierDismissible: false,
      builder: (dialogContext) {
        final colors = Theme.of(dialogContext).colorScheme;
        return AlertDialog(
          title: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              _CelebrationRibbon(
                color: colors.primary,
                accentColor: colors.tertiary,
              ),
              const SizedBox(height: 8),
              Text(switching ? 'Package switched!' : 'Congratulations!'),
            ],
          ),
          content: Text(
            switching
                ? 'You have successfully switched from $oldName to $newName.'
                : 'You have successfully joined the $newName package.',
            textAlign: TextAlign.center,
          ),
          actions: [
            FilledButton(
              onPressed: () => Navigator.of(dialogContext).pop(),
              child: const Text('Continue'),
            ),
          ],
        );
      },
    );
  }

  void _showActiveDetails(Map<String, dynamic> subscription) {
    final plan = _planForSubscription(subscription);
    final groupKey = _subscriptionGroupKey(subscription);
    final dailyAdEarnings = _dailyAdEarningsLabel(
      plan,
      widget.api,
      widget.api.preferredCurrency,
    );
    final features = [..._planFeatures(plan, widget.api), ?dailyAdEarnings];
    final needsSetup = !_questionnaireComplete(groupKey);
    final name = _subscriptionName(subscription);
    final groupName = groupDisplayLabel(groupKey);
    showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (sheetContext) {
        final theme = Theme.of(sheetContext);
        final colors = theme.colorScheme;
        final accent = _groupAccent(
          colors,
          groupKey,
          _groupForKey(groupKey)?['color_tag'],
        );
        final daysLeft = _daysUntil(_parseDate(subscription['ends_at']));
        final expiring = daysLeft <= 7;
        return SafeArea(
          child: Padding(
            padding: const EdgeInsets.fromLTRB(22, 4, 22, 26),
            child: SingleChildScrollView(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisSize: MainAxisSize.min,
                children: [
                  _Reveal(
                    child: Row(
                      children: [
                        _IconBadge(
                          icon: plan.isEmpty
                              ? _groupIcon(groupKey)
                              : _tierIcon(plan),
                          color: accent,
                          size: 54,
                        ),
                        const SizedBox(width: 14),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(
                                name,
                                style: theme.textTheme.headlineSmall?.copyWith(
                                  fontWeight: FontWeight.w900,
                                  letterSpacing: -.4,
                                ),
                              ),
                              const SizedBox(height: 2),
                              Text(
                                groupName,
                                style: theme.textTheme.bodyMedium?.copyWith(
                                  color: colors.onSurfaceVariant,
                                ),
                              ),
                            ],
                          ),
                        ),
                        _StatusPill(
                          label: needsSetup ? 'Setup needed' : 'Active',
                          color: needsSetup ? _Brand.amber : accent,
                          icon: needsSetup
                              ? Icons.pending_actions_rounded
                              : Icons.verified_rounded,
                        ),
                      ],
                    ),
                  ),
                  const SizedBox(height: 18),
                  /*_Reveal(
                    index: 1,
                    child: Container(
                      padding: const EdgeInsets.all(16),
                      decoration: BoxDecoration(
                        color: colors.surfaceContainerLow,
                        borderRadius: BorderRadius.circular(20),
                        border: Border.all(color: colors.outlineVariant),
                      ),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Row(
                            children: [
                              Expanded(
                                child: _LabeledValue(
                                  label: 'Started',
                                  value: _formatDate(subscription['starts_at']),
                                ),
                              ),
                              Expanded(
                                child: _LabeledValue(
                                  label: 'Ends',
                                  value: _formatDate(subscription['ends_at']),
                                ),
                              ),
                            ],
                          ),
                          const SizedBox(height: 14),
                          _ProgressBar(
                            value: _remainingFraction(
                              subscription['starts_at'],
                              subscription['ends_at'],
                            ),
                            color: expiring ? _Brand.amber : accent,
                            trackColor: colors.surfaceContainerHighest,
                          ),
                          const SizedBox(height: 8),
                          Text(
                            daysLeft == 0
                                ? 'Ends today'
                                : '$daysLeft ${daysLeft == 1 ? 'day' : 'days'} left',
                            style: theme.textTheme.labelLarge?.copyWith(
                              color: expiring
                                  ? _Brand.amber
                                  : colors.onSurfaceVariant,
                              fontWeight: FontWeight.w700,
                            ),
                          ),
                        ],
                      ),
                    ),
                  ),*/
                  if (features.isNotEmpty) ...[
                    const SizedBox(height: 22),
                    Text(
                      'WHAT’S INCLUDED',
                      style: theme.textTheme.labelSmall?.copyWith(
                        color: colors.onSurfaceVariant,
                        fontWeight: FontWeight.w900,
                        letterSpacing: 1,
                      ),
                    ),
                    const SizedBox(height: 12),
                    for (var i = 0; i < features.length; i++)
                      _Reveal(
                        index: i + 2,
                        child: _PlanFeature(text: features[i], active: true),
                      ),
                  ],
                  if (needsSetup) ...[
                    const SizedBox(height: 12),
                    SizedBox(
                      width: double.infinity,
                      child: FilledButton.icon(
                        onPressed: () {
                          Navigator.of(sheetContext).pop();
                          _ensureQuestionnaire(groupKey);
                        },
                        icon: const Icon(Icons.fact_check_rounded),
                        label: const Text('Complete package setup'),
                      ),
                    ),
                  ],
                ],
              ),
            ),
          ),
        );
      },
    );
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final selectedGroup = _selectedGroup;
    final groupPlans = _plans
        .where((plan) => plan['group_key']?.toString() == _selectedGroupKey)
        .toList(growable: false);

    DateTime? nextEnd;
    for (final subscription in _activeMarketplaces) {
      final end = _parseDate(subscription['ends_at']);
      if (end != null && (nextEnd == null || end.isBefore(nextEnd))) {
        nextEnd = end;
      }
    }

    final gateways =
        _plans
            .expand((plan) => _rows(plan['checkout_options']))
            .map((option) => option['gateway']?.toString())
            .whereType<String>()
            .toSet()
            .toList()
          ..sort();

    final countLabel = _selectedGroupKey == null
        ? '${_groups.length} ${_groups.length == 1 ? 'group' : 'groups'}'
        : '${groupPlans.length} ${groupPlans.length == 1 ? 'package' : 'packages'}';

    return PopScope(
      canPop: _selectedGroupKey == null,
      onPopInvokedWithResult: (didPop, _) {
        if (!didPop) setState(() => _selectedGroupKey = null);
      },
      child: Scaffold(
        backgroundColor: colors.surface,
        appBar: AppBar(
          backgroundColor: colors.surface,
          scrolledUnderElevation: 0,
          leading: _selectedGroupKey == null
              ? null
              : IconButton(
                  tooltip: 'All package groups',
                  onPressed: () => setState(() => _selectedGroupKey = null),
                  icon: const Icon(Icons.arrow_back_rounded),
                ),
          title: AnimatedSwitcher(
            duration: const Duration(milliseconds: 250),
            layoutBuilder: (current, previous) => Stack(
              alignment: Alignment.centerLeft,
              children: [...previous, ?current],
            ),
            transitionBuilder: (child, animation) => FadeTransition(
              opacity: animation,
              child: SlideTransition(
                position: Tween<Offset>(
                  begin: const Offset(.08, 0),
                  end: Offset.zero,
                ).animate(animation),
                child: child,
              ),
            ),
            child: Text(
              selectedGroup?['name']?.toString() ?? 'Subscriptions',
              key: ValueKey<String>(
                selectedGroup?['group_key']?.toString() ?? 'root',
              ),
              style: const TextStyle(fontWeight: FontWeight.w800),
            ),
          ),
          centerTitle: false,
          elevation: 0,
          actions: [
            IconButton(
              tooltip: 'Refresh subscriptions',
              onPressed: _loading ? null : _load,
              icon: const Icon(Icons.refresh_rounded),
            ),
            const SizedBox(width: 6),
          ],
        ),
        body: _loading && _plans.isEmpty
            ? const _SubscriptionsSkeleton()
            : _error != null
            ? _ErrorState(message: _error!, onRetry: _load)
            : RefreshIndicator(
                onRefresh: _load,
                child: ListView(
                  physics: const AlwaysScrollableScrollPhysics(),
                  padding: const EdgeInsets.fromLTRB(18, 8, 18, 32),
                  children: [
                    _Reveal(
                      child: _SubscriptionHero(
                        activeCount: _activeMarketplaces.length,
                        nextEnd: nextEnd,
                        chips: [
                          for (final subscription in _activeMarketplaces)
                            _HeroChipData(
                              label: _subscriptionName(subscription),
                              icon: _groupIcon(
                                _subscriptionGroupKey(subscription),
                              ),
                              onTap: () => _showActiveDetails(subscription),
                            ),
                        ],
                      ),
                    ),
                    const SizedBox(height: 24),
                    if (_activeMarketplaces.isNotEmpty) ...[
                      _Reveal(
                        index: 1,
                        child: Text(
                          'Your active packages',
                          style: theme.textTheme.titleMedium?.copyWith(
                            fontWeight: FontWeight.w800,
                          ),
                        ),
                      ),
                      const SizedBox(height: 10),
                      for (var i = 0; i < _activeMarketplaces.length; i++)
                        Padding(
                          padding: const EdgeInsets.only(bottom: 10),
                          child: _Reveal(
                            index: i + 2,
                            child: Builder(
                              builder: (context) {
                                final subscription = _activeMarketplaces[i];
                                final groupKey = _subscriptionGroupKey(
                                  subscription,
                                );
                                return _ActiveTile(
                                  name: _subscriptionName(subscription),
                                  groupName: groupDisplayLabel(groupKey),
                                  icon: _groupIcon(groupKey),
                                  accent: _groupAccent(
                                    colors,
                                    groupKey,
                                    _groupForKey(groupKey)?['color_tag'],
                                  ),
                                  daysLeft: _daysUntil(
                                    _parseDate(subscription['ends_at']),
                                  ),
                                  progress: _remainingFraction(
                                    subscription['starts_at'],
                                    subscription['ends_at'],
                                  ),
                                  endsLabel: _formatDate(
                                    subscription['ends_at'],
                                  ),
                                  needsSetup: !_questionnaireComplete(groupKey),
                                  onTap: () => _showActiveDetails(subscription),
                                );
                              },
                            ),
                          ),
                        ),
                      const SizedBox(height: 14),
                    ],
                    Row(
                      crossAxisAlignment: CrossAxisAlignment.end,
                      children: [
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(
                                _selectedGroupKey == null
                                    ? 'CHOOSE A PACKAGE GROUP'
                                    : 'CHOOSE YOUR PLAN',
                                style: theme.textTheme.labelSmall?.copyWith(
                                  color: colors.primary,
                                  fontWeight: FontWeight.w800,
                                  letterSpacing: 1.3,
                                ),
                              ),
                              const SizedBox(height: 5),
                              Text(
                                _selectedGroupKey == null
                                    ? 'Subscription groups'
                                    : 'Available packages',
                                style: theme.textTheme.headlineSmall?.copyWith(
                                  fontWeight: FontWeight.w900,
                                  letterSpacing: -.5,
                                ),
                              ),
                            ],
                          ),
                        ),
                        if (_plans.isNotEmpty)
                          AnimatedSwitcher(
                            duration: const Duration(milliseconds: 250),
                            child: Container(
                              key: ValueKey<String>(countLabel),
                              padding: const EdgeInsets.symmetric(
                                horizontal: 11,
                                vertical: 6,
                              ),
                              decoration: BoxDecoration(
                                color: colors.surfaceContainerHighest,
                                borderRadius: BorderRadius.circular(30),
                              ),
                              child: Text(
                                countLabel,
                                style: theme.textTheme.labelMedium?.copyWith(
                                  color: colors.onSurfaceVariant,
                                  fontWeight: FontWeight.w700,
                                ),
                              ),
                            ),
                          ),
                      ],
                    ),
                    const SizedBox(height: 7),
                    AnimatedSwitcher(
                      duration: const Duration(milliseconds: 220),
                      child: Text(
                        _selectedGroupKey == null
                            ? 'Choose a group to see its subscription packages.'
                            : 'Choose a package. Joining another package switches your current package.',
                        key: ValueKey<bool>(_selectedGroupKey == null),
                        style: theme.textTheme.bodyMedium?.copyWith(
                          color: colors.onSurfaceVariant,
                          height: 1.4,
                        ),
                      ),
                    ),
                    const SizedBox(height: 16),
                    AnimatedSwitcher(
                      duration: const Duration(milliseconds: 320),
                      switchInCurve: Curves.easeOutCubic,
                      switchOutCurve: Curves.easeInCubic,
                      layoutBuilder: (current, previous) => Stack(
                        alignment: Alignment.topCenter,
                        children: [...previous, ?current],
                      ),
                      transitionBuilder: (child, animation) => FadeTransition(
                        opacity: animation,
                        child: SlideTransition(
                          position: Tween<Offset>(
                            begin: const Offset(0, .04),
                            end: Offset.zero,
                          ).animate(animation),
                          child: child,
                        ),
                      ),
                      child: KeyedSubtree(
                        key: ValueKey<String>(_selectedGroupKey ?? 'groups'),
                        child: Column(
                          children: [
                            if (_plans.isEmpty)
                              const _EmptyState()
                            else if (_selectedGroupKey == null)
                              for (var i = 0; i < _groups.length; i++)
                                Padding(
                                  padding: const EdgeInsets.only(bottom: 12),
                                  child: _Reveal(
                                    index: i,
                                    child: _GroupCard(
                                      group: _groups[i],
                                      planCount: _rows(
                                        _groups[i]['plans'],
                                      ).length,
                                      icon: _groupIcon(
                                        _groups[i]['group_key']?.toString(),
                                      ),
                                      accent: _groupAccent(
                                        colors,
                                        _groups[i]['group_key']?.toString(),
                                        _groups[i]['color_tag'],
                                      ),
                                      startingPrice: _startingPrice(_groups[i]),
                                      activeName: () {
                                        final subscription =
                                            _subscriptionForGroup(
                                              _groups[i]['group_key']
                                                  ?.toString(),
                                            );
                                        return subscription == null
                                            ? null
                                            : _subscriptionName(subscription);
                                      }(),
                                      needsSetup:
                                          _subscriptionForGroup(
                                                _groups[i]['group_key']
                                                    ?.toString(),
                                              ) !=
                                              null &&
                                          !_questionnaireComplete(
                                            _groups[i]['group_key']?.toString(),
                                          ),
                                      onTap: () => setState(
                                        () => _selectedGroupKey =
                                            _groups[i]['group_key']
                                                ?.toString(),
                                      ),
                                    ),
                                  ),
                                )
                            else
                              for (var i = 0; i < groupPlans.length; i++)
                                Padding(
                                  padding: const EdgeInsets.only(bottom: 14),
                                  child: _Reveal(
                                    index: i,
                                    child: _PlanCard(
                                      api: widget.api,
                                      preferredCurrency:
                                          widget.api.preferredCurrency,
                                      plan: groupPlans[i],
                                      active: _isActivePlan(groupPlans[i]),
                                      purchasing:
                                          _purchasing ==
                                          _asInt(groupPlans[i]['id']),
                                      onTap: () => _openPurchase(groupPlans[i]),
                                    ),
                                  ),
                                ),
                          ],
                        ),
                      ),
                    ),
                    const SizedBox(height: 14),
                    _Reveal(index: 3, child: _SecureNote(gateways: gateways)),
                  ],
                ),
              ),
      ),
    );
  }
}

class _CelebrationRibbon extends StatelessWidget {
  const _CelebrationRibbon({required this.color, required this.accentColor});

  final Color color;
  final Color accentColor;

  @override
  Widget build(BuildContext context) => SizedBox(
    width: 132,
    height: 68,
    child: Stack(
      alignment: Alignment.center,
      children: [
        CircleAvatar(
          radius: 25,
          backgroundColor: Theme.of(context).colorScheme.primaryContainer,
          child: Icon(Icons.celebration_rounded, color: color, size: 29),
        ),
        Positioned(
          left: 8,
          top: 17,
          child: _RibbonStrip(color: accentColor, start: -.75, end: -.25),
        ),
        Positioned(
          right: 8,
          top: 17,
          child: _RibbonStrip(color: color, start: .75, end: .25),
        ),
        Positioned(
          left: 27,
          bottom: 4,
          child: _RibbonStrip(color: color, start: .65, end: .15, width: 18),
        ),
        Positioned(
          right: 27,
          bottom: 4,
          child: _RibbonStrip(
            color: accentColor,
            start: -.65,
            end: -.15,
            width: 18,
          ),
        ),
      ],
    ),
  );
}

class _RibbonStrip extends StatelessWidget {
  const _RibbonStrip({
    required this.color,
    required this.start,
    required this.end,
    this.width = 28,
  });

  final Color color;
  final double start;
  final double end;
  final double width;

  @override
  Widget build(BuildContext context) => TweenAnimationBuilder<double>(
    tween: Tween(begin: start, end: end),
    duration: const Duration(milliseconds: 700),
    curve: Curves.elasticOut,
    builder: (context, angle, child) =>
        Transform.rotate(angle: angle, child: child),
    child: Container(
      width: width,
      height: 7,
      decoration: BoxDecoration(
        color: color,
        borderRadius: BorderRadius.circular(20),
        boxShadow: [
          BoxShadow(
            color: color.withValues(alpha: .22),
            blurRadius: 7,
            offset: const Offset(0, 2),
          ),
        ],
      ),
    ),
  );
}

class _PlanCard extends StatefulWidget {
  const _PlanCard({
    required this.api,
    required this.preferredCurrency,
    required this.plan,
    required this.active,
    required this.purchasing,
    required this.onTap,
  });

  final AuthApi api;
  final String preferredCurrency;
  final Map<String, dynamic> plan;
  final bool active;
  final bool purchasing;
  final VoidCallback onTap;

  @override
  State<_PlanCard> createState() => _PlanCardState();
}

class _PlanCardState extends State<_PlanCard> {
  static const int _collapsedFeatures = 3;
  bool _expanded = false;
  bool _pressed = false;

  void _setPressed(bool value) {
    if (_pressed != value) setState(() => _pressed = value);
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final api = widget.api;
    final preferredCurrency = widget.preferredCurrency;
    final plan = widget.plan;
    final active = widget.active;
    final purchasing = widget.purchasing;
    final currency = plan['currency']?.toString() ?? 'USD';
    final digits = _asInt(
      plan['currency_minor_units'],
      fallback: 2,
    ).clamp(0, 4);
    final original = _asInt(plan['price_minor']);
    final discount = _asDouble(plan['discount']).clamp(0, 100);
    final payable = (original * (100 - discount) / 100).round();
    final bonus = _asDouble(plan['bonus']);
    final special = _asInt(plan['is_special']) == 1;
    final status = _planStatus(plan);
    // An active package keeps its "current package" treatment even when the
    // admin marks it sold out: the member is already on it, and can still open
    // the details. `limited` never blocks anything.
    final soldOut = status == _PlanStatus.soldOut && !active;
    final limited = status == _PlanStatus.limited;
    final highlights = _planHighlights(plan, api, preferredCurrency);
    final apiFeatures = _planFeatures(
      plan,
      api,
      exclude: highlights.isEmpty ? const {} : _highlightFeatureKeys,
    );
    final features = apiFeatures.isNotEmpty
        ? apiFeatures
        : _fallbackFeatures(plan, api, preferredCurrency);
    final hiddenCount = math.max(0, features.length - _collapsedFeatures);
    final visibleFeatures = _expanded
        ? features
        : features.take(_collapsedFeatures).toList();
    final name = plan['name']?.toString() ?? 'Plan';
    final count = math.max(1, _asInt(plan['duration_count'], fallback: 1));
    final monthly =
        (plan['billing_interval']?.toString().toLowerCase() ?? 'monthly') ==
        'monthly';
    final monthlyEquivalent = count > 1 && monthly
        ? moneyConverted(
            api,
            (payable / count).round(),
            currency,
            digits,
            preferredCurrency,
            isMinor: true,
          )
        : null;
    final accentForeground =
        ThemeData.estimateBrightnessForColor(colors.secondary) ==
            Brightness.dark
        ? Colors.white
        : Colors.black87;
    final accent = active ? colors.secondary : colors.primary;

    return AnimatedContainer(
      duration: const Duration(milliseconds: 250),
      decoration: BoxDecoration(
        color: active
            ? colors.secondaryContainer.withValues(alpha: .48)
            : soldOut
            ? colors.surfaceContainerHighest.withValues(alpha: .55)
            : colors.surface,
        borderRadius: BorderRadius.circular(24),
        border: Border.all(
          color: active
              ? colors.secondary
              : soldOut
              ? colors.outline
              : special
              ? colors.tertiary
              : colors.outlineVariant,
          width: active || special ? 1.6 : 1,
        ),
        boxShadow: [
          BoxShadow(
            color: (special && !soldOut ? colors.tertiary : colors.shadow)
                .withValues(alpha: special && !soldOut ? .12 : .05),
            blurRadius: 22,
            offset: const Offset(0, 9),
          ),
        ],
      ),
      child: ClipRRect(
        borderRadius: BorderRadius.circular(23),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            if (active || special)
              Container(
                width: double.infinity,
                padding: const EdgeInsets.symmetric(
                  horizontal: 18,
                  vertical: 8,
                ),
                color: active ? colors.secondary : colors.tertiaryContainer,
                child: Row(
                  children: [
                    Icon(
                      active
                          ? Icons.verified_rounded
                          : Icons.auto_awesome_rounded,
                      size: 15,
                      color: active
                          ? accentForeground
                          : colors.onTertiaryContainer,
                    ),
                    const SizedBox(width: 7),
                    Text(
                      active ? 'CURRENT PACKAGE' : 'RECOMMENDED',
                      style: theme.textTheme.labelSmall?.copyWith(
                        color: active
                            ? accentForeground
                            : colors.onTertiaryContainer,
                        fontWeight: FontWeight.w900,
                        letterSpacing: 1.1,
                      ),
                    ),
                  ],
                ),
              ),
            if (soldOut)
              // Danger icon plus the label tag, so the state reads at a glance
              // even before the "Sold out" button below.
              Container(
                width: double.infinity,
                padding: const EdgeInsets.symmetric(
                  horizontal: 18,
                  vertical: 8,
                ),
                color: colors.errorContainer,
                child: Row(
                  children: [
                    Icon(
                      Icons.error_outline_rounded,
                      size: 15,
                      color: colors.onErrorContainer,
                    ),
                    const SizedBox(width: 8),
                    Container(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 8,
                        vertical: 2,
                      ),
                      decoration: BoxDecoration(
                        color: colors.error,
                        borderRadius: BorderRadius.circular(999),
                      ),
                      child: Text(
                        'SOLD OUT',
                        style: theme.textTheme.labelSmall?.copyWith(
                          color: colors.onError,
                          fontWeight: FontWeight.w900,
                          letterSpacing: 1,
                        ),
                      ),
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      child: Text(
                        'Not available for purchase',
                        overflow: TextOverflow.ellipsis,
                        style: theme.textTheme.labelSmall?.copyWith(
                          color: colors.onErrorContainer,
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                    ),
                  ],
                ),
              ),
            Padding(
              padding: const EdgeInsets.fromLTRB(20, 20, 20, 20),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      _IconBadge(
                        icon: _tierIcon(plan),
                        color: soldOut ? colors.outline : accent,
                        size: 50,
                      ),
                      const SizedBox(width: 13),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              name,
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                              style: theme.textTheme.titleLarge?.copyWith(
                                fontWeight: FontWeight.w900,
                                letterSpacing: -.3,
                              ),
                            ),
                            const SizedBox(height: 3),
                            Text(
                              plan['hints']?.toString() ?? 'Gives you access to $name',
                              style: theme.textTheme.bodySmall?.copyWith(
                                color: colors.onSurfaceVariant,
                              ),
                            ),
                          ],
                        ),
                      ),
                      if (limited || discount > 0)
                        Padding(
                          padding: const EdgeInsets.only(left: 8),
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.end,
                            children: [
                              // Warning sign pinned to the top-right of the
                              // card: the package is running short but still
                              // sells.
                              if (limited) const _LimitedBadge(),
                              if (limited && discount > 0)
                                const SizedBox(height: 6),
                              if (discount > 0)
                                Container(
                                  padding: const EdgeInsets.symmetric(
                                    horizontal: 10,
                                    vertical: 6,
                                  ),
                                  decoration: BoxDecoration(
                                    color: colors.secondaryContainer,
                                    borderRadius: BorderRadius.circular(30),
                                  ),
                                  child: Text(
                                    '${discount.toStringAsFixed(0)}% OFF',
                                    style: theme.textTheme.labelSmall?.copyWith(
                                      color: colors.onSecondaryContainer,
                                      fontWeight: FontWeight.w900,
                                    ),
                                  ),
                                ),
                            ],
                          ),
                        ),
                    ],
                  ),
                  const SizedBox(height: 18),
                  Row(
                    crossAxisAlignment: CrossAxisAlignment.end,
                    children: [
                      Flexible(
                        child: FittedBox(
                          fit: BoxFit.scaleDown,
                          alignment: Alignment.centerLeft,
                          child: Text(
                            moneyConverted(
                              api,
                              payable,
                              currency,
                              digits,
                              preferredCurrency,
                              isMinor: true,
                            ),
                            style: theme.textTheme.headlineMedium?.copyWith(
                              color: soldOut
                                  ? colors.onSurfaceVariant
                                  : colors.primary,
                              fontWeight: FontWeight.w900,
                              letterSpacing: -1,
                            ),
                          ),
                        ),
                      ),
                      /*const SizedBox(width: 7),
                      Padding(
                        padding: const EdgeInsets.only(bottom: 5),
                        child: Text(
                          _priceSuffix(plan),
                          style: theme.textTheme.bodySmall?.copyWith(
                            color: colors.onSurfaceVariant,
                          ),
                        ),
                      ),*/
                    ],
                  ),
                  if (discount > 0 || monthlyEquivalent != null)
                    Padding(
                      padding: const EdgeInsets.only(top: 3),
                      child: Wrap(
                        spacing: 10,
                        children: [
                          if (discount > 0)
                            Text(
                              'Regular price ${moneyConverted(api, original, currency, digits, preferredCurrency, isMinor: true)}',
                              style: theme.textTheme.bodySmall?.copyWith(
                                color: colors.onSurfaceVariant,
                                decoration: TextDecoration.lineThrough,
                              ),
                            ),
                          /*if (monthlyEquivalent != null)
                            Text(
                              '≈ $monthlyEquivalent / month',
                              style: theme.textTheme.bodySmall?.copyWith(
                                color: colors.onSurfaceVariant,
                                fontWeight: FontWeight.w700,
                              ),
                            ),*/
                        ],
                      ),
                    ),
                  if (highlights.isNotEmpty) ...[
                    const SizedBox(height: 16),
                    Row(
                      children: [
                        for (var i = 0; i < highlights.length; i++) ...[
                          if (i > 0) const SizedBox(width: 8),
                          Expanded(
                            child: _HighlightTile(
                              item: highlights[i],
                              accent: soldOut ? colors.outline : accent,
                            ),
                          ),
                        ],
                      ],
                    ),
                  ],
                  if (bonus > 0 && plan['bonus_active'] != false) ...[
                    const SizedBox(height: 14),
                    Container(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 12,
                        vertical: 10,
                      ),
                      decoration: BoxDecoration(
                        color: colors.tertiaryContainer.withValues(alpha: .55),
                        borderRadius: BorderRadius.circular(14),
                      ),
                      child: Row(
                        children: [
                          Icon(
                            Icons.card_giftcard_rounded,
                            size: 18,
                            color: colors.onTertiaryContainer,
                          ),
                          const SizedBox(width: 9),
                          Expanded(
                            child: Text(
                              'Includes ${moneyConverted(api, bonus, currency, digits, preferredCurrency, isMinor: false)} welcome bonus',
                              style: theme.textTheme.bodySmall?.copyWith(
                                color: colors.onTertiaryContainer,
                                fontWeight: FontWeight.w700,
                              ),
                            ),
                          ),
                        ],
                      ),
                    ),
                  ],
                  const SizedBox(height: 16),
                  Divider(color: colors.outlineVariant, height: 1),
                  const SizedBox(height: 14),
                  Text(
                    'WHAT’S INCLUDED',
                    style: theme.textTheme.labelSmall?.copyWith(
                      color: colors.onSurfaceVariant,
                      fontWeight: FontWeight.w900,
                      letterSpacing: 1,
                    ),
                  ),
                  const SizedBox(height: 12),
                  AnimatedSize(
                    duration: const Duration(milliseconds: 280),
                    curve: Curves.easeOutCubic,
                    alignment: Alignment.topCenter,
                    child: Column(
                      children: [
                        for (final feature in visibleFeatures)
                          _PlanFeature(text: feature, active: active),
                      ],
                    ),
                  ),
                  if (hiddenCount > 0)
                    Align(
                      alignment: Alignment.centerLeft,
                      child: TextButton.icon(
                        onPressed: () => setState(() => _expanded = !_expanded),
                        style: TextButton.styleFrom(
                          padding: const EdgeInsets.symmetric(horizontal: 4),
                          visualDensity: VisualDensity.compact,
                        ),
                        icon: AnimatedRotation(
                          turns: _expanded ? .5 : 0,
                          duration: const Duration(milliseconds: 250),
                          child: const Icon(Icons.expand_more_rounded),
                        ),
                        label: Text(
                          _expanded ? 'Show less' : 'Show $hiddenCount more',
                        ),
                      ),
                    ),
                  const SizedBox(height: 14),

                  Listener(
                    onPointerDown: (_) => _setPressed(true),
                    onPointerUp: (_) => _setPressed(false),
                    onPointerCancel: (_) => _setPressed(false),
                    child: SizedBox(
                      width: double.infinity,
                      height: 58,
                      child: Stack(
                        children: [
                          // Dark bottom layer creates the 3D effect
                          Positioned(
                            top: 8,
                            left: 0,
                            right: 0,
                            bottom: 0,
                            child: DecoratedBox(
                              decoration: BoxDecoration(
                                color: active
                                    ? _Brand.goldDeep
                                    : soldOut
                                    ? colors.outlineVariant
                                    : _Brand.redDeep,
                                borderRadius: BorderRadius.circular(23),
                              ),
                            ),
                          ),

                          // Main button face, pressed down into the base
                          AnimatedPositioned(
                            duration: const Duration(milliseconds: 90),
                            curve: Curves.easeOut,
                            top: _pressed ? 5 : 0,
                            left: 0,
                            right: 0,
                            bottom: _pressed ? 3 : 8,
                            child: FilledButton(
                              onPressed: purchasing ? null : widget.onTap,
                              style: FilledButton.styleFrom(
                                backgroundColor: active
                                    ? _Brand.gold
                                    : soldOut
                                    ? colors.surfaceContainerHighest
                                    : _Brand.red,
                                foregroundColor: soldOut
                                    ? colors.onSurfaceVariant
                                    : active
                                    ? Colors.black87
                                    : Colors.white,
                                disabledBackgroundColor: active
                                    ? _Brand.gold
                                    : _Brand.red,
                                disabledForegroundColor: Colors.white70,
                                elevation: 0,
                                padding: EdgeInsets.zero,
                                shape: RoundedRectangleBorder(
                                  borderRadius: BorderRadius.circular(23),
                                ),
                              ),
                              child: AnimatedSwitcher(
                                duration: const Duration(milliseconds: 200),
                                child: purchasing
                                    ? const SizedBox(
                                        key: ValueKey('busy'),
                                        width: 20,
                                        height: 20,
                                        child: CircularProgressIndicator(
                                          strokeWidth: 2,
                                          color: Colors.white,
                                        ),
                                      )
                                    : Row(
                                        key: const ValueKey('label'),
                                        mainAxisAlignment:
                                            MainAxisAlignment.center,
                                        children: [
                                          Text(
                                            soldOut
                                                ? 'Sold out'
                                                : active
                                                ? 'View current package'
                                                : 'Join package',
                                            style: const TextStyle(
                                              fontSize: 18,
                                              fontWeight: FontWeight.w600,
                                            ),
                                          ),
                                          const SizedBox(width: 8),
                                          Icon(
                                            soldOut
                                                ? Icons.error_outline_rounded
                                                : Icons.arrow_forward_rounded,
                                            size: 20,
                                          ),
                                        ],
                                      ),
                              ),
                            ),
                          ),
                        ],
                      ),
                    ),
                  ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// One headline number of a package (daily earnings, tasks per day, …).
class _Highlight {
  const _Highlight(this.icon, this.label, this.value);

  final IconData icon;
  final String label;
  final String value;
}

class _HighlightTile extends StatelessWidget {
  const _HighlightTile({required this.item, required this.accent});

  final _Highlight item;
  final Color accent;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 11, vertical: 12),
      decoration: BoxDecoration(
        color: accent.withValues(alpha: .08),
        borderRadius: BorderRadius.circular(16),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Icon(item.icon, size: 18, color: accent),
          const SizedBox(height: 8),
          FittedBox(
            fit: BoxFit.scaleDown,
            alignment: Alignment.centerLeft,
            child: Text(
              item.value,
              style: theme.textTheme.titleSmall?.copyWith(
                fontWeight: FontWeight.w900,
              ),
            ),
          ),
          const SizedBox(height: 2),
          Text(
            item.label,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: theme.textTheme.labelSmall?.copyWith(
              color: theme.colorScheme.onSurfaceVariant,
            ),
          ),
        ],
      ),
    );
  }
}

/// Warning sign shown at the top-right of a limited package card.
///
/// `limited` keeps the package on sale, so this only announces the state: the
/// buy button stays untouched. The icon pulses softly to draw the eye.
class _LimitedBadge extends StatefulWidget {
  const _LimitedBadge();

  @override
  State<_LimitedBadge> createState() => _LimitedBadgeState();
}

class _LimitedBadgeState extends State<_LimitedBadge>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 1100),
  )..repeat(reverse: true);

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Semantics(
      label: 'Limited package',
      child: Tooltip(
        message: 'Limited availability — this package may run out soon',
        child: Container(
          padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 5),
          decoration: BoxDecoration(
            color: _Brand.amberWash,
            borderRadius: BorderRadius.circular(999),
            border: Border.all(color: _Brand.amberLine),
            boxShadow: [
              BoxShadow(
                color: Colors.black.withValues(alpha: .06),
                blurRadius: 8,
                offset: const Offset(0, 3),
              ),
            ],
          ),
          child: Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              ScaleTransition(
                scale: Tween<double>(begin: .88, end: 1.18).animate(
                  CurvedAnimation(
                    parent: _controller,
                    curve: Curves.easeInOut,
                  ),
                ),
                child: const Icon(
                  Icons.warning_amber_rounded,
                  size: 14,
                  color: _Brand.amber,
                ),
              ),
              const SizedBox(width: 5),
              const Text(
                'Limited',
                style: TextStyle(
                  fontSize: 10,
                  fontWeight: FontWeight.w900,
                  letterSpacing: .8,
                  color: _Brand.amber,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _GroupCard extends StatelessWidget {
  const _GroupCard({
    required this.group,
    required this.planCount,
    required this.icon,
    required this.accent,
    required this.startingPrice,
    required this.activeName,
    required this.needsSetup,
    required this.onTap,
  });

  final Map<String, dynamic> group;
  final int planCount;
  final IconData icon;
  final Color accent;
  final String? startingPrice;
  final String? activeName;
  final bool needsSetup;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final joined = activeName != null;
    return _PressScale(
      child: Material(
        color: colors.surfaceContainerLow,
        clipBehavior: Clip.antiAlias,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(24),
          side: BorderSide(
            color: joined ? accent.withValues(alpha: .55) : colors.outlineVariant,
            width: joined ? 1.5 : 1,
          ),
        ),
        child: InkWell(
          onTap: onTap,
          child: Stack(
            children: [
              Positioned(
                right: -18,
                top: -14,
                child: Icon(
                  icon,
                  size: 124,
                  color: accent.withValues(alpha: .07),
                ),
              ),
              Padding(
                padding: const EdgeInsets.fromLTRB(18, 18, 18, 16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      children: [
                        _IconBadge(icon: icon, color: accent, size: 52),
                        const Spacer(),
                        Wrap(
                          spacing: 6,
                          runSpacing: 6,
                          alignment: WrapAlignment.end,
                          children: [
                            if (joined)
                              _StatusPill(
                                label: needsSetup ? 'Setup needed' : 'Joined',
                                color: needsSetup ? _Brand.amber : accent,
                                icon: needsSetup
                                    ? Icons.pending_actions_rounded
                                    : Icons.verified_rounded,
                              ),
                            Container(
                              padding: const EdgeInsets.symmetric(
                                horizontal: 10,
                                vertical: 6,
                              ),
                              decoration: BoxDecoration(
                                color: colors.secondaryContainer,
                                borderRadius: BorderRadius.circular(30),
                              ),
                              child: Text(
                                '$planCount ${planCount == 1 ? 'package' : 'packages'}',
                                style: theme.textTheme.labelSmall?.copyWith(
                                  color: colors.onSecondaryContainer,
                                  fontWeight: FontWeight.w800,
                                ),
                              ),
                            ),
                          ],
                        ),
                      ],
                    ),
                    const SizedBox(height: 14),
                    Text(
                      groupDisplayLabel(group['group_key']?.toString()),
                      style: theme.textTheme.titleLarge?.copyWith(
                        fontWeight: FontWeight.w900,
                        letterSpacing: -.3,
                      ),
                    ),
                    const SizedBox(height: 4),
                    Text(
                      '${group['description'] ?? ''}',
                      maxLines: 2,
                      overflow: TextOverflow.ellipsis,
                      style: theme.textTheme.bodySmall?.copyWith(
                        color: colors.onSurfaceVariant,
                        height: 1.4,
                      ),
                    ),
                    const SizedBox(height: 10),
                    Row(
                      children: [
                      if (joined) ...[
                        Icon(Icons.check_circle_rounded, size: 16, color: accent),
                        const SizedBox(width: 6),
                        Text(
                          'You are on $activeName',
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: theme.textTheme.bodySmall?.copyWith(
                          color: accent,
                          fontWeight: FontWeight.w800,
                          ),
                        ),
                        const SizedBox(width: 6),
                      ],
                      Flexible(
                        child: Text(
                        'With ${group['hints'] ?? ''}',
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: theme.textTheme.bodySmall?.copyWith(
                          color: accent,
                          fontWeight: FontWeight.w800,
                        ),
                        ),
                      ),
                      ],
                    ),
                    const SizedBox(height: 14),
                    Row(
                      crossAxisAlignment: CrossAxisAlignment.end,
                      children: [
                        if (startingPrice != null)
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(
                                  'FROM',
                                  style: theme.textTheme.labelSmall?.copyWith(
                                    color: colors.onSurfaceVariant,
                                    fontWeight: FontWeight.w800,
                                    letterSpacing: 1,
                                  ),
                                ),
                                FittedBox(
                                  fit: BoxFit.scaleDown,
                                  alignment: Alignment.centerLeft,
                                  child: Text(
                                    startingPrice!,
                                    style: theme.textTheme.titleLarge?.copyWith(
                                      color: accent,
                                      fontWeight: FontWeight.w900,
                                      letterSpacing: -.4,
                                    ),
                                  ),
                                ),
                              ],
                            ),
                          )
                        else
                          const Spacer(),
                        const SizedBox(width: 12),
                        FilledButton.tonalIcon(
                          // The app theme gives buttons an infinite minimum
                          // width; inside a Row that must be overridden.
                          style: FilledButton.styleFrom(
                            minimumSize: const Size(0, 46),
                            padding: const EdgeInsets.symmetric(horizontal: 18),
                          ),
                          onPressed: onTap,
                          icon: const Icon(Icons.arrow_forward_rounded, size: 18),
                          iconAlignment: IconAlignment.end,
                          label: const Text('View packages'),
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
  }
}

class _PlanFeature extends StatelessWidget {
  const _PlanFeature({required this.text, this.active = false});
  final String text;
  final bool active;

  @override
  Widget build(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    final accent = active ? colors.secondary : _Brand.red;
    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Container(
            width: 20,
            height: 20,
            margin: const EdgeInsets.only(top: 1),
            decoration: BoxDecoration(
              color: accent.withValues(alpha: .13),
              shape: BoxShape.circle,
            ),
            child: Icon(Icons.check_circle_rounded, size: 18, color: accent),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Text(
              text,
              style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                height: 1.3,
              ),
            ),
          ),
        ],
      ),
    );
  }
}

/// A subscription the member is currently on, with a draining time bar.
class _ActiveTile extends StatelessWidget {
  const _ActiveTile({
    required this.name,
    required this.groupName,
    required this.icon,
    required this.accent,
    required this.daysLeft,
    required this.progress,
    required this.endsLabel,
    required this.needsSetup,
    required this.onTap,
  });

  final String name;
  final String groupName;
  final IconData icon;
  final Color accent;
  final int daysLeft;
  final double progress;
  final String endsLabel;
  final bool needsSetup;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final expiring = daysLeft <= 7;
    final barColor = expiring ? _Brand.amber : accent;
    return _PressScale(
      child: Material(
        color: colors.surfaceContainerLow,
        clipBehavior: Clip.antiAlias,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(22),
          side: BorderSide(color: colors.outlineVariant),
        ),
        child: InkWell(
          onTap: onTap,
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(
              children: [
                Row(
                  children: [
                    _IconBadge(icon: icon, color: accent, size: 46),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            name,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: theme.textTheme.titleMedium?.copyWith(
                              fontWeight: FontWeight.w800,
                            ),
                          ),
                          const SizedBox(height: 2),
                          Text(
                            groupName,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: theme.textTheme.bodySmall?.copyWith(
                              color: colors.onSurfaceVariant,
                            ),
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(width: 8),
                    _StatusPill(
                      label: needsSetup
                          ? 'Setup needed'
                          : expiring
                          ? 'Ending soon'
                          : 'Active',
                      color: needsSetup || expiring ? _Brand.amber : accent,
                    ),
                    const SizedBox(width: 2),
                    Icon(
                      Icons.chevron_right_rounded,
                      color: colors.onSurfaceVariant,
                    ),
                  ],
                ),
                //const SizedBox(height: 14),
                /*_ProgressBar(
                  value: progress,
                  color: barColor,
                  trackColor: colors.surfaceContainerHighest,
                ),*/
                /*const SizedBox(height: 8),
                Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    Text(
                      daysLeft == 0
                          ? 'Ends today'
                          : '$daysLeft ${daysLeft == 1 ? 'day' : 'days'} left',
                      style: theme.textTheme.labelMedium?.copyWith(
                        color: expiring ? _Brand.amber : colors.onSurface,
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                    Text(
                      'Ends $endsLabel',
                      style: theme.textTheme.labelMedium?.copyWith(
                        color: colors.onSurfaceVariant,
                      ),
                    ),
                  ],
                ),*/
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _HeroChipData {
  const _HeroChipData({
    required this.label,
    required this.icon,
    required this.onTap,
  });

  final String label;
  final IconData icon;
  final VoidCallback onTap;
}

class _SubscriptionHero extends StatelessWidget {
  const _SubscriptionHero({
    required this.activeCount,
    required this.nextEnd,
    required this.chips,
  });

  final int activeCount;
  final DateTime? nextEnd;
  final List<_HeroChipData> chips;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final foreground = colors.onPrimary;
    final active = activeCount > 0;
    final daysLeft = _daysUntil(nextEnd);

    Widget pill({
      required IconData icon,
      required String label,
      VoidCallback? onTap,
    }) => Material(
      color: foreground.withValues(alpha: .15),
      shape: StadiumBorder(
        side: BorderSide(color: foreground.withValues(alpha: .22)),
      ),
      child: InkWell(
        customBorder: const StadiumBorder(),
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
          child: Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              Icon(icon, size: 16, color: foreground),
              const SizedBox(width: 7),
              Flexible(
                child: Text(
                  label,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: TextStyle(
                    color: foreground,
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ),
              if (onTap != null) ...[
                const SizedBox(width: 6),
                Icon(Icons.arrow_forward_rounded, size: 14, color: foreground),
              ],
            ],
          ),
        ),
      ),
    );

    return Container(
      decoration: BoxDecoration(
        gradient: LinearGradient(
          begin: Alignment.topLeft,
          end: Alignment.bottomRight,
          colors: [
            colors.primary,
            Color.lerp(colors.primary, colors.tertiary, .55)!,
          ],
        ),
        borderRadius: BorderRadius.circular(28),
        boxShadow: [
          BoxShadow(
            color: colors.primary.withValues(alpha: .28),
            blurRadius: 26,
            offset: const Offset(0, 12),
          ),
        ],
      ),
      child: ClipRRect(
        borderRadius: BorderRadius.circular(28),
        child: Stack(
          children: [
            Positioned(
              right: -40,
              bottom: -60,
              child: Container(
                width: 190,
                height: 190,
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  color: foreground.withValues(alpha: .06),
                ),
              ),
            ),
            Positioned(
              right: -8,
              top: -10,
              child: _Floating(
                child: Icon(
                  Icons.workspace_premium_rounded,
                  size: 128,
                  color: foreground.withValues(alpha: .12),
                ),
              ),
            ),
            Padding(
              padding: const EdgeInsets.all(22),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      Icon(
                        Icons.auto_awesome_rounded,
                        color: foreground,
                        size: 17,
                      ),
                      const SizedBox(width: 7),
                      Text(
                        'YOUR MARKETPLACE ACCESS',
                        style: theme.textTheme.labelSmall?.copyWith(
                          color: foreground.withValues(alpha: .9),
                          fontWeight: FontWeight.w900,
                          letterSpacing: 1.2,
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 16),
                  if (active)
                    Row(
                      crossAxisAlignment: CrossAxisAlignment.end,
                      children: [
                        TweenAnimationBuilder<int>(
                          tween: IntTween(begin: 0, end: activeCount),
                          duration: const Duration(milliseconds: 900),
                          curve: Curves.easeOutCubic,
                          builder: (context, value, _) => Text(
                            '$value',
                            style: theme.textTheme.displayMedium?.copyWith(
                              color: foreground,
                              fontWeight: FontWeight.w900,
                              height: 1,
                              letterSpacing: -2,
                            ),
                          ),
                        ),
                        const SizedBox(width: 10),
                        Padding(
                          padding: const EdgeInsets.only(bottom: 4),
                          child: Text(
                            activeCount == 1
                                ? 'active\npackage'
                                : 'active\npackages',
                            style: theme.textTheme.titleMedium?.copyWith(
                              color: foreground,
                              fontWeight: FontWeight.w800,
                              height: 1.1,
                            ),
                          ),
                        ),
                      ],
                    )
                  else
                    Text(
                      'Unlock more opportunities',
                      style: theme.textTheme.headlineSmall?.copyWith(
                        color: foreground,
                        fontWeight: FontWeight.w900,
                        letterSpacing: -.5,
                      ),
                    ),
                  const SizedBox(height: 8),
                  Text(
                    active
                        ? 'Your package is active, explore Tlstore'
                        : 'Choose a package to review apps and share ads across the marketplace.',
                    style: theme.textTheme.bodyMedium?.copyWith(
                      color: foreground.withValues(alpha: .9),
                      height: 1.4,
                    ),
                  ),
                  /*Text(
                    active
                        ? daysLeft == 0
                              ? 'A package ends today — renew to keep your access.'
                              : 'Next renewal ${_formatDate(nextEnd)} · $daysLeft ${daysLeft == 1 ? 'day' : 'days'} left'
                        : 'Choose a package to review apps and share ads across the marketplace.',
                    style: theme.textTheme.bodyMedium?.copyWith(
                      color: foreground.withValues(alpha: .9),
                      height: 1.4,
                    ),
                  ),*/
                  const SizedBox(height: 16),
                  if (active)
                    Wrap(
                      spacing: 8,
                      runSpacing: 8,
                      children: [
                        for (final chip in chips)
                          pill(
                            icon: chip.icon,
                            label: chip.label,
                            onTap: chip.onTap,
                          ),
                      ],
                    )
                  else
                    pill(icon: Icons.explore_rounded, label: 'Explore packages'),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// Slow vertical bob for decorative icons.
class _Floating extends StatefulWidget {
  const _Floating({required this.child});

  final Widget child;

  @override
  State<_Floating> createState() => _FloatingState();
}

class _FloatingState extends State<_Floating>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 2800),
  )..repeat(reverse: true);

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AnimatedBuilder(
    animation: _controller,
    builder: (context, child) => Transform.translate(
      offset: Offset(
        0,
        -7 * Curves.easeInOut.transform(_controller.value),
      ),
      child: child,
    ),
    child: widget.child,
  );
}

/// The few fixed brand colors of this page. Everything else comes from the
/// active [ColorScheme] so the page follows the app theme (light and dark).
abstract final class _Brand {
  static const Color red = Color(0xFFF50046);
  static const Color redDeep = Color(0xFFB00035);
  static const Color gold = Color(0xFFF8C764);
  static const Color goldDeep = Color(0xFFE8B449);
  static const Color amber = Color(0xFFB27400);
  static const Color amberWash = Color(0xFFFFF4E0);
  static const Color amberLine = Color(0xFFE9C176);
}

/// Fades and lifts its child in once, optionally staggered by [index].
class _Reveal extends StatefulWidget {
  const _Reveal({required this.child, this.index = 0});

  final Widget child;
  final int index;

  @override
  State<_Reveal> createState() => _RevealState();
}

class _RevealState extends State<_Reveal> with SingleTickerProviderStateMixin {
  late final AnimationController _controller = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 520),
  );
  late final Animation<double> _curve = CurvedAnimation(
    parent: _controller,
    curve: Curves.easeOutCubic,
  );

  @override
  void initState() {
    super.initState();
    final delay = Duration(milliseconds: math.min(widget.index, 8) * 70);
    Future<void>.delayed(delay, () {
      if (mounted) _controller.forward();
    });
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    if (MediaQuery.disableAnimationsOf(context)) return widget.child;
    return FadeTransition(
      opacity: _curve,
      child: SlideTransition(
        position: Tween<Offset>(
          begin: const Offset(0, .08),
          end: Offset.zero,
        ).animate(_curve),
        child: widget.child,
      ),
    );
  }
}

/// Gentle scale-down while a finger is on the child. It listens to raw pointer
/// events, so it never competes with the child's own tap handling.
class _PressScale extends StatefulWidget {
  const _PressScale({required this.child});

  final Widget child;

  @override
  State<_PressScale> createState() => _PressScaleState();
}

class _PressScaleState extends State<_PressScale> {
  bool _down = false;

  void _set(bool value) {
    if (_down != value) setState(() => _down = value);
  }

  @override
  Widget build(BuildContext context) => Listener(
    onPointerDown: (_) => _set(true),
    onPointerUp: (_) => _set(false),
    onPointerCancel: (_) => _set(false),
    child: AnimatedScale(
      scale: _down ? .975 : 1,
      duration: const Duration(milliseconds: 140),
      curve: Curves.easeOut,
      child: widget.child,
    ),
  );
}

/// Slow, looping fade used for skeleton placeholders.
class _Pulse extends StatefulWidget {
  const _Pulse({required this.child});

  final Widget child;

  @override
  State<_Pulse> createState() => _PulseState();
}

class _PulseState extends State<_Pulse> with SingleTickerProviderStateMixin {
  late final AnimationController _controller = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 950),
  )..repeat(reverse: true);

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => FadeTransition(
    opacity: Tween<double>(begin: .45, end: 1).animate(
      CurvedAnimation(parent: _controller, curve: Curves.easeInOut),
    ),
    child: widget.child,
  );
}

class _Bone extends StatelessWidget {
  const _Bone({this.width, required this.height, this.radius = 14});

  final double? width;
  final double height;
  final double radius;

  @override
  Widget build(BuildContext context) => Container(
    width: width,
    height: height,
    decoration: BoxDecoration(
      color: Theme.of(context).colorScheme.surfaceContainerHighest,
      borderRadius: BorderRadius.circular(radius),
    ),
  );
}

class _SubscriptionsSkeleton extends StatelessWidget {
  const _SubscriptionsSkeleton();

  @override
  Widget build(BuildContext context) => _Pulse(
    child: ListView(
      physics: const NeverScrollableScrollPhysics(),
      padding: const EdgeInsets.fromLTRB(18, 8, 18, 32),
      children: const [
        _Bone(height: 210, radius: 28),
        SizedBox(height: 26),
        _Bone(width: 130, height: 12),
        SizedBox(height: 10),
        _Bone(width: 230, height: 24),
        SizedBox(height: 18),
        _Bone(height: 150, radius: 24),
        SizedBox(height: 12),
        _Bone(height: 150, radius: 24),
      ],
    ),
  );
}

class _ErrorState extends StatelessWidget {
  const _ErrorState({required this.message, required this.onRetry});

  final String message;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(28),
        child: TweenAnimationBuilder<double>(
          tween: Tween(begin: .85, end: 1),
          duration: const Duration(milliseconds: 600),
          curve: Curves.easeOutBack,
          builder: (context, scale, child) => Opacity(
            opacity: scale.clamp(0.0, 1.0).toDouble(),
            child: Transform.scale(scale: scale, child: child),
          ),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Container(
                width: 84,
                height: 84,
                decoration: BoxDecoration(
                  color: colors.errorContainer,
                  shape: BoxShape.circle,
                ),
                child: Icon(
                  Icons.cloud_off_rounded,
                  size: 40,
                  color: colors.onErrorContainer,
                ),
              ),
              const SizedBox(height: 18),
              Text(message, textAlign: TextAlign.center),
              const SizedBox(height: 18),
              FilledButton.icon(
                onPressed: onRetry,
                icon: const Icon(Icons.refresh_rounded),
                label: const Text('Try again'),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _EmptyState extends StatelessWidget {
  const _EmptyState();

  @override
  Widget build(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.symmetric(horizontal: 24, vertical: 32),
      decoration: BoxDecoration(
        color: colors.surfaceContainerLow,
        borderRadius: BorderRadius.circular(24),
        border: Border.all(color: colors.outlineVariant),
      ),
      child: Column(
        children: [
          _IconBadge(
            icon: Icons.inventory_2_outlined,
            color: colors.onSurfaceVariant,
            size: 64,
          ),
          const SizedBox(height: 14),
          Text(
            'No marketplace packages are available right now.',
            textAlign: TextAlign.center,
            style: Theme.of(context).textTheme.bodyMedium?.copyWith(
              color: colors.onSurfaceVariant,
            ),
          ),
        ],
      ),
    );
  }
}

/// Soft tinted square holding an icon.
class _IconBadge extends StatelessWidget {
  const _IconBadge({required this.icon, required this.color, this.size = 48});

  final IconData icon;
  final Color color;
  final double size;

  @override
  Widget build(BuildContext context) => Container(
    width: size,
    height: size,
    decoration: BoxDecoration(
      color: color.withValues(alpha: .14),
      borderRadius: BorderRadius.circular(size * .32),
    ),
    child: Icon(icon, color: color, size: size * .5),
  );
}

class _StatusPill extends StatelessWidget {
  const _StatusPill({required this.label, required this.color, this.icon});

  final String label;
  final Color color;
  final IconData? icon;

  @override
  Widget build(BuildContext context) => Container(
    padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
    decoration: BoxDecoration(
      color: color.withValues(alpha: .12),
      borderRadius: BorderRadius.circular(999),
    ),
    child: Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        if (icon != null) ...[
          Icon(icon, size: 13, color: color),
          const SizedBox(width: 5),
        ],
        Text(
          label,
          style: Theme.of(context).textTheme.labelSmall?.copyWith(
            color: color,
            fontWeight: FontWeight.w800,
          ),
        ),
      ],
    ),
  );
}

class _LabeledValue extends StatelessWidget {
  const _LabeledValue({required this.label, required this.value});

  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(
          label.toUpperCase(),
          style: theme.textTheme.labelSmall?.copyWith(
            color: theme.colorScheme.onSurfaceVariant,
            fontWeight: FontWeight.w800,
            letterSpacing: 1,
          ),
        ),
        const SizedBox(height: 3),
        Text(
          value,
          style: theme.textTheme.titleSmall?.copyWith(
            fontWeight: FontWeight.w800,
          ),
        ),
      ],
    );
  }
}

/// Rounded progress bar that animates from empty to [value] when it appears.
class _ProgressBar extends StatelessWidget {
  const _ProgressBar({
    required this.value,
    required this.color,
    required this.trackColor,
  });

  final double value;
  final Color color;
  final Color trackColor;

  @override
  Widget build(BuildContext context) => TweenAnimationBuilder<double>(
    tween: Tween<double>(begin: 0, end: value.clamp(0.0, 1.0).toDouble()),
    duration: const Duration(milliseconds: 900),
    curve: Curves.easeOutCubic,
    builder: (context, fraction, _) => ClipRRect(
      borderRadius: BorderRadius.circular(99),
      child: SizedBox(
        height: 8,
        child: Stack(
          fit: StackFit.expand,
          children: [
            ColoredBox(color: trackColor),
            FractionallySizedBox(
              alignment: Alignment.centerLeft,
              widthFactor: fraction,
              child: DecoratedBox(
                decoration: BoxDecoration(
                  gradient: LinearGradient(
                    colors: [color.withValues(alpha: .65), color],
                  ),
                ),
              ),
            ),
          ],
        ),
      ),
    ),
  );
}

/// Payment-trust note. The gateway chips come from the plans' checkout options.
class _SecureNote extends StatelessWidget {
  const _SecureNote({required this.gateways});

  final List<String> gateways;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: colors.surfaceContainerLow,
        borderRadius: BorderRadius.circular(20),
        border: Border.all(color: colors.outlineVariant),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          _IconBadge(
            icon: Icons.lock_outline_rounded,
            color: colors.primary,
            size: 42,
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Text(
                  'Secure subscription payments',
                  style: TextStyle(fontWeight: FontWeight.w800),
                ),
                const SizedBox(height: 4),
                Text(
                  'Choose a supported payment currency and gateway at checkout. You can also pay with your funded wallet.',
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: colors.onSurfaceVariant,
                    height: 1.4,
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

Future<String?> showPlanPurchaseSheet({
  required BuildContext context,
  required AuthApi api,
  required String token,
  required Map<String, dynamic> user,
  required Map<String, dynamic> plan,
}) => showModalBottomSheet<String>(
  context: context,
  isScrollControlled: true,
  showDragHandle: true,
  builder: (_) =>
      _PlanPurchaseSheet(api: api, token: token, user: user, plan: plan),
);

class _PlanPurchaseSheet extends StatefulWidget {
  const _PlanPurchaseSheet({
    required this.api,
    required this.token,
    required this.user,
    required this.plan,
  });
  final AuthApi api;
  final String token;
  final Map<String, dynamic> user;
  final Map<String, dynamic> plan;

  @override
  State<_PlanPurchaseSheet> createState() => _PlanPurchaseSheetState();
}

class _PlanPurchaseSheetState extends State<_PlanPurchaseSheet> {
  bool _busy = false;
  Object? _pendingIntent;
  String? _message;
  String? _selectedOptionKey;

  int get _priceMinor {
    final discount = _asDouble(widget.plan['discount']).clamp(0, 100);
    return (_asInt(widget.plan['price_minor']) * (100 - discount) / 100)
        .round();
  }

  String get _currency => widget.plan['currency']?.toString() ?? 'USD';
  List<Map<String, dynamic>> get _checkoutOptions =>
      _rows(widget.plan['checkout_options']);
  Map<String, dynamic>? get _selectedOption {
    for (final option in _checkoutOptions) {
      if (option['option_key']?.toString() == _selectedOptionKey) return option;
    }
    return null;
  }

  CurrencyOption? _currencyInfo(String currency) {
    final code = currency.toUpperCase();

    for (final item in supportedCurrencies) {
      if (item.code.toUpperCase() == code) {
        return item;
      }
    }

    return null;
  }

  Map<String, dynamic>? _fundsQuote() {
    final snapshot = _map(widget.user['subscription_context']);
    final wallets =
        _rows(snapshot['wallets'])
            .where((wallet) => wallet['type'] == 'topup_fund')
            .toList()
          ..sort((a, b) {
            final aNative =
                a['currency']?.toString().toUpperCase() ==
                _currency.toUpperCase();
            final bNative =
                b['currency']?.toString().toUpperCase() ==
                _currency.toUpperCase();
            return (bNative ? 1 : 0).compareTo(aNative ? 1 : 0);
          });
    Map<String, dynamic>? firstAvailableQuote;
    for (final wallet in wallets) {
      final walletCurrency =
          wallet['currency']?.toString().toUpperCase() ??
          _currency.toUpperCase();
      final planMajor =
          _priceMinor / math.pow(10, currencyPrecision(_currency));
      final walletMajor = walletCurrency == _currency.toUpperCase()
          ? planMajor
          : widget.api.convertMajor(planMajor, _currency, walletCurrency);
      if (walletMajor == null) continue;
      final requiredMinor =
          (walletMajor * math.pow(10, currencyPrecision(walletCurrency)))
              .round();
      final quote = <String, dynamic>{
        'currency': walletCurrency,
        'required_minor': requiredMinor,
        'balance_minor': _asInt(wallet['available_balance_minor']),
      };
      firstAvailableQuote ??= quote;
      if (quote['balance_minor'] >= quote['required_minor']) return quote;
    }
    return firstAvailableQuote;
  }

  Future<void> _payWithFunds() async {
    final quote = _fundsQuote();
    final walletCurrency = quote?['currency']?.toString() ?? _currency;
    if (quote == null || quote['balance_minor']! < quote['required_minor']!) {
      setState(
        () => _message = quote == null
            ? 'A current exchange rate or top-up wallet is unavailable. Use Secure payment or fund your wallet first.'
            : 'Your $walletCurrency top-up wallet needs ${_money(quote['required_minor']!, walletCurrency, currencyPrecision(walletCurrency))}. Use Secure payment or fund your wallet first.',
      );
      return;
    }
    setState(() {
      _busy = true;
      _message = null;
    });
    try {
      await widget.api.purchaseSubscriptionWithFunds(
        token: widget.token,
        planId: _asInt(widget.plan['id']),
        idempotencyKey:
            'package-wallet-${DateTime.now().microsecondsSinceEpoch}',
      );
      await widget.api.refreshUser(widget.token);
      if (mounted) Navigator.of(context).pop('paid');
    } on AuthException catch (error) {
      if (mounted) {
        setState(() {
          _busy = false;
          _message = error.message;
        });
      }
    }
  }

  Future<void> _securePayment() async {
    final option = _selectedOption;
    if (option == null) {
      setState(() => _message = 'Select a payment currency and gateway first.');
      return;
    }
    setState(() {
      _busy = true;
      _message = null;
    });
    try {
      final response = await widget.api.checkoutSubscription(
        token: widget.token,
        planId: _asInt(widget.plan['id']),
        gateway: option['gateway'].toString(),
        currency: option['currency'].toString(),
        idempotencyKey:
            'package-checkout-${DateTime.now().microsecondsSinceEpoch}',
      );
      final data = _map(response['data']);
      final url = Uri.tryParse(data['checkout_url']?.toString() ?? '');
      final intent = data['intent_id'];
      if (url == null || url.scheme != 'https' || intent == null) {
        throw const AuthException(
          'The payment provider returned an invalid checkout link.',
        );
      }
      _pendingIntent = intent;
      final opened = await launchUrl(url, mode: LaunchMode.inAppBrowserView);
      if (!opened) {
        throw const AuthException('Could not open secure checkout. Try again.');
      }
      await _checkPayment();
    } on AuthException catch (error) {
      if (mounted) {
        setState(() {
          _busy = false;
          _message = error.message;
        });
      }
    }
  }

  Future<void> _checkPayment() async {
    final intent = _pendingIntent;
    if (intent == null) return;
    setState(() {
      _busy = true;
      _message = null;
    });
    try {
      final response = await widget.api.checkSubscriptionPayment(
        widget.token,
        intent,
      );
      final status = _map(response['data'])['status']?.toString();
      if (status == 'paid') {
        await widget.api.refreshUser(widget.token);
        if (mounted) Navigator.of(context).pop('paid');
      } else if (mounted) {
        setState(() {
          _busy = false;
          _message = 'Payment is $status. Finish checkout, then check again.';
        });
      }
    } on AuthException catch (error) {
      if (mounted) {
        setState(() {
          _busy = false;
          _message = error.message;
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final name = widget.plan['name']?.toString() ?? 'Package';
    final groupKey = widget.plan['group_key']?.toString();
    final accent = _groupAccent(
      colors,
      groupKey,
      widget.plan['group_color_tag'],
    );
    final selected = _selectedOption;
    final displayCurrency = selected?['currency']?.toString() ?? _currency;
    final displayPrice = selected == null
        ? _priceMinor
        : _asInt(selected['amount_minor']);
    final displayDigits = _asInt(
      selected?['currency_minor_units'] ?? widget.plan['currency_minor_units'],
      fallback: 2,
    ).clamp(0, 4);
    final fundsQuote = _fundsQuote();
    final fundsCurrency = fundsQuote?['currency']?.toString();
    final replacesActive =
        widget.plan['product_type']?.toString() == 'marketplace_access' &&
        _rows(
          _map(widget.user['subscription_context'])['active_marketplaces'],
        ).any(
          (subscription) =>
              subscription['group_key'] == widget.plan['group_key'],
        );
    return SafeArea(
      child: SingleChildScrollView(
        child: Padding(
          padding: EdgeInsets.fromLTRB(
            22,
            4,
            22,
            20 + MediaQuery.viewInsetsOf(context).bottom,
          ),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  _IconBadge(
                    icon: _tierIcon(widget.plan),
                    color: accent,
                    size: 50,
                  ),
                  const SizedBox(width: 13),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          'Join $name',
                          style: theme.textTheme.headlineSmall?.copyWith(
                            fontWeight: FontWeight.w900,
                            letterSpacing: -.4,
                          ),
                        ),
                        Text(
                          widget.plan['hints']?.toString() ?? 'Gives you package access',
                          style: theme.textTheme.bodyMedium?.copyWith(
                            color: colors.onSurfaceVariant,
                          ),
                        ),
                      ],
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 16),
              AnimatedContainer(
                duration: const Duration(milliseconds: 250),
                width: double.infinity,
                padding: const EdgeInsets.all(16),
                decoration: BoxDecoration(
                  color: colors.primaryContainer.withValues(alpha: .35),
                  borderRadius: BorderRadius.circular(20),
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      selected == null ? 'Package cost' : 'Secure payment cost',
                      style: theme.textTheme.bodyMedium?.copyWith(
                        color: colors.onSurfaceVariant,
                      ),
                    ),
                    const SizedBox(height: 2),
                    AnimatedSwitcher(
                      duration: const Duration(milliseconds: 260),
                      transitionBuilder: (child, animation) => FadeTransition(
                        opacity: animation,
                        child: ScaleTransition(
                          scale: Tween<double>(
                            begin: .94,
                            end: 1,
                          ).animate(animation),
                          alignment: Alignment.centerLeft,
                          child: child,
                        ),
                      ),
                      layoutBuilder: (current, previous) => Stack(
                        alignment: Alignment.centerLeft,
                        children: [...previous, ?current],
                      ),
                      child: Text(
                        _money(displayPrice, displayCurrency, displayDigits),
                        key: ValueKey<String>(
                          '$displayCurrency-$displayPrice',
                        ),
                        style: theme.textTheme.headlineMedium?.copyWith(
                          color: colors.primary,
                          fontWeight: FontWeight.w900,
                        ),
                      ),
                    ),
                    if (replacesActive) ...[
                      const SizedBox(height: 8),
                      Row(
                        children: [
                          Icon(
                            Icons.swap_horiz_rounded,
                            size: 16,
                            color: colors.onSurfaceVariant,
                          ),
                          const SizedBox(width: 6),
                          Expanded(
                            child: Text(
                              'Joining replaces only the active package in this group.',
                              style: theme.textTheme.bodySmall?.copyWith(
                                color: colors.onSurfaceVariant,
                              ),
                            ),
                          ),
                        ],
                      ),
                    ],
                  ],
                ),
              ),
              const SizedBox(height: 18),
              Text(
                'Select a currency and payment route for secure payment',
                style: theme.textTheme.titleSmall?.copyWith(
                  fontWeight: FontWeight.w700,
                ),
              ),
              const SizedBox(height: 10),
              if (_checkoutOptions.isEmpty)
                Padding(
                  padding: const EdgeInsets.symmetric(vertical: 10),
                  child: Text(
                    'No secure payment currencies are available for this package right now.',
                    style: theme.textTheme.bodySmall?.copyWith(
                      color: colors.onSurfaceVariant,
                    ),
                  ),
                )
              else
                ConstrainedBox(
                  constraints: const BoxConstraints(maxHeight: 270),
                  child: ListView.separated(
                    shrinkWrap: true,
                    itemCount: _checkoutOptions.length,
                    separatorBuilder: (_, __) => const SizedBox(height: 8),
                    itemBuilder: (context, index) {
                      final option = _checkoutOptions[index];

                      final optionKey = option['option_key']?.toString() ?? '';

                      final currency =
                          option['currency']?.toString().toUpperCase() ??
                          _currency;

                      final currencyInfo = _currencyInfo(currency);

                      final currencyName = currencyInfo?.name ?? currency;
                      final flag = currencyInfo?.flag ?? '🌐';

                      final gateway = option['gateway']?.toString() ?? '';

                      final amount = _money(
                        _asInt(option['amount_minor']),
                        currency,
                        _asInt(
                          option['currency_minor_units'],
                          fallback: 2,
                        ).clamp(0, 4),
                      );

                      final isSelected = _selectedOptionKey == optionKey;

                      return _Reveal(
                        index: index,
                        child: AnimatedContainer(
                          duration: const Duration(milliseconds: 220),
                          curve: Curves.easeOut,
                          decoration: BoxDecoration(
                            color: isSelected
                                ? colors.primaryContainer.withValues(alpha: .45)
                                : colors.surface,
                            borderRadius: BorderRadius.circular(16),
                            border: Border.all(
                              color: isSelected
                                  ? colors.primary
                                  : colors.outlineVariant,
                              width: isSelected ? 1.6 : 1,
                            ),
                          ),
                          child: Material(
                            color: Colors.transparent,
                            child: InkWell(
                              borderRadius: BorderRadius.circular(16),
                              onTap: _busy
                                  ? null
                                  : () {
                                      setState(() {
                                        _selectedOptionKey = optionKey;
                                        _message = null;
                                      });
                                    },
                              child: Padding(
                                padding: const EdgeInsets.symmetric(
                                  horizontal: 12,
                                  vertical: 12,
                                ),
                                child: Row(
                                  children: [
                                    // Country flag
                                    Container(
                                      width: 46,
                                      height: 46,
                                      alignment: Alignment.center,
                                      decoration: BoxDecoration(
                                        color: colors.surfaceContainerHighest
                                            .withValues(alpha: .6),
                                        borderRadius: BorderRadius.circular(13),
                                      ),
                                      child: Text(
                                        flag,
                                        style: const TextStyle(fontSize: 26),
                                      ),
                                    ),

                                    const SizedBox(width: 12),

                                    // Currency and payment information
                                    Expanded(
                                      child: Column(
                                        crossAxisAlignment:
                                            CrossAxisAlignment.start,
                                        children: [
                                          Text(
                                            '$currencyName · $currency',
                                            style: theme.textTheme.bodyLarge
                                                ?.copyWith(
                                                  fontWeight: FontWeight.w700,
                                                ),
                                          ),
                                          const SizedBox(height: 4),
                                          Text(
                                            '${_humanize(gateway)} · $amount',
                                            style: theme.textTheme.bodyMedium
                                                ?.copyWith(
                                                  color:
                                                      colors.onSurfaceVariant,
                                                  fontWeight: FontWeight.w500,
                                                ),
                                          ),
                                        ],
                                      ),
                                    ),

                                    const SizedBox(width: 8),

                                    // Selection indicator
                                    AnimatedSwitcher(
                                      duration: const Duration(
                                        milliseconds: 200,
                                      ),
                                      transitionBuilder: (child, animation) =>
                                          ScaleTransition(
                                            scale: animation,
                                            child: child,
                                          ),
                                      child: Icon(
                                        isSelected
                                            ? Icons.check_circle_rounded
                                            : Icons.circle_outlined,
                                        key: ValueKey<bool>(isSelected),
                                        color: isSelected
                                            ? colors.primary
                                            : colors.outline,
                                        size: 24,
                                      ),
                                    ),
                                  ],
                                ),
                              ),
                            ),
                          ),
                        ),
                      );
                    },
                  ),
                ),

              const SizedBox(height: 12),
              SizedBox(
                width: double.infinity,
                child: FilledButton.icon(
                  style: FilledButton.styleFrom(
                    minimumSize: const Size.fromHeight(52),
                  ),
                  onPressed: _busy || selected == null ? null : _securePayment,
                  icon: const Icon(Icons.lock_rounded),
                  label: const Text('Secure payment'),
                ),
              ),
              const SizedBox(height: 8),
              SizedBox(
                width: double.infinity,
                child: OutlinedButton.icon(
                  style: OutlinedButton.styleFrom(
                    minimumSize: const Size.fromHeight(52),
                  ),
                  onPressed: _busy ? null : _payWithFunds,
                  icon: const Icon(Icons.account_balance_wallet_rounded),
                  label: Text(
                    fundsCurrency == null
                        ? 'Funds wallet'
                        : 'Funds wallet · $fundsCurrency',
                  ),
                ),
              ),
              Padding(
                padding: const EdgeInsets.only(top: 6),
                child: Text(
                  'Funds wallet checks your available top-up balances and converts the package price when needed.',
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: colors.onSurfaceVariant,
                  ),
                ),
              ),
              if (_pendingIntent != null) ...[
                const SizedBox(height: 7),
                SizedBox(
                  width: double.infinity,
                  child: TextButton.icon(
                    onPressed: _busy ? null : _checkPayment,
                    icon: const Icon(Icons.refresh_rounded),
                    label: const Text('Check payment status'),
                  ),
                ),
              ],
              AnimatedSize(
                duration: const Duration(milliseconds: 250),
                curve: Curves.easeOutCubic,
                alignment: Alignment.topCenter,
                child: _message == null
                    ? const SizedBox(width: double.infinity)
                    : Padding(
                        padding: const EdgeInsets.only(top: 10),
                        child: Container(
                          width: double.infinity,
                          padding: const EdgeInsets.all(12),
                          decoration: BoxDecoration(
                            color: colors.errorContainer.withValues(alpha: .55),
                            borderRadius: BorderRadius.circular(14),
                          ),
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Row(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  Icon(
                                    Icons.error_outline_rounded,
                                    size: 18,
                                    color: colors.error,
                                  ),
                                  const SizedBox(width: 8),
                                  Expanded(
                                    child: Text(
                                      _message!,
                                      style: theme.textTheme.bodyMedium
                                          ?.copyWith(color: colors.error),
                                    ),
                                  ),
                                ],
                              ),
                              if (_message!.toLowerCase().contains('fund') ||
                                  _message!.toLowerCase().contains(
                                    'insufficient',
                                  ))
                                Align(
                                  alignment: Alignment.centerRight,
                                  child: TextButton.icon(
                                    onPressed: _busy
                                        ? null
                                        : () =>
                                              Navigator.of(context).pop('topup'),
                                    icon: const Icon(Icons.add_rounded),
                                    label: const Text('Fund wallet'),
                                  ),
                                ),
                            ],
                          ),
                        ),
                      ),
              ),
              if (_busy)
                const Padding(
                  padding: EdgeInsets.only(top: 12),
                  child: Center(child: CircularProgressIndicator()),
                ),
            ],
          ),
        ),
      ),
    );
  }
}

Map<String, dynamic> _map(Object? value) => value is Map
    ? value.map((key, value) => MapEntry(key.toString(), value))
    : <String, dynamic>{};

Map<String, dynamic>? _mapOrNull(Object? value) =>
    value is Map ? _map(value) : null;

List<Map<String, dynamic>> _rows(Object? value) => value is List
    ? value.whereType<Map>().map((item) => _map(item)).toList(growable: false)
    : const [];

/// Feature keys that already appear as headline tiles on the plan card, so the
/// checklist below them does not repeat the same numbers.
const Set<String> _highlightFeatureKeys = {
  'daily_revenue',
  'daily_task_limit',
  'per_survey',
  'task_reward',
};

List<String> _planFeatures(
  Map<String, dynamic> plan,
  AuthApi api, {
  Set<String> exclude = const {},
}) {
  final value = plan['features'];
  if (value is List) {
    final currency = plan['currency']?.toString() ?? 'USD';
    final digits = _asInt(
      plan['currency_minor_units'],
      fallback: 2,
    ).clamp(0, 4);
    return value
        .whereType<Map>()
        .where((item) => !exclude.contains(item['feature_key']?.toString()))
        .map((item) {
          final rawLabel =
              item['label']?.toString() ??
              item['feature_key']?.toString() ??
              '';
          // "WelcomeBonus" -> "Welcome Bonus"
          final label = rawLabel.replaceAllMapped(
            RegExp(r'(?<=[a-z])(?=[A-Z])'),
            (_) => ' ',
          );
          final value = item['value'];
          if (label.isEmpty || value == null) return label;
          final key = item['feature_key']?.toString();
          if (const {
                'amount',
                'minimum_withdrawal',
                'daily_revenue',
                'per_survey',
                'task_reward',
                'referral_bonus',
                'welcome_bonus',
              }.contains(key) &&
              value is num) {
            return '$label: ${moneyConverted(api, value, currency, digits, api.preferredCurrency, isMinor: false)}';
          }
          if (key == 'package_percent_discount' && value is num) {
            return '$label: $value%';
          }
          return '$label: ${value is List ? value.join(', ') : value}';
        })
        .where((label) => label.isNotEmpty)
        .toList();
  }
  return const [];
}

/// Plain-language checklist for packages that ship without a `features` list.
List<String> _fallbackFeatures(
  Map<String, dynamic> plan,
  AuthApi api,
  String preferredCurrency,
) {
  final currency = plan['currency']?.toString() ?? 'USD';
  final digits = _asInt(plan['currency_minor_units'], fallback: 2).clamp(0, 4);
  return [
    if (_asInt(plan['max_ad_shares']) > 0)
      'Up to ${plan['max_ad_shares']} ad shares per package period',
    if (_asInt(plan['max_review_tasks']) > 0)
      'Up to ${plan['max_review_tasks']} app reviews per package period',
    if (plan['eligible_app_store'] != null)
      'Review ${plan['eligible_app_store']} apps only',
    if (plan['eligible_app_category'] != null)
      'Review ${plan['eligible_app_category']} category apps only',
    if (plan['minimum_withdrawal_minor'] != null)
      'Minimum withdrawal ${moneyConverted(api, plan['minimum_withdrawal_minor'], currency, digits, preferredCurrency, isMinor: true)}',
    if (plan['withdrawal_days'] is List)
      'Withdraw ${(plan['withdrawal_days'] as List).join(' & ')}',
    if (plan['daily_task_limit'] != null)
      '${plan['daily_task_limit']} tasks each day',
  ];
}

/// Up to three headline numbers for the plan card, read from the plan itself.
List<_Highlight> _planHighlights(
  Map<String, dynamic> plan,
  AuthApi api,
  String preferredCurrency,
) {
  final currency = plan['currency']?.toString() ?? 'USD';
  final digits = _asInt(plan['currency_minor_units'], fallback: 2).clamp(0, 4);
  String money(dynamic minor) => moneyConverted(
    api,
    minor,
    currency,
    digits,
    preferredCurrency,
    isMinor: true,
  );
  final adGroup = plan['group_key']?.toString() == 'group_a';
  return [
    if (_asInt(plan['daily_revenue_minor']) > 0)
      _Highlight(
        Icons.trending_up_rounded,
        adGroup ? 'Daily ad earnings' : 'Daily earnings',
        adGroup
            ? 'Up to ${money(plan['daily_revenue_minor'])}'
            : money(plan['daily_revenue_minor']),
      ),
    if (_asInt(plan['task_reward_minor']) > 0)
      _Highlight(
        Icons.task_alt_rounded,
        'Per task',
        money(plan['task_reward_minor']),
      ),
    if (_asInt(plan['daily_task_limit']) > 0)
      _Highlight(
        Icons.event_repeat_rounded,
        'Tasks per day',
        '${plan['daily_task_limit']}',
      ),
    if (adGroup && _asInt(plan['max_ad_shares']) > 0)
      _Highlight(
        Icons.share_rounded,
        'Ad shares',
        '${plan['max_ad_shares']}',
      ),
  ].take(3).toList();
}

IconData _groupIcon(String? groupKey) => switch (groupKey) {
  'group_a' => Icons.campaign_rounded,
  'group_b' => Icons.android_rounded,
  'group_c' => Icons.phone_iphone_rounded,
  _ => Icons.card_membership_rounded,
};

/// Use the admin-managed subscription group color, falling back to theme color
/// only when the catalog has no valid color tag.
Color _groupAccent(
  ColorScheme colors,
  String? groupKey, [
  Object? colorTag,
]) {
  final raw = (colorTag ?? '').toString().trim().replaceFirst('#', '');
  final hex = int.tryParse(raw, radix: 16);
  if (raw.length == 6 && hex != null) return Color(0xFF000000 | hex);

  return switch (groupKey) {
    'group_b' => colors.tertiary,
    'group_c' => colors.secondary,
    _ => colors.primary,
  };
}

IconData _tierIcon(Map<String, dynamic> plan) =>
    switch (plan['tier_key']?.toString().toLowerCase()) {
      'lite' => Icons.bolt_rounded,
      'premium' => Icons.workspace_premium_rounded,
      'gold' => Icons.military_tech_rounded,
      'playstore_review' => Icons.android_rounded,
      'samsung_store' => Icons.smartphone_rounded,
      'apple_store' => Icons.phone_iphone_rounded,
      _ => _groupIcon(plan['group_key']?.toString()),
    };

String _durationUnit(Map<String, dynamic> plan) =>
    switch (plan['billing_interval']?.toString().toLowerCase()) {
      'weekly' => 'week',
      'quarterly' => 'quarter',
      'yearly' || 'annual' => 'year',
      _ => 'month',
    };

/// "1 month", "4 months", …
String _durationLabel(Map<String, dynamic> plan) {
  final count = math.max(1, _asInt(plan['duration_count'], fallback: 1));
  return '$count ${_durationUnit(plan)}${count == 1 ? '' : 's'}';
}

/// "/ month" for a one-period package, "/ 4 months" for a longer one.
String _priceSuffix(Map<String, dynamic> plan) {
  final count = math.max(1, _asInt(plan['duration_count'], fallback: 1));
  return count == 1 ? '/ ${_durationUnit(plan)}' : '/ ${_durationLabel(plan)}';
}

DateTime? _parseDate(Object? value) =>
    DateTime.tryParse(value?.toString() ?? '')?.toLocal();

/// Whole days left until [end], rounded up; 0 once it has passed.
int _daysUntil(DateTime? end) {
  if (end == null) return 0;
  final hours = end.difference(DateTime.now()).inHours;
  return hours <= 0 ? 0 : (hours / 24).ceil();
}

/// Share of the paid period still ahead of the member (1 = just started).
double _remainingFraction(Object? start, Object? end) {
  final from = _parseDate(start);
  final to = _parseDate(end);
  if (from == null || to == null) return 0;
  final total = to.difference(from).inSeconds;
  if (total <= 0) return 0;
  final left = to.difference(DateTime.now()).inSeconds;
  return (left / total).clamp(0.0, 1.0).toDouble();
}

String _formatDate(Object? value) {
  final date = value is DateTime ? value : _parseDate(value);
  if (date == null) return '—';
  const months = [
    'Jan',
    'Feb',
    'Mar',
    'Apr',
    'May',
    'Jun',
    'Jul',
    'Aug',
    'Sep',
    'Oct',
    'Nov',
    'Dec',
  ];
  return '${date.day} ${months[date.month - 1]} ${date.year}';
}

String? _dailyAdEarningsLabel(
  Map<String, dynamic> plan,
  AuthApi api,
  String preferredCurrency,
) {
  if (plan['group_key']?.toString() != 'group_a' ||
      plan['daily_revenue_minor'] is! num) {
    return null;
  }

  final currency = plan['currency']?.toString() ?? 'USD';
  final digits = _asInt(plan['currency_minor_units'], fallback: 2).clamp(0, 4);
  final amount = moneyConverted(
    api,
    plan['daily_revenue_minor'],
    currency,
    digits,
    preferredCurrency,
    isMinor: true,
  );

  return 'Daily ad earnings up to $amount';
}

String _humanize(String key) => key
    .split('_')
    .map(
      (part) =>
          part.isEmpty ? '' : '${part[0].toUpperCase()}${part.substring(1)}',
    )
    .join(' ');

String _money(int minor, String currency, int digits) {
  final value = minor / math.pow(10, digits);
  const symbols = {'USD': r'$', 'NGN': '₦', 'GBP': '£', 'EUR': '€', 'GHS': '₵'};
  return '${symbols[currency.toUpperCase()] ?? '$currency '}${formatGroupedNumber(value, digits)}';
}


int _asInt(Object? value, {int fallback = 0}) {
  if (value is int) return value;
  if (value is num) return value.toInt();
  return int.tryParse(value?.toString() ?? '') ??
      double.tryParse(value?.toString() ?? '')?.toInt() ??
      fallback;
}

double _asDouble(Object? value, {double fallback = 0}) {
  if (value is num) return value.toDouble();
  return double.tryParse(value?.toString() ?? '') ?? fallback;
}

/// Availability state set from the admin console (`subscription_plans.status`).
///
/// `restocked` is the everyday state and shows nothing extra, `limited` adds a
/// warning sign in the corner of the card while keeping the package on sale,
/// and `sold_out` shows a sold-out tag and refuses the purchase — the card
/// stays in the catalog so members can still compare tiers.
enum _PlanStatus { restocked, limited, soldOut }

_PlanStatus _planStatus(Map<String, dynamic> plan) {
  switch (plan['status']?.toString().toLowerCase()) {
    case 'limited':
      return _PlanStatus.limited;
    case 'sold_out':
      return _PlanStatus.soldOut;
    default:
      return _PlanStatus.restocked;
  }
}

