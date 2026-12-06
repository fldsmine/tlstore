import 'package:flutter/foundation.dart';

import '../../services/auth_api.dart';

/// The account the router and every auth screen share.
///
/// The API client lives here as well so the routed pages (`/dashboard`) and the
/// screens that sign a user in talk to the same client. Kept as a singleton in
/// the same style as `AppThemeController.instance` and
/// `PushNotificationService.instance`, which avoids threading it through the
/// screens that are still opened with `Navigator.push`.
class AuthSession extends ChangeNotifier {
  AuthSession._();

  static final AuthSession instance = AuthSession._();

  final AuthApi api = AuthApi();

  AuthResult? _result;

  AuthResult? get result => _result;

  bool get isAuthenticated => _result != null;

  String? get token => _result?.token;

  /// Adopt the account a screen just signed in (or restored at boot).
  ///
  /// Listening routers re-evaluate their redirect, which is what moves the
  /// browser from `/login` or `/register` to `/dashboard` and back.
  void signIn(AuthResult result) {
    _result = result;
    notifyListeners();
  }

  /// Replace the account snapshot (a dashboard refresh, a saved withdrawal
  /// PIN, a changed email). Routed screens build from this, so it must not go
  /// stale behind the shell's own copy.
  void updateUser(Map<String, dynamic> user) {
    final current = _result;
    if (current == null) return;
    _result = AuthResult(
      token: current.token,
      user: user,
      challengeToken: current.challengeToken,
    );
    notifyListeners();
  }

  /// Drop the account. The guard sends the next build to `/login`.
  void signOut() {
    if (_result == null) return;
    _result = null;
    notifyListeners();
  }
}
