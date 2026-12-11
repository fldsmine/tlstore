import 'package:flutter/foundation.dart';

class ApiConfig {
  ApiConfig._();

  /// The build string reported to the API, so the console can show which
  /// version members are running. Set once at startup from the app's own
  /// version constants; empty means "do not report one".
  static String appVersion = '';

  /// Which client this is, on every request.
  ///
  /// The phone build and the web build share one API, so the server cannot tell
  /// them apart on its own — and reading the user agent only gets as far as
  /// "some Dart client". These two headers make the console's App usage report
  /// exact: android, ios, web or desktop, plus the build when one is set.
  static Map<String, String> get clientHeaders {
    final platform = kIsWeb
        ? 'web'
        : switch (defaultTargetPlatform) {
            TargetPlatform.android => 'android',
            TargetPlatform.iOS => 'ios',
            TargetPlatform.macOS ||
            TargetPlatform.windows ||
            TargetPlatform.linux => 'desktop',
            _ => 'mobile',
          };

    return <String, String>{
      'X-App-Platform': platform,
      if (appVersion.trim().isNotEmpty) 'X-App-Version': appVersion.trim(),
    };
  }

  static const String websiteBaseUrl = String.fromEnvironment(
    'BASE_URL',
    defaultValue: 'https://tlstore.org',
  );

  static const String webAppBaseUrl = String.fromEnvironment(
    'WEB_APP_URL',
    defaultValue: 'https://web.tlstore.org',
  );

  static const String baseUrl = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: 'https://tlstore.org/api/v1/',
  );

  static Uri endpoint(String path) {
    final base = Uri.parse(baseUrl.endsWith('/') ? baseUrl : '$baseUrl/');
    return base.resolve(path);
  }
  static bool useSocialLogin() {
    return false;
  }

  static bool isAppWebsiteLink(Uri uri) {
    if (uri.scheme != 'http' && uri.scheme != 'https') return false;

    final configuredHosts = <String>{
      Uri.parse(websiteBaseUrl).host.toLowerCase(),
      Uri.parse(baseUrl).host.toLowerCase(),
      Uri.parse(webAppBaseUrl).host.toLowerCase(),
    }..removeWhere((host) => host.isEmpty);

    return configuredHosts.contains(uri.host.toLowerCase());
  }
}
