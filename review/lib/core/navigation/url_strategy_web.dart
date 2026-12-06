import 'package:flutter_web_plugins/url_strategy.dart';

/// Clean paths (`/dashboard`) instead of fragment routes (`/#/dashboard`).
void configureUrlStrategy() => usePathUrlStrategy();
