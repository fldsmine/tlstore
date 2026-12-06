import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:go_router/go_router.dart';

import '../../screens/auth/login_screen.dart';
import '../../screens/auth/register_screen.dart';
import '../../screens/frontend/landing_sreen.dart';
import '../../screens/home_screen.dart';
import '../../screens/intro_screen.dart';
import '../../screens/splash_screen.dart';
import 'auth_session.dart';

/// The paths the TL Store app owns.
///
/// Laravel serves the Flutter entry page for every path on the web app host
/// (`routes/web.php`, `webapp.spa`), so these are real browser URLs: a refresh,
/// a bookmark, a shared link or a return from an external tab all land on the
/// same screen.
abstract final class AppRoutePaths {
  static const entry = '/';
  static const login = '/login';
  static const register = '/register';
  static const dashboard = '/dashboard';

  /// Telegram sign-in hand-off. `?screen=register` picks the registration form,
  /// anything else the sign-in form; `state` and `payload` are read by the
  /// screen itself.
  static const telegram = '/auth/telegram';

  /// `/{ref}/<code>` share links open the registration form with the code
  /// filled in.
  static const referral = '/ref/:code';
}

/// Builds the one router the app runs on.
///
/// [introSeen] decides whether the first screen is the intro tour or sign-in,
/// and [notice] explains a failed administrator impersonation hand-off.
GoRouter buildAppRouter({
  required AuthSession session,
  required bool introSeen,
  String? notice,
}) {
  // The tour is a first-run screen; visiting it again after the visitor has
  // moved on (browser back from sign-in) would be a step backwards.
  final intro = _IntroGateState(seen: introSeen);

  return GoRouter(
    initialLocation: AppRoutePaths.entry,
    refreshListenable: session,
    redirect: (context, state) =>
        resolveRedirect(state.uri, isAuthenticated: session.isAuthenticated),
    routes: <RouteBase>[
      GoRoute(
        path: AppRoutePaths.entry,
        builder: (context, state) {
          if (intro.seen) return LoginScreen(notice: notice);

          return IntroScreen(
            onLogin: () {
              intro.markSeen();
              context.go(AppRoutePaths.login);
            },
            onRegister: () {
              intro.markSeen();
              context.go(AppRoutePaths.register);
            },
            onExplore: () {
              intro.markSeen();
              Navigator.of(context).push(
                MaterialPageRoute<void>(
                  builder: (_) => LandingScreen(api: session.api),
                ),
              );
            },
          );
        },
      ),
      GoRoute(
        path: AppRoutePaths.login,
        builder: (context, state) => LoginScreen(
          notice: notice,
          next: safeNext(state.uri.queryParameters['next']),
        ),
      ),
      GoRoute(
        path: AppRoutePaths.register,
        builder: (context, state) => RegisterScreen(
          next: safeNext(state.uri.queryParameters['next']),
          initialReferralCode: state.uri.queryParameters['ref'],
        ),
      ),
      GoRoute(
        path: AppRoutePaths.referral,
        redirect: (context, state) => Uri(
          path: AppRoutePaths.register,
          queryParameters: <String, String>{
            'ref': state.pathParameters['code'] ?? '',
          },
        ).toString(),
      ),
      GoRoute(
        path: AppRoutePaths.telegram,
        builder: (context, state) =>
            state.uri.queryParameters['screen'] == 'register'
            ? const RegisterScreen()
            : const LoginScreen(),
      ),
      GoRoute(
        path: AppRoutePaths.dashboard,
        builder: (context, state) {
          final result = session.result;
          if (result == null) return const SplashScreen();

          // The token is the key: switching accounts (leaving an impersonation
          // session) must build a fresh dashboard, not reuse the old state.
          return HomeScreen(
            key: ValueKey<String>(result.token),
            result: result,
            api: session.api,
          );
        },
      ),
      // Unknown paths (an old bookmark, a typo) start over at the entry screen.
      GoRoute(
        path: '/:rest(.*)',
        redirect: (context, state) => AppRoutePaths.entry,
      ),
    ],
  );
}

