import 'dart:async';

import 'package:app_links/app_links.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:go_router/go_router.dart';

import 'config/api_config.dart';
import 'core/links/referral_link.dart';
import 'core/navigation/app_router.dart';
import 'core/navigation/app_routes.dart';
import 'core/navigation/auth_session.dart';
import 'core/navigation/route_memory.dart';
import 'core/navigation/url_strategy.dart';
import 'core/theme/app_theme.dart';
import 'core/theme/app_theme_controller.dart';
import 'core/update/update_gate.dart';
import 'core/update/update_service.dart';
import 'screens/splash_screen.dart';
import 'services/auth_api.dart';
import 'services/push_notification_service.dart';
import 'utils/impersonation_handoff.dart';

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  // Told to the API with every request, so the console's App usage report can
  // name the build a member is running (see ApiConfig.clientHeaders).
  ApiConfig.appVersion = '$appVersionName+$appBuildNumber';
  // Install clean web paths before the first route is read, so the browser
  // address matches the screen from the very first frame.
  configureUrlStrategy();
  runApp(const TrustLensApp());
}

/// What the first screen needs, resolved once before the router is created.
class _Boot {
  const _Boot({
    required this.introSeen,
    this.notice,
    this.startLocation = AppRoutePaths.entry,
  });

  final bool introSeen;

  /// Where to open: `/` on the web (the address bar decides), the last page on
  /// a phone that was closed mid-flow.
  final String startLocation;

  /// Why an administrator impersonation hand-off failed, if it did.
  final String? notice;
}

class TrustLensApp extends StatefulWidget {
  const TrustLensApp({super.key});

  @override
  State<TrustLensApp> createState() => _TrustLensAppState();
}

class _TrustLensAppState extends State<TrustLensApp> {
  static const _storage = FlutterSecureStorage();

  final _updates = UpdateController.instance;
  final _appLinks = AppLinks();
  final _session = AuthSession.instance;
  late final Future<_Boot> _boot = _loadBoot();

  StreamSubscription<Uri>? _appLinkSubscription;
  GoRouter? _router;
  Uri? _pendingLink;
  String? _lastHandledLink;
  bool _routeMemoryAttached = false;
  bool _restoredRoutePushScheduled = false;
  String? _restoredRouteToPush;

  @override
  void initState() {
    super.initState();
    _appLinkSubscription = _appLinks.uriLinkStream.listen(
      _queueLink,
      onError: (Object _) {},
    );
    if (kIsWeb) {
      final uri = Uri.base;
      if (_isRoutableLink(uri)) _queueLink(uri);
    }
    unawaited(
      _appLinks
          .getInitialLink()
          .then((uri) {
            if (uri != null) _queueLink(uri);
          })
          .catchError((Object _) {}),
    );
    WidgetsBinding.instance.addPostFrameCallback((_) {
      unawaited(AppThemeController.instance.initialize());
      unawaited(PushNotificationService.instance.initialize());
      unawaited(_updates.check(force: false));
    });
  }

  @override
  void dispose() {
    _appLinkSubscription?.cancel();
    _router?.routerDelegate.removeListener(_rememberRoute);
    super.dispose();
  }

  Future<_Boot> _loadBoot() async {
    final notice = await _redeemImpersonationIfPresent();
    final values = await Future.wait<Object?>([
      _session.api.restoreSession(),
      _storage.read(key: 'trustlens.intro_seen'),
      RouteMemory.restore(),
    ]);
    final restored = values[0] as AuthResult?;
    if (restored != null) _session.signIn(restored);

    return _Boot(
      introSeen: values[1] == 'true',
      notice: notice,
      startLocation: values[2] as String? ?? AppRoutePaths.entry,
    );
  }

  /// An administrator can open the web app with `?impersonation=<code>`; the
  /// code is redeemed exactly once and removed from the address bar.
  Future<String?> _redeemImpersonationIfPresent() async {
    final code = impersonationCodeFromUrl();
    if (code == null) return null;

    String? notice;
    try {
      await _session.api.redeemImpersonation(code);
    } on AuthException catch (error) {
      notice = error.message;
    } catch (_) {
      notice =
          'The impersonation link could not be redeemed. Ask the administrator for a new one.';
    } finally {
      clearImpersonationCode();
    }

    return notice;
  }

