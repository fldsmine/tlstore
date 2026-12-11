import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:go_router/go_router.dart';

import '../../features/marketplace/presentation/listing_kind.dart';
import '../../features/vas/presentation/screens/vas_screens.dart';
import '../../screens/about_screen.dart';
import '../../screens/auth/login_screen.dart';
import '../../screens/auth/register_screen.dart';
import '../../screens/campaign_creation_screen.dart';
import '../../screens/daily_tasks_screen.dart';
import '../../screens/faq_screen.dart';
import '../../screens/frontend/landing_sreen.dart';
import '../../screens/history_screen.dart';
import '../../screens/home_screen.dart';
import '../../screens/intro_screen.dart';
import '../../screens/legal_document_screen.dart';
import '../../screens/listings_screen.dart';
import '../../screens/notifications_screen.dart';
import '../../screens/payout_screen.dart';
import '../../screens/profile_screen.dart';
import '../../screens/referrals_screen.dart';
import '../../screens/settings_screen.dart';
import '../../screens/splash_screen.dart';
import '../../screens/subscriptions_screen.dart';
import '../../screens/support_ticket_screen.dart';
import '../../screens/topup_screen.dart';
import '../../features/sponsored_tasks/presentation/screens/my_sponsored_tasks_screen.dart';
import '../../features/sponsored_tasks/presentation/screens/sponsored_task_screen.dart';
import '../../screens/user_ranking_screen.dart';
import '../../screens/wallet_transfer_screen.dart';
import '../../services/auth_api.dart';
import 'app_routes.dart';
import 'auth_session.dart';
import 'session_actions.dart';

