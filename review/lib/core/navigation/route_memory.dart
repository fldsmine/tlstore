import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import 'app_routes.dart';

/// Remembers the last location for the next cold start.
///
/// The web build does not need this — the address bar is the memory — but a
/// phone that is swiped away reopens at `/`, so without it the app would forget
/// that the user was in the middle of `/history` or `/vas`.
class RouteMemory {
  RouteMemory._();

  static const _storage = FlutterSecureStorage();
  static const _key = 'trustlens.last_location';

  /// Places worth reopening: sign-in, the tour and one-time hand-offs are not.
  static const _skip = <String>{
    AppRoutePaths.entry,
    AppRoutePaths.login,
    AppRoutePaths.register,
    AppRoutePaths.telegram,
  };

  /// Where a cold start should begin.
  static Future<String> restore() async {
    if (kIsWeb) return AppRoutePaths.entry;
    try {
      return sanitise(await _storage.read(key: _key));
    } catch (_) {
      return AppRoutePaths.entry;
    }
  }

  /// Record [uri] when it is a page the user would expect to come back to.
  static void remember(Uri uri) {
    if (kIsWeb) return;
    final location = sanitise(uri.toString());
    if (location == AppRoutePaths.entry) return;
    unawaited(
      _storage
          .write(key: _key, value: location)
          .catchError((Object _) {}),
    );
  }

  /// Only same-app, non-transient pages survive; anything else is `/`.
  ///
  /// Pure, so the rule can be tested without a platform channel.
  static String sanitise(String? saved) {
    final trimmed = saved?.trim();
    if (trimmed == null || trimmed.isEmpty) return AppRoutePaths.entry;

    // Only our own locations are stored (a path, never a host), so anything
    // with a scheme or an authority is not ours to reopen.
    if (!trimmed.startsWith('/') || trimmed.startsWith('//')) {
      return AppRoutePaths.entry;
    }

    final uri = Uri.tryParse(trimmed);
    if (uri == null) return AppRoutePaths.entry;

    final path = uri.path;
    if (path.isEmpty || !path.startsWith('/')) return AppRoutePaths.entry;
    if (_skip.contains(path)) return AppRoutePaths.entry;

    // Known pages only: `/legal/privacy` yes, `/ref/ABC` no (it is one-time).
    final known = AppRoutePaths.all.any(
      (route) => !route.contains(':') && route == path,
    );
    if (!known) return AppRoutePaths.entry;

    return uri.toString();
  }
}
