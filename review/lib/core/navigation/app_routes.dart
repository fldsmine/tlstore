// Where the app lives, and the rules that decide which path a visit belongs to.
//
// Kept apart from `app_router.dart` so the guard is a pure library: screens can
// import it without pulling the whole route table into a test.

import 'package:flutter/widgets.dart';
import 'package:go_router/go_router.dart';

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

  /// `/ref/<code>` share links open the registration form with the code filled
  /// in.
  static const referral = '/ref/:code';

  // The dashboard's destinations. Each one is a screen the shell used to open
  // with `Navigator.push`, so the browser keeps a URL for it.
  static const apps = '/apps';
  static const ads = '/ads';
  static const tasks = '/tasks';
  static const subscriptions = '/subscriptions';
  static const vas = '/vas';
  static const topUp = '/topup';
  static const transfer = '/transfer';
  static const campaigns = '/campaigns';
  static const referrals = '/referrals';
  static const rankings = '/rankings';
  static const notifications = '/notifications';
  static const history = '/history';
  static const payout = '/payout';
  static const settings = '/settings';
  static const profile = '/profile';
  static const support = '/support';
  static const faq = '/faq';
  static const about = '/about';

  /// The member's sponsored task history: proofs still owed, proofs waiting for
  /// a verdict, and the decided ones. Reached from the dashboard strip.
  static const mySponsoredTasks = '/my-sponsored-tasks';

  /// A sponsored task page: `/sponsored-tasks/<id>`.
  ///
  /// The id is in the path so a reload or a shared link reopens the same task;
  /// the screen fetches it when the list did not hand one over.
  static const sponsoredTask = '/sponsored-tasks/:taskId';

  /// The public marketing page, shown inside the app; signed-out visitors may
  /// open it, so it is not behind the guard.
  static const explore = '/explore';
  static const privacy = '/legal/privacy';
  static const terms = '/legal/terms';

  /// Every path the router answers on, in the order they are declared.
  static const all = <String>[
    entry,
    login,
    register,
    dashboard,
    telegram,
    referral,
    apps,
    ads,
    tasks,
    subscriptions,
    vas,
    topUp,
    transfer,
    campaigns,
    referrals,
    rankings,
    notifications,
    history,
    payout,
    settings,
    profile,
    support,
    faq,
    about,
    explore,
    mySponsoredTasks,
    sponsoredTask,
    privacy,
    terms,
  ];
}

/// Move to [location] and drop whatever was opened with `Navigator.push`.
///
/// Sheets, dialogs and a few feature screens are still imperative, so a plain
/// `context.go` would leave them stacked above the new page — signing out from
/// Settings would leave Settings on screen.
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
/// Pure on purpose: it holds every rule that used to live in the boot widget,
/// so it can be reasoned about and tested without pumping the app.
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

  // Share links open registration with the code prefilled; the route rewrites
  // them, so the guard must not wrap them in a `next` first.
  if (path.startsWith('/ref/')) return null;

  // Pages a visitor may open without a session: the tour/sign-in screens and
  // the public landing page.
  const publicPaths = <String>{
    AppRoutePaths.entry,
    AppRoutePaths.login,
    AppRoutePaths.register,
    AppRoutePaths.telegram,
    AppRoutePaths.explore,
  };

  if (isAuthenticated) {
    if (path == AppRoutePaths.login || path == AppRoutePaths.register) {
      return safeNext(uri.queryParameters['next']) ?? AppRoutePaths.dashboard;
    }
    if (path == AppRoutePaths.entry) return AppRoutePaths.dashboard;

    return null;
  }

  if (publicPaths.contains(path)) return null;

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