/// Builds the one router the app runs on.
///
/// [introSeen] decides whether the first screen is the intro tour or sign-in,
/// and [notice] explains a failed administrator impersonation hand-off.
GoRouter buildAppRouter({
  required AuthSession session,
  required bool introSeen,
  String? notice,
  String initialLocation = AppRoutePaths.entry,
}) {
  // The tour is a first-run screen; visiting it again after the visitor has
  // moved on (browser back from sign-in) would be a step backwards.
  final intro = _IntroGateState(seen: introSeen);

  return GoRouter(
    initialLocation: initialLocation,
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
              context.go(AppRoutePaths.explore);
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

      // The dashboard's destinations. The shell pushes these paths, so every
      // one of them keeps a URL, survives a reload and can be opened cold.
      GoRoute(
        path: AppRoutePaths.apps,
        builder: (context, state) => _signedIn(
          session,
          (account) => ListingsScreen(
            api: session.api,
            token: account.token,
            user: account.user,
            kind: ListingKind.appReview,
            preferredCurrency: _currencyOf(session),
          ),
        ),
      ),
      GoRoute(
        path: AppRoutePaths.ads,
        builder: (context, state) => _signedIn(
          session,
          (account) => ListingsScreen(
            api: session.api,
            token: account.token,
            user: account.user,
            kind: ListingKind.adShare,
            preferredCurrency: _currencyOf(session),
          ),
        ),
      ),
      GoRoute(
        path: AppRoutePaths.tasks,
        builder: (context, state) => _signedIn(
          session,
          (account) => DailyTasksScreen(
            api: session.api,
            token: account.token,
            user: account.user,
          ),
        ),
      ),
      GoRoute(
        path: AppRoutePaths.subscriptions,
        builder: (context, state) => _signedIn(
          session,
          (account) => SubscriptionsScreen(
            api: session.api,
            token: account.token,
            user: account.user,
          ),
        ),
      ),
      GoRoute(
        path: AppRoutePaths.vas,
        builder: (context, state) => _signedIn(
          session,
          (account) => VasHomeScreen(
            api: session.api,
            token: account.token,
            currency: _currencyOf(session),
            securityPinSet: _securityPinSet(account.user),
          ),
        ),
      ),
      GoRoute(
        path: AppRoutePaths.topUp,
        builder: (context, state) => _signedIn(
          session,
          (account) => TopUpScreen(
            api: session.api,
            token: account.token,
            // A hosted gateway returns the browser to /topup?intent=<id>.
            intentId: state.uri.queryParameters['intent'],
          ),
        ),
      ),
      GoRoute(
        path: AppRoutePaths.transfer,
        builder: (context, state) => _signedIn(
          session,
          (account) =>
              WalletTransferScreen(api: session.api, token: account.token),
        ),
      ),
      GoRoute(
        path: AppRoutePaths.campaigns,
        builder: (context, state) => _signedIn(
          session,
          (account) =>
              CampaignCreationScreen(api: session.api, token: account.token),
        ),
      ),
      GoRoute(
        path: AppRoutePaths.referrals,
        builder: (context, state) => _signedIn(
          session,
          (account) => ReferralsScreen(
            api: session.api,
            token: account.token,
            user: account.user,
          ),
        ),
      ),
      GoRoute(
        path: AppRoutePaths.rankings,
        builder: (context, state) => _signedIn(
          session,
          (account) =>
              UserRankingScreen(api: session.api, token: account.token),
        ),
      ),
      GoRoute(
        path: AppRoutePaths.notifications,
        builder: (context, state) => _signedIn(
          session,
          (account) =>
              NotificationsScreen(api: session.api, token: account.token),
        ),
      ),
      GoRoute(
        path: AppRoutePaths.history,
        builder: (context, state) => _signedIn(
          session,
          (account) => HistoryScreen(api: session.api, token: account.token),
        ),
      ),
      GoRoute(
        path: AppRoutePaths.payout,
        builder: (context, state) => _signedIn(
          session,
          (account) => PayoutScreen(api: session.api, token: account.token),
        ),
      ),
      GoRoute(
        path: AppRoutePaths.settings,
        builder: (context, state) => _signedIn(
          session,
          (account) => SettingsScreen(
            api: session.api,
            token: account.token,
            user: account.user,
            onLogout: () =>
                signOutFromApp(context, api: session.api, token: account.token),
            onDeleted: () => leaveSession(context),
          ),
        ),
      ),
      GoRoute(
        path: AppRoutePaths.profile,
        builder: (context, state) => _signedIn(
          session,
          (account) => ProfileScreen(
            api: session.api,
            token: account.token,
            user: account.user,
            onLogout: () =>
                signOutFromApp(context, api: session.api, token: account.token),
            onDeleted: () => leaveSession(context),
          ),
        ),
      ),
      GoRoute(
        path: AppRoutePaths.support,
        builder: (context, state) => _signedIn(
          session,
          (account) => SupportTicketsScreen(
            api: session.api,
            token: account.token,
            user: account.user,
          ),
        ),
      ),
      GoRoute(
        path: AppRoutePaths.faq,
        builder: (context, state) => FaqScreen(api: session.api),
      ),
      GoRoute(
        path: AppRoutePaths.about,
        builder: (context, state) => AboutScreen(api: session.api),
      ),
      GoRoute(
        path: AppRoutePaths.mySponsoredTasks,
        builder: (context, state) => _signedIn(
          session,
          (account) => MySponsoredTasksScreen(
            api: session.api,
            token: account.token,
            user: account.user,
          ),
        ),
      ),
      GoRoute(
        path: AppRoutePaths.sponsoredTask,
        builder: (context, state) => _signedIn(
          session,
          (account) => SponsoredTaskScreen(
            api: session.api,
            token: account.token,
            taskId: state.pathParameters['taskId'] ?? '',
            user: account.user,
            initialTask: state.extra is Map<String, dynamic>
                ? state.extra as Map<String, dynamic>
                : null,
          ),
        ),
      ),
      GoRoute(
        path: AppRoutePaths.explore,
        builder: (context, state) => LandingScreen(
          api: session.api,
          isUser: session.result?.user ?? const <String, dynamic>{},
          token: session.token,
        ),
      ),
      GoRoute(
        path: AppRoutePaths.privacy,
        builder: (context, state) =>
            LegalDocumentScreen(api: session.api, slug: 'privacy'),
      ),
      GoRoute(
        path: AppRoutePaths.terms,
        builder: (context, state) =>
            LegalDocumentScreen(api: session.api, slug: 'terms'),
      ),

      // Unknown paths (an old bookmark, a typo) start over at the entry screen.
      GoRoute(
        path: '/:rest(.*)',
        redirect: (context, state) => AppRoutePaths.entry,
      ),
    ],
  );
}

/// Screens below the shell need the signed-in account; if it disappeared the
/// guard is about to move to `/login`, so show the splash until it does.
Widget _signedIn(AuthSession session, Widget Function(AuthResult account) build) {
  final account = session.result;
  if (account == null) return const SplashScreen();

  return build(account);
}

/// The currency the shell would have used for the same screen.
String _currencyOf(AuthSession session) {
  final preferred = session.api.preferredCurrency;
  if (preferred.isNotEmpty) return preferred.toUpperCase();

  final fromUser = session.result?.user['preferred_currency']?.toString();
  if (fromUser != null && fromUser.isNotEmpty) return fromUser.toUpperCase();

  return 'USD';
}

/// The API answers booleans as bool, 1 or "1" depending on the endpoint.
bool _securityPinSet(Map<String, dynamic> user) =>
    user['security_pin_set'] == true ||
    user['security_pin_set'] == 1 ||
    user['security_pin_set'] == '1' ||
    user['has_security_pin'] == true ||
    user['has_security_pin'] == 1 ||
    user['has_security_pin'] == '1';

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
