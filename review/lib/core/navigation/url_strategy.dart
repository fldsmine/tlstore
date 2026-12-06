// Browser URLs for the web build.
//
// Flutter's default web URL strategy keeps the route in the fragment
// (`/#/login`). The TL Store web app is served by Laravel from `/` for every
// path (routes/web.php, `webapp.spa`), so clean paths (`/login`, `/dashboard`)
// work — and they survive a refresh, a shared link and a visit to an external
// site. Only the web build can install a strategy, so the platform specific
// implementations live behind a conditional import, matching
// `utils/impersonation_handoff.dart`.

import 'url_strategy_stub.dart'
    if (dart.library.html) 'url_strategy_web.dart'
    as strategy;

/// Call once, before `runApp`, on every platform.
void configureUrlStrategy() => strategy.configureUrlStrategy();
