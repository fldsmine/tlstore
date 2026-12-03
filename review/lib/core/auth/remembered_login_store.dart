import 'package:flutter_secure_storage/flutter_secure_storage.dart';

/// Sign-in details saved by the "Remember me" box on the login screen.
class RememberedLogin {
  const RememberedLogin({required this.identifier, required this.password});

  final String identifier;
  final String password;
}

/// Persists the last successful email/username sign-in so the login form can
/// prefill it.
///
/// Opt-in only: nothing is written unless the administrator's own user ticks
/// "Remember me", the credentials go into the platform keystore
/// (Keychain on iOS, EncryptedSharedPreferences on Android, WebCrypto-backed
/// storage on the web), and clearing the box wipes them again.
class RememberedLoginStore {
  RememberedLoginStore._();

  static const _storage = FlutterSecureStorage();
  static const _identifierKey = 'trustlens.auth.remember.identifier';
  static const _passwordKey = 'trustlens.auth.remember.password';

  /// The saved credentials, or null when the box was never ticked (or was
  /// cleared since).
  static Future<RememberedLogin?> load() async {
    final identifier = (await _storage.read(key: _identifierKey))?.trim();
    final password = await _storage.read(key: _passwordKey);
    if (identifier == null || identifier.isEmpty) {
      return null;
    }
    if (password == null || password.isEmpty) {
      return null;
    }

    return RememberedLogin(identifier: identifier, password: password);
  }

  static Future<void> save({
    required String identifier,
    required String password,
  }) async {
    final trimmed = identifier.trim();
    if (trimmed.isEmpty || password.isEmpty) {
      await clear();
      return;
    }
    await _storage.write(key: _identifierKey, value: trimmed);
    await _storage.write(key: _passwordKey, value: password);
  }

  static Future<void> clear() async {
    await _storage.delete(key: _identifierKey);
    await _storage.delete(key: _passwordKey);
  }
}
