import 'package:flutter_test/flutter_test.dart';
import 'package:review/core/navigation/app_routes.dart';
import 'package:review/core/navigation/route_memory.dart';

// The rules that used to live inside the boot widget are pure functions, so the
// guard can be checked without pumping the app or a browser.
void main() {
  group('signed out', () {
    test('a protected page is replaced by sign-in that remembers it', () {
      expect(
        resolveRedirect(Uri.parse('/dashboard'), isAuthenticated: false),
        '/login?next=%2Fdashboard',
      );
    });

    test('the entry screen is left alone so the intro can decide', () {
      expect(resolveRedirect(Uri.parse('/'), isAuthenticated: false), isNull);
    });

    test('the auth screens are left alone', () {
      expect(resolveRedirect(Uri.parse('/login'), isAuthenticated: false), isNull);
      expect(
        resolveRedirect(Uri.parse('/register?ref=ABC'), isAuthenticated: false),
        isNull,
      );
    });

    test('share links are left to their own route', () {
      expect(resolveRedirect(Uri.parse('/ref/ABC123'), isAuthenticated: false), isNull);
    });

    test('a sponsored task needs a session like any other page', () {
      expect(
        resolveRedirect(Uri.parse('/sponsored-tasks/12'), isAuthenticated: false),
        '/login?next=%2Fsponsored-tasks%2F12',
      );
      expect(resolveRedirect(Uri.parse('/sponsored-tasks/12'), isAuthenticated: true), isNull);
    });

    test('an unknown path becomes sign-in, not an error page', () {
      expect(
        resolveRedirect(Uri.parse('/somewhere/old'), isAuthenticated: false),
        '/login?next=%2Fsomewhere%2Fold',
      );
    });

    test('a Telegram callback gets a path of its own', () {
      expect(
        resolveRedirect(
          Uri.parse('/?telegram_callback=1&screen=register&state=abc&payload=%7B%7D'),
          isAuthenticated: false,
        ),
        '/auth/telegram?telegram_callback=1&screen=register&state=abc&payload=%7B%7D',
      );
    });

    test('the Telegram exchange itself is left alone', () {
      expect(
        resolveRedirect(
          Uri.parse('/auth/telegram?telegram_callback=1&screen=login'),
          isAuthenticated: false,
        ),
        isNull,
      );
    });
  });

  group('signed in', () {
    test('the entry screen becomes the dashboard', () {
      expect(resolveRedirect(Uri.parse('/'), isAuthenticated: true), '/dashboard');
    });

    test('sign-in and registration become the dashboard', () {
      expect(resolveRedirect(Uri.parse('/login'), isAuthenticated: true), '/dashboard');
      expect(
        resolveRedirect(Uri.parse('/register?ref=ABC'), isAuthenticated: true),
        '/dashboard',
      );
    });

    test('a remembered page wins over the dashboard', () {
      expect(
        resolveRedirect(
          Uri.parse('/login?next=%2Fref%2FABC123'),
          isAuthenticated: true,
        ),
        '/ref/ABC123',
      );
    });

    test('a guard that points back at an auth screen is ignored', () {
      expect(
        resolveRedirect(Uri.parse('/login?next=%2Flogin'), isAuthenticated: true),
        '/dashboard',
      );
    });

    test('the dashboard is left alone', () {
      expect(resolveRedirect(Uri.parse('/dashboard'), isAuthenticated: true), isNull);
    });
  });

  group('destinations', () {
    test('every path is absolute and unique', () {
      for (final path in AppRoutePaths.all) {
        expect(path.startsWith('/'), isTrue, reason: path);
      }
      expect(AppRoutePaths.all.toSet().length, AppRoutePaths.all.length);
    });

    test('a destination is protected while signed out', () {
      for (final path in <String>[
        AppRoutePaths.history,
        AppRoutePaths.vas,
        AppRoutePaths.settings,
        AppRoutePaths.mySponsoredTasks,
        AppRoutePaths.sponsoredTask,
      ]) {
        expect(
          resolveRedirect(Uri.parse(path), isAuthenticated: false),
          '/login?next=${Uri.encodeComponent(path)}',
          reason: path,
        );
      }
    });

    test('legal pages live under /legal, not on the website paths', () {
      expect(AppRoutePaths.privacy, startsWith('/legal/'));
      expect(AppRoutePaths.terms, startsWith('/legal/'));
    });
  });

  group('public pages', () {
    test('the landing page is open to visitors', () {
      expect(
        resolveRedirect(Uri.parse(AppRoutePaths.explore), isAuthenticated: false),
        isNull,
      );
    });

    test('the landing page stays put when signed in', () {
      expect(
        resolveRedirect(Uri.parse(AppRoutePaths.explore), isAuthenticated: true),
        isNull,
      );
    });
  });

  group('route memory', () {
    test('a phone reopens the page it was on', () {
      expect(RouteMemory.sanitise('/history'), '/history');
      expect(RouteMemory.sanitise('/legal/privacy'), '/legal/privacy');
      expect(RouteMemory.sanitise('/topup?intent=42'), '/topup?intent=42');
    });

    test('transient and unknown locations fall back to the entry screen', () {
      for (final saved in <String?>[
        null,
        '',
        '/',
        '/login',
        '/register',
        '/auth/telegram',
        '/ref/ABC123',
        '/not-a-page',
        'https://evil.example/history',
        'history',
      ]) {
        expect(RouteMemory.sanitise(saved), AppRoutePaths.entry, reason: '$saved');
      }
    });
  });

  group('safeNext', () {
    test('accepts same-app paths', () {
      expect(safeNext('/dashboard'), '/dashboard');
      expect(safeNext('/wallet?tab=history'), '/wallet?tab=history');
    });

    test('rejects anything else', () {
      expect(safeNext(null), isNull);
      expect(safeNext(''), isNull);
      expect(safeNext('https://evil.example/steal'), isNull);
      expect(safeNext('//evil.example/steal'), isNull);
      expect(safeNext('dashboard'), isNull);
      expect(safeNext('/login'), isNull);
      expect(safeNext('/register'), isNull);
      expect(safeNext('/auth/telegram'), isNull);
    });
  });
}