  /// Keep the last page on disk so a phone that is closed mid-flow opens where
  /// the user left off. The web build reads its address bar instead.
  void _attachRouteMemory(GoRouter router) {
    if (_routeMemoryAttached) return;
    _routeMemoryAttached = true;
    router.routerDelegate.addListener(_rememberRoute);
  }

  void _rememberRoute() {
    final router = _router;
    if (router == null) return;
    RouteMemory.remember(router.state.uri);
  }

  /// Links that belong to a screen: Telegram hand-offs and referral shares.
  bool _isRoutableLink(Uri uri) =>
      uri.queryParameters['telegram_callback'] == '1' ||
      ReferralLink.isRegistrationLink(uri);

  void _queueLink(Uri uri) {
    if (_lastHandledLink == uri.toString()) return;
    _lastHandledLink = uri.toString();
    _pendingLink = uri;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) _flushLink();
    });
  }

  /// Applying a link needs the router, which does not exist until the session
  /// has been restored, so links wait for the first frame that has one.
  void _flushLink() {
    final router = _router;
    final uri = _pendingLink;
    if (router == null || uri == null) return;
    _pendingLink = null;

    if (uri.queryParameters['telegram_callback'] == '1') {
      router.go(
        Uri(
          path: AppRoutePaths.telegram,
          queryParameters: uri.queryParameters,
        ).toString(),
      );
      return;
    }

    if (ReferralLink.isRegistrationLink(uri)) {
      final code = ReferralLink.codeFrom(uri);
      router.go(
        Uri(
          path: AppRoutePaths.register,
          queryParameters: code == null
              ? null
              : <String, String>{'ref': code},
        ).toString(),
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    return AnimatedBuilder(
      animation: AppThemeController.instance,
      builder: (context, _) => FutureBuilder<_Boot>(
        future: _boot,
        builder: (context, snapshot) {
          // A failed restore must not strand the splash screen: fall back to a
          // signed-out boot, which the router sends to the intro or sign-in.
          final boot =
              snapshot.data ??
              (snapshot.hasError ? const _Boot(introSeen: true) : null);
          final theme = AppTheme.light();
          final darkTheme = AppTheme.dark();
          final mode = AppThemeController.instance.mode;

          if (boot == null) {
            return MaterialApp(
              title: 'TLstore',
              debugShowCheckedModeBanner: false,
              theme: theme,
              darkTheme: darkTheme,
              themeMode: mode,
              home: const SplashScreen(),
            );
          }

          if (_router == null) {
            final restoreAboveDashboard = !kIsWeb &&
                _session.isAuthenticated &&
                boot.startLocation != AppRoutePaths.entry &&
                boot.startLocation != AppRoutePaths.dashboard;

            _router = buildAppRouter(
              session: _session,
              introSeen: boot.introSeen,
              notice: boot.notice,
              // A restored page needs the dashboard underneath it so its
              // leading/back action can return somewhere useful after a cold
              // start. Web routes continue to come from the browser URL.
              initialLocation: restoreAboveDashboard
                  ? AppRoutePaths.dashboard
                  : boot.startLocation,
            );

            if (restoreAboveDashboard) {
              _restoredRouteToPush = boot.startLocation;
            }
          }

          final router = _router!;

          final restoredLocation = _restoredRouteToPush;
          if (restoredLocation != null) {
            if (!_restoredRoutePushScheduled) {
              _restoredRoutePushScheduled = true;
              WidgetsBinding.instance.addPostFrameCallback((_) {
                if (!mounted || !identical(_router, router)) return;

                _restoredRouteToPush = null;
                router.push<void>(restoredLocation);
                _attachRouteMemory(router);
                _rememberRoute();
              });
            }
          } else {
            _attachRouteMemory(router);
          }
          if (_pendingLink != null) {
            WidgetsBinding.instance.addPostFrameCallback((_) {
              if (mounted) _flushLink();
            });
          }

          return MaterialApp.router(
            title: 'TLstore',
            debugShowCheckedModeBanner: false,
            theme: theme,
            darkTheme: darkTheme,
            themeMode: mode,
            routerConfig: router,
            builder: (context, child) => UpdateGate(
              controller: _updates,
              child: child ?? const SizedBox.shrink(),
            ),
          );
        },
      ),
    );
  }
}
