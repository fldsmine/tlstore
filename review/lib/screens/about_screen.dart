import 'dart:math' as math;
import 'dart:ui' show ImageFilter;

import 'package:cached_network_image/cached_network_image.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:url_launcher/url_launcher.dart';

import '../services/auth_api.dart';
import '../services/media_url.dart';
import 'frontend/widgets/anim/illustrations.dart';
import 'frontend/widgets/anim/motion.dart';
import 'legal_document_screen.dart';

class AboutScreen extends StatefulWidget {
  const AboutScreen({super.key, required this.api});

  final AuthApi api;

  @override
  State<AboutScreen> createState() => _AboutScreenState();
}

class _AboutScreenState extends State<AboutScreen> {
  Map<String, dynamic> _content = const {};
  Map<String, dynamic> _stats = const {};
  String? _error;
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  /// [silent] is used by pull-to-refresh: the list stays on screen instead of
  /// being swapped for the full-page loader.
  Future<void> _load({bool silent = false}) async {
    if (!silent) {
      setState(() {
        _loading = true;
        _error = null;
      });
    }
    try {
      final response = await widget.api.about();
      final data = response['data'];
      if (!mounted) return;
      setState(() {
        _content = _asMap(data is Map ? data['content'] : null);
        _stats = _asMap(data is Map ? data['stats'] : null);
        _loading = false;
        _error = null;
      });
    } on AuthException catch (error) {
      if (!mounted) return;
      _fail(error.message, silent);
    } catch (_) {
      if (!mounted) return;
      _fail('About information could not be loaded.', silent);
    }
  }