/// Move to [location] and drop whatever was opened with `Navigator.push`.
///
/// Feature screens, sheets and dialogs are still imperative (phase 2 turns them
/// into routes), so a plain `context.go` would leave them stacked above the new
/// page — signing out from Settings would leave Settings on screen.
void goAndClearStack(BuildContext context, String location) {
  final router = GoRouter.of(context);
  final navigator = Navigator.of(context);
  if (navigator.canPop()) {
    navigator.popUntil((route) => route.isFirst);
  }
  router.go(location);
}

/// Where [uri] must really go, or `null` to leave it alone.
///
/// Pure on purpose: it holds every rule that used to live in the widget tree
/// (`_SessionGate`), so it can be reasoned about and tested without pumping the
/// app.
String? resolveRedirect(Uri uri, {required bool isAuthenticated}) {
  final path = uri.path.isEmpty ? AppRoutePaths.entry : uri.path;

  // Telegram hands the browser back to `{web}?telegram_callback=1&…`. Give the
  // exchange a path of its own so a reload repeats the callback instead of
  // replaying whichever screen the browser happened to be on.
  final telegramQuery = telegramQueryFor(uri);
  if (telegramQuery != null && path != AppRoutePaths.telegram) {
    return Uri(
      path: AppRoutePaths.telegram,
      queryParameters: telegramQuery,
    ).toString();
  }

  // Share links open registration with the code prefilled; the route below
  // rewrites them, so the guard must not wrap them in a `next` first.
  if (path.startsWith('/ref/')) return null;

  final onAuthScreen =
      path == AppRoutePaths.login ||
      path == AppRoutePaths.register ||
      path == AppRoutePaths.telegram;

  if (isAuthenticated) {
    if (path == AppRoutePaths.login || path == AppRoutePaths.register) {
      return safeNext(uri.queryParameters['next']) ?? AppRoutePaths.dashboard;
    }
    if (path == AppRoutePaths.entry) return AppRoutePaths.dashboard;

    return null;
  }

  if (onAuthScreen) return null;

  return loginLocationFor(uri);
}

/// The Telegram parameters when [uri] is a Telegram web callback.
Map<String, String>? telegramQueryFor(Uri uri) =>
    uri.queryParameters['telegram_callback'] == '1'
    ? uri.queryParameters
    : null;

/// `next` from a query string, when it is safe to send a user there.
///
/// Only same-app, absolute paths are accepted: an open redirect through
/// `?next=https://evil.example` must never work, and sending a signed-in user
/// back to an auth screen would loop.
String? safeNext(String? value) {
  final candidate = value?.trim();
  if (candidate == null || candidate.isEmpty) return null;
  if (!candidate.startsWith('/') || candidate.startsWith('//')) return null;

  final path = Uri.tryParse(candidate)?.path ?? '';
  if (path.isEmpty) return null;
  if (path == AppRoutePaths.login ||
      path == AppRoutePaths.register ||
      path == AppRoutePaths.telegram) {
    return null;
  }

  return candidate;
}

/// The sign-in URL that remembers where the visitor was trying to go.
String loginLocationFor(Uri uri) {
  final path = uri.path.isEmpty ? AppRoutePaths.entry : uri.path;
  final next = path == AppRoutePaths.entry ? null : uri.toString();

  return Uri(
    path: AppRoutePaths.login,
    queryParameters: next == null ? null : <String, String>{'next': next},
  ).toString();
}

/// Remembers, for the lifetime of the router, that the intro tour was left.
class _IntroGateState {
  _IntroGateState({required this.seen});

  static const _storage = FlutterSecureStorage();

  bool seen;

  void markSeen() {
    if (seen) return;
    seen = true;
    unawaited(
      _storage.write(key: 'trustlens.intro_seen', value: 'true').catchError((
        Object _,
      ) {}),
    );
  }
}