  void _fail(String message, bool silent) {
    if (silent) {
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(message)));
      return;
    }
    setState(() {
      _error = message;
      _loading = false;
    });
  }

  Map<String, dynamic> _asMap(Object? value) => value is Map
      ? value.map((key, value) => MapEntry(key.toString(), value))
      : <String, dynamic>{};

  String _text(String key, String fallback) {
    final value = _content[key];
    return value == null || value.toString().trim().isEmpty
        ? fallback
        : value.toString();
  }

  List<String> _strings(String key, List<String> fallback) {
    final value = _content[key];
    if (value is List) {
      return value
          .map((item) => item.toString())
          .where((item) => item.isNotEmpty)
          .toList();
    }
    return fallback;
  }

  Future<void> _open(String value, {bool external = true}) async {
    final uri = Uri.tryParse(value);
    if (uri == null) return;
    try {
      await launchUrl(
        uri,
        mode: external ? LaunchMode.externalApplication : LaunchMode.platformDefault,
      );
    } catch (_) {
      _snack('This link could not be opened.');
    }
  }

  void _snack(String message) {
    if (!mounted) return;
    ScaffoldMessenger.of(context)
      ..hideCurrentSnackBar()
      ..showSnackBar(SnackBar(content: Text(message)));
  }

  int _stat(String key) {
    final value = _stats[key];
    if (value is num) return value.toInt();
    return int.tryParse(value?.toString() ?? '') ?? 0;
  }

  /// 12345 -> "12,345" so [countUpText] keeps thousands separators while counting.
  String _grouped(int n) => n.toString().replaceAllMapped(
    RegExp(r'\B(?=(\d{3})+(?!\d))'),
    (m) => ',',
  );

  /// Fades and slides a section up the first time it scrolls into view.
  Widget _reveal(Widget child) => InView(
    duration: const Duration(milliseconds: 750),
    builder: (context, t) => Rise(t: t, dy: 26, child: child),
  );

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final heroUrl = MediaUrl.resolve(_text('hero_image_url', ''));
    final bullets = _strings('what_we_do_bullets', const [
      'Review apps and answer guided questions',
      'Share sponsor ads publicly and submit evidence',
      'Earn rewards after approval',
      'Invite friends and earn referral rewards',
    ]);
    final features = _strings('features', const [
      'App Reviews',
      'Sponsored Sharing',
      'Earn Rewards',
      'Referrals',
      'Location Access',
      'Human Review',
    ]);
    final social = _content['social_links'] is Map
        ? (_content['social_links'] as Map).entries.toList()
        : const <MapEntry>[];

    return Scaffold(
      appBar: AppBar(centerTitle: true, title: const Text('About')),
      body: _loading
          ? _loader(context)
          : _error != null
          ? _errorView(context)
          : RefreshIndicator(
              onRefresh: () => _load(silent: true),
              child: ListView(
                physics: const AlwaysScrollableScrollPhysics(),
                padding: EdgeInsets.fromLTRB(
                  20,
                  8,
                  20,
                  32 + MediaQuery.paddingOf(context).bottom,
                ),
                children: [
                  _hero(context, heroUrl),
                  const SizedBox(height: 20),
                  _reveal(
                    _infoCard(
                      context,
                      icon: Icons.flag_rounded,
                      title: _text('mission_title', 'Our Mission'),
                      child: Text(
                        _text(
                          'mission_body',
                          'TLstore connects app creators with people who can provide thoughtful feedback and earn rewards after approval.',
                        ),
                        style: theme.textTheme.bodyLarge?.copyWith(height: 1.55),
                      ),
                    ),
                  ),
                  const SizedBox(height: 16),
                  _reveal(
                    _infoCard(
                      context,
                      icon: Icons.work_outline_rounded,
                      title: _text('what_we_do_title', 'What We Do'),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            _text(
                              'what_we_do_body',
                              'A community marketplace for app feedback and sponsored sharing. Members can:',
                            ),
                            style: theme.textTheme.bodyLarge?.copyWith(height: 1.5),
                          ),
                          const SizedBox(height: 12),
                          _bullets(context, bullets),
                        ],
                      ),
                    ),
                  ),
                  const SizedBox(height: 16),
                  _reveal(_statsCard(context)),
                  const SizedBox(height: 16),
                  _reveal(_featuresCard(context, features)),
                  const SizedBox(height: 16),
                  _reveal(_contactCard(context)),
                  const SizedBox(height: 16),
                  _reveal(_linksCard(context)),
                  if (social.isNotEmpty) ...[
                    const SizedBox(height: 20),
                    _reveal(
                      Text(
                        'Connect With Us',
                        style: theme.textTheme.titleLarge?.copyWith(
                          fontWeight: FontWeight.bold,
                        ),
                      ),
                    ),
                    const SizedBox(height: 12),
                    InView(
                      duration: const Duration(milliseconds: 1000),
                      builder: (context, t) => Wrap(
                        spacing: 10,
                        runSpacing: 10,
                        children: [
                          for (var i = 0; i < social.length; i++)
                            Pop(
                              t: t,
                              begin: i * .12,
                              end: i * .12 + .4,
                              child: ActionChip(
                                avatar: Icon(
                                  _socialIcon(social[i].key.toString()),
                                  size: 18,
                                ),
                                label: Text(social[i].key.toString()),
                                onPressed: () => _open(social[i].value.toString()),
                              ),
                            ),
                        ],
                      ),
                    ),
                  ],
                  const SizedBox(height: 28),
                  _reveal(_footer(context, colors)),
                ],
              ),
            ),
    );
  }

  // ── States ────────────────────────────────────────────────────────────
  Widget _loader(BuildContext context) => Center(
    child: Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        const Art(
          paint: paintLoader,
          designSize: Size(80, 80),
          width: 84,
          period: Duration(milliseconds: 1600),
        ),
        const SizedBox(height: 8),
        Text(
          'Loading…',
          style: Theme.of(context).textTheme.bodyMedium?.copyWith(
            color: Theme.of(context).colorScheme.onSurfaceVariant,
          ),
        ),
      ],
    ),
  );

  Widget _errorView(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(24),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Loop(
              period: const Duration(seconds: 3),
              builder: (context, t, child) => Transform.translate(
                offset: Offset(0, -4 * math.sin(t * math.pi * 2)),
                child: child,
              ),
              child: Icon(Icons.cloud_off_rounded, size: 56, color: colors.outline),
            ),
            const SizedBox(height: 12),
            Text(_error!, textAlign: TextAlign.center),
            const SizedBox(height: 12),
            FilledButton.icon(
              onPressed: _load,
              icon: const Icon(Icons.refresh),
              label: const Text('Try again'),
            ),
          ],
        ),
      ),
    );
  }

  // ── Hero ──────────────────────────────────────────────────────────────
  static const _heroAsset = 'assets/others/subscrib.jpg';

  // Tweak these two to taste: higher sigma = softer, higher alpha = darker.
  static const _heroBlurSigma = 8.0;
  static const _heroDarken = .45;

  /// Blurs and darkens the hero photo. The image is scaled up slightly so the
  /// blur doesn't leave soft, transparent edges.
  Widget _blurredBackdrop(Widget image) => ClipRect(
    child: Stack(
      fit: StackFit.expand,
      children: [
        ImageFiltered(
          imageFilter: ImageFilter.blur(
            sigmaX: _heroBlurSigma,
            sigmaY: _heroBlurSigma,
          ),
          child: Transform.scale(scale: 1.15, child: image),
        ),
        ColoredBox(color: Colors.black.withValues(alpha: _heroDarken)),
      ],
    ),
  );

  Widget _hero(BuildContext context, String? imageUrl) {
    final colors = Theme.of(context).colorScheme;
    final tagline = _text('hero_tagline', 'Discover trusted apps. Review. Earn.')
        .split(RegExp(r'\s+'));

    return ClipRRect(
      borderRadius: const BorderRadius.vertical(
        bottom: Radius.circular(34),
        top: Radius.circular(20),
      ),
      child: SizedBox(
        height: 290,
        child: Stack(
          fit: StackFit.expand,
          children: [
            _blurredBackdrop(
              imageUrl != null
                  ? CachedNetworkImage(
                      imageUrl: imageUrl,
                      fit: BoxFit.cover,
                      errorWidget: (_, __, ___) =>
                          Image.asset(_heroAsset, fit: BoxFit.cover),
                    )
                  : Image.asset(_heroAsset, fit: BoxFit.cover),
            ),
            DecoratedBox(
              decoration: BoxDecoration(
                gradient: LinearGradient(
                  begin: Alignment.topCenter,
                  end: Alignment.bottomCenter,
                  colors: [
                    colors.primary.withValues(alpha: .35),
                    colors.primary.withValues(alpha: .9),
                  ],
                ),
              ),
            ),
            const IgnorePointer(
              child: Art.fill(paint: paintAurora, period: Duration(seconds: 18)),
            ),
            InView(
              threshold: 1.2,
              duration: const Duration(milliseconds: 1500),
              builder: (context, t) => Padding(
                padding: const EdgeInsets.all(22),
                child: SizedBox.expand(
                  child: Stack(
                    children: [
                      Align(
                        alignment: Alignment.topLeft,
                        child: Rise(
                          t: t,
                          end: .5,
                          dy: -12,
                          child: Loop(
                            period: const Duration(seconds: 4),
                            builder: (context, lt, child) => Transform.translate(
                              offset: Offset(0, -3 * math.sin(lt * math.pi * 2)),
                              child: child,
                            ),
                            child: Image.asset(
                              'assets/others/logo.png',
                              height: 58,
                              fit: BoxFit.cover,
                              errorBuilder: (_, __, ___) => Icon(
                                Icons.verified_rounded,
                                size: 54,
                                color: colors.onPrimary,
                              ),
                            ),
                          ),
                        ),
                      ),
                      Align(
                        alignment: Alignment.topRight,
                        child: Pop(
                          t: t,
                          end: .7,
                          curve: Curves.easeOutCubic,
                          child: const Art(
                            paint: paintHero,
                            designSize: Size(300, 320),
                            height: 176,
                            period: Duration(seconds: 6),
                          ),
                        ),
                      ),
                      Align(
                        alignment: Alignment.bottomCenter,
                        child: Container(
                          padding: const EdgeInsets.symmetric(horizontal: 18, vertical: 11),
                          decoration: BoxDecoration(
                            color: colors.onPrimary.withValues(alpha: .20),
                            borderRadius: BorderRadius.circular(30),
                            border: Border.all(
                              color: colors.onPrimary.withValues(alpha: .25),
                            ),
                          ),
                          child: Wrap(
                            alignment: WrapAlignment.center,
                            spacing: 6,
                            children: [
                              for (var i = 0; i < tagline.length; i++)
                                Rise(
                                  t: t,
                                  begin: .3 + i * .07,
                                  end: .55 + i * .07,
                                  dy: 14,
                                  child: Text(
                                    tagline[i],
                                    style: Theme.of(context).textTheme.titleMedium?.copyWith(
                                      color: colors.onPrimary,
                                      fontWeight: FontWeight.w700,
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
              ),
            ),
          ],
        ),
      ),
    );
  }

  // ── Cards ─────────────────────────────────────────────────────────────
  ShapeBorder _cardShape(ColorScheme colors) => RoundedRectangleBorder(
    borderRadius: BorderRadius.circular(20),
    side: BorderSide(color: colors.outlineVariant),
  );

  Widget _infoCard(
    BuildContext context, {
    required IconData icon,
    required String title,
    required Widget child,
  }) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    return Card(
      elevation: 0,
      color: colors.surface,
      shape: _cardShape(colors),
      child: Padding(
        padding: const EdgeInsets.all(20),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                _IconBadge(icon: icon, color: colors.primary, background: colors.primaryContainer),
                const SizedBox(width: 14),
                Expanded(
                  child: Text(
                    title,
                    style: theme.textTheme.titleLarge?.copyWith(
                      color: colors.primary,
                      fontWeight: FontWeight.bold,
                    ),
                  ),
                ),
              ],
            ),
            const SizedBox(height: 18),
            child,
          ],
        ),
      ),
    );
  }

  /// Checklist whose ticks pop in one after another.
  Widget _bullets(BuildContext context, List<String> items) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    return InView(
      duration: Duration(milliseconds: 500 + items.length * 220),
      builder: (context, t) => Column(
        children: [
          for (var i = 0; i < items.length; i++)
            Padding(
              padding: const EdgeInsets.only(bottom: 9),
              child: Rise(
                t: t,
                begin: i / (items.length + 1) * .8,
                end: i / (items.length + 1) * .8 + .3,
                dx: 16,
                dy: 0,
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Pop(
                      t: t,
                      begin: i / (items.length + 1) * .8,
                      end: i / (items.length + 1) * .8 + .25,
                      child: Icon(Icons.check_circle_rounded, size: 20, color: colors.tertiary),
                    ),
                    const SizedBox(width: 10),
                    Expanded(
                      child: Text(
                        items[i],
                        style: theme.textTheme.bodyLarge?.copyWith(height: 1.4),
                      ),
                    ),
                  ],
                ),
              ),
            ),
        ],
      ),
    );
  }

  Widget _statsCard(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final values = <(String, String, IconData, Color)>[
      ('members', _text('stats_members_label', 'Community Members'), Icons.people_alt_rounded, Colors.blue),
      ('approved_tasks', _text('stats_approved_label', 'Approved Tasks'), Icons.photo_library_rounded, Colors.orange),
      ('reward_payouts', _text('stats_rewards_label', 'Rewards Paid'), Icons.workspace_premium_rounded, Colors.teal),
      ('testimonials', _text('stats_testimonials_label', 'Testimonials'), Icons.format_quote_rounded, Colors.deepOrange),
    ];
    final dark = theme.brightness == Brightness.dark;
    return Card(
      elevation: 0,
      color: colors.surface,
      shape: _cardShape(colors),
      child: Padding(
        padding: const EdgeInsets.all(18),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              'Platform Stats',
              style: theme.textTheme.titleLarge?.copyWith(fontWeight: FontWeight.bold),
            ),
            const SizedBox(height: 16),
            InView(
              duration: const Duration(milliseconds: 2200),
              builder: (context, t) => GridView.builder(
                shrinkWrap: true,
                physics: const NeverScrollableScrollPhysics(),
                itemCount: values.length,
                gridDelegate: const SliverGridDelegateWithFixedCrossAxisCount(
                  crossAxisCount: 2,
                  mainAxisSpacing: 10,
                  crossAxisSpacing: 10,
                  childAspectRatio: 1.20,
                ),
                itemBuilder: (context, index) {
                  final (key, label, icon, tint) = values[index];
                  final p = segment(t, index * .08 + .1, index * .08 + .75, Curves.easeOutCubic);
                  return Pop(
                    t: t,
                    begin: index * .08,
                    end: index * .08 + .35,
                    child: HoverLift(
                      child: Container(
                        decoration: BoxDecoration(
                          color: tint.withValues(alpha: dark ? .18 : .10),
                          borderRadius: BorderRadius.circular(18),
                        ),
                        padding: const EdgeInsets.all(10),
                        child: Column(
                          mainAxisAlignment: MainAxisAlignment.center,
                          children: [
                            SizedBox(
                              width: 42,
                              height: 42,
                              child: CustomPaint(
                                painter: _SweepRing(p, tint),
                                child: Icon(icon, color: tint, size: 20),
                              ),
                            ),
                            const SizedBox(height: 5),
                            Text(
                              countUpText(_grouped(_stat(key)), p),
                              style: theme.textTheme.headlineSmall?.copyWith(
                                color: tint,
                                fontWeight: FontWeight.bold,
                              ),
                            ),
                            Text(
                              label,
                              textAlign: TextAlign.center,
                              style: theme.textTheme.bodySmall?.copyWith(
                                color: colors.onSurfaceVariant,
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                  );
                },
              ),
            ),
          ],
        ),
      ),
    );
  }

  Widget _featuresCard(BuildContext context, List<String> features) {
    final colors = Theme.of(context).colorScheme;
    return Card(
      elevation: 0,
      color: colors.surface,
      shape: _cardShape(colors),
      child: Padding(
        padding: const EdgeInsets.all(20),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              'Features',
              style: Theme.of(context).textTheme.titleLarge?.copyWith(fontWeight: FontWeight.bold),
            ),
            const SizedBox(height: 14),
            InView(
              duration: Duration(milliseconds: 600 + features.length * 120),
              builder: (context, t) => Wrap(
                spacing: 9,
                runSpacing: 9,
                children: [
                  for (var i = 0; i < features.length; i++)
                    Pop(
                      t: t,
                      begin: i / (features.length + 1) * .8,
                      end: i / (features.length + 1) * .8 + .3,
                      child: Chip(
                        avatar: Loop(
                          period: Duration(milliseconds: 2400 + i * 250),
                          builder: (context, lt, child) => Transform.translate(
                            offset: Offset(0, -1.5 * math.sin((lt + i * .13) * math.pi * 2)),
                            child: child,
                          ),
                          child: Icon(featureIcon(features[i]), size: 17, color: colors.primary),
                        ),
                        label: Text(features[i]),
                        backgroundColor: colors.primaryContainer.withValues(alpha: .55),
                        side: BorderSide.none,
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

  Widget _contactCard(BuildContext context) {
    final email = _text('contact_email', '');
    final phone = _text('contact_phone', '');
    final address = _text('contact_address', '');
    final rows = <Widget>[];
    if (email.isNotEmpty) {
      rows.add(
        _contactRow(context, Icons.mail_outline_rounded, 'Email', email,
            () => _open('mailto:$email')),
      );
    }
    if (phone.isNotEmpty) {
      rows.add(
        _contactRow(context, Icons.phone_outlined, 'Phone', phone,
            () => _open('tel:$phone')),
      );
    }
    if (address.isNotEmpty) {
      rows.add(
        _contactRow(context, Icons.location_on_outlined, 'Address', address, () async {
          await Clipboard.setData(ClipboardData(text: address));
          _snack('Address copied');
        }),
      );
    }
    if (rows.isEmpty) return const SizedBox.shrink();
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    return Card(
      elevation: 0,
      color: colors.surface,
      clipBehavior: Clip.antiAlias,
      shape: _cardShape(colors),
      child: Column(
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(20, 14, 14, 0),
            child: Row(
              children: [
                Expanded(
                  child: Text(
                    'Get in touch',
                    style: theme.textTheme.titleLarge?.copyWith(fontWeight: FontWeight.bold),
                  ),
                ),
                const Art(
                  paint: paintPlane,
                  designSize: Size(100, 60),
                  width: 88,
                  period: Duration(seconds: 4),
                ),
              ],
            ),
          ),
          for (var i = 0; i < rows.length; i++) ...[
            if (i > 0) const Divider(height: 1),
            rows[i],
          ],
        ],
      ),
    );
  }

  Widget _contactRow(
    BuildContext context,
    IconData icon,
    String title,
    String value,
    VoidCallback onTap,
  ) => ListTile(
    leading: Icon(icon, color: Theme.of(context).colorScheme.primary),
    title: Text(title, style: const TextStyle(fontWeight: FontWeight.w600)),
    subtitle: Text(value),
    trailing: Icon(title == 'Address' ? Icons.copy_rounded : Icons.open_in_new_rounded),
    onTap: onTap,
  );

  Widget _linksCard(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    return Card(
      elevation: 0,
      color: colors.surface,
      clipBehavior: Clip.antiAlias,
      shape: _cardShape(colors),
      child: Column(
        children: [
          _linkRow(
            context,
            Icons.privacy_tip_rounded,
            _text('privacy_label', 'Privacy Policy'),
            () => Navigator.of(context).push(
              MaterialPageRoute(
                builder: (_) => LegalDocumentScreen(api: widget.api, slug: 'privacy'),
              ),
            ),
          ),
          Divider(height: 1, color: colors.outlineVariant),
          _linkRow(
            context,
            Icons.description_rounded,
            _text('terms_label', 'Terms of Participation'),
            () => Navigator.of(context).push(
              MaterialPageRoute(
                builder: (_) => LegalDocumentScreen(api: widget.api, slug: 'terms'),
              ),
            ),
          ),
          if (_text('store_url', '').isNotEmpty) ...[
            Divider(height: 1, color: colors.outlineVariant),
            _linkRow(
              context,
              Icons.star_rounded,
              _text('rate_app_label', 'Rate us on the store'),
              () => _open(_text('store_url', '')),
            ),
          ],
        ],
      ),
    );
  }

  Widget _linkRow(
    BuildContext context,
    IconData icon,
    String label,
    VoidCallback onTap,
  ) => ListTile(
    leading: Icon(icon),
    title: Text(label, style: const TextStyle(fontWeight: FontWeight.w600)),
    trailing: const Icon(Icons.chevron_right_rounded),
    onTap: onTap,
  );

  Widget _footer(BuildContext context, ColorScheme colors) {
    final theme = Theme.of(context);
    final muted = theme.textTheme.bodyMedium?.copyWith(color: colors.onSurfaceVariant);
    return Column(
      children: [
        Text(
          _text('footer_copyright', '© TLstore. All rights reserved.'),
          textAlign: TextAlign.center,
          style: muted,
        ),
        const SizedBox(height: 6),
        Text(
          _text('footer_note', 'Built for people who make apps better.'),
          textAlign: TextAlign.center,
          style: muted,
        ),
        const SizedBox(height: 10),
        Container(
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 5),
          decoration: BoxDecoration(
            color: colors.primaryContainer.withValues(alpha: .5),
            borderRadius: BorderRadius.circular(99),
          ),
          child: Text(
            'Version ${_text('version', '1.0.0')}',
            style: theme.textTheme.labelMedium?.copyWith(
              color: colors.onPrimaryContainer,
              fontWeight: FontWeight.w700,
            ),
          ),
        ),
      ],
    );
  }

  IconData _socialIcon(String name) {
    final n = name.toLowerCase();
    if (n.contains('facebook')) return Icons.facebook;
    if (n.contains('instagram')) return Icons.camera_alt_rounded;
    if (n.contains('twitter') || n == 'x') return Icons.alternate_email_rounded;
    if (n.contains('youtube')) return Icons.smart_display_rounded;
    if (n.contains('linkedin')) return Icons.business_center_rounded;
    if (n.contains('tiktok')) return Icons.music_note_rounded;
    if (n.contains('whatsapp')) return Icons.chat_rounded;
    if (n.contains('telegram')) return Icons.send_rounded;
    if (n.contains('web') || n.contains('site')) return Icons.language_rounded;
    return Icons.public_rounded;
  }
}

/// Card icon that floats gently and sends out a soft ripple.
class _IconBadge extends StatelessWidget {
  const _IconBadge({required this.icon, required this.color, required this.background});

  final IconData icon;
  final Color color;
  final Color background;

  @override
  Widget build(BuildContext context) => Loop(
    period: const Duration(seconds: 3),
    builder: (context, t, child) {
      final s = math.sin(t * math.pi * 2);
      final r = Curves.easeOut.transform(t);
      return Container(
        decoration: BoxDecoration(
          borderRadius: BorderRadius.circular(16),
          boxShadow: [
            BoxShadow(color: color.withValues(alpha: .3 * (1 - r)), spreadRadius: 8 * r),
          ],
        ),
        child: Transform.rotate(angle: .06 * s, child: child),
      );
    },
    child: Container(
      width: 56,
      height: 56,
      decoration: BoxDecoration(
        color: background,
        borderRadius: BorderRadius.circular(16),
      ),
      child: Icon(icon, color: color),
    ),
  );
}

/// Ring that sweeps around a stat's icon while its number counts up.
class _SweepRing extends CustomPainter {
  _SweepRing(this.progress, this.color);

  final double progress;
  final Color color;

  @override
  void paint(Canvas canvas, Size size) {
    final rect = (Offset.zero & size).deflate(2);
    final base = Paint()
      ..style = PaintingStyle.stroke
      ..strokeWidth = 2.6
      ..strokeCap = StrokeCap.round;
    canvas.drawArc(rect, 0, math.pi * 2, false, base..color = color.withValues(alpha: .18));
    canvas.drawArc(
      rect,
      -math.pi / 2,
      math.pi * 2 * .8 * progress,
      false,
      Paint()
        ..style = PaintingStyle.stroke
        ..strokeWidth = 2.6
        ..strokeCap = StrokeCap.round
        ..color = color,
    );
  }

  @override
  bool shouldRepaint(_SweepRing old) => old.progress != progress || old.color != color;
}
