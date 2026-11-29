<?php

use App\Features\System\Http\Controllers\Web\LandingPageController;
use App\Features\System\Http\Controllers\Web\LegalDocumentPageController;
use App\Features\System\Http\Controllers\Web\WellKnownController;
use App\Features\Admin\Http\Controllers\Web\AdminConsoleController;
use App\Features\Admin\Http\Controllers\Web\ModuleConsoleController;
use App\Features\Admin\Http\Controllers\Web\CampaignOrderAdminController;
use App\Features\Admin\Http\Controllers\Web\AdminAccountAdminController;
use App\Features\Admin\Http\Controllers\Web\SocialPlatformAdminController;
use App\Features\Admin\Http\Controllers\Web\ReviewCampaignAdminController;
use App\Features\Admin\Http\Controllers\Web\PaymentOptionAdminController;
use App\Features\Admin\Http\Controllers\Web\WithdrawalOptionAdminController;
use App\Features\Admin\Http\Controllers\Web\WithdrawalAdminController;
use App\Features\Admin\Http\Controllers\Web\UserAdminController;
use App\Features\Admin\Http\Controllers\Web\GatewayPaymentAdminController;
use App\Features\Admin\Http\Controllers\Web\AdminSupportTicketController;
use App\Features\Admin\Http\Controllers\Web\NotificationTemplateAdminController;
use App\Features\Admin\Http\Controllers\Web\TelegramAdminController;
use App\Features\Admin\Http\Controllers\Web\SystemSettingsController;
use App\Features\Admin\Http\Controllers\Web\EnvironmentSettingsController;
use App\Features\Support\Http\Controllers\Web\ContactController;
use App\Http\Middleware\EnsureAdminWebAccount;
use App\Services\TelegramBotUsername;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Keep common app entry links useful when the mobile app is not installed.
$webAppUrl = static fn (): string => rtrim(config('app.web_url'), '/');
$flutterWebEntry = static function () {
    $entryPoint = public_path('web/index.html');
    abort_unless(is_file($entryPoint), 404, 'Flutter web build is missing.');

    return response()->file($entryPoint, [
        'Cache-Control' => 'no-cache, no-store, must-revalidate',
    ]);
};

// App-link verification files (ERR-28). Both 404 until configured.
Route::get('/.well-known/assetlinks.json', [WellKnownController::class, 'assetLinks'])->name('well-known.assetlinks');
Route::get('/.well-known/apple-app-site-association', [WellKnownController::class, 'appleAppSiteAssociation'])->name('well-known.apple-app-site-association');

Route::get('/', function (Request $request, LandingPageController $landing) use ($webAppUrl, $flutterWebEntry) {
    $webHost = parse_url($webAppUrl(), PHP_URL_HOST);

    if ($request->getHost() === $webHost) {
        return $flutterWebEntry();
    }

    // An impersonation hand-off that reached the marketing host — an older link
    // built from APP_URL, or a hand-copied URL — belongs on the web app, which is
    // the only surface that can redeem the single-use code. Forward it there
    // instead of stranding it on a page that silently ignores the parameter.
    $code = $request->query('impersonation');

    if (is_string($code) && trim($code) !== '') {
        return redirect()->away($webAppUrl().'/?impersonation='.urlencode(trim($code)));
    }

    return $landing();
})->name('frontend');

foreach (['login', 'register'] as $appPath) {
    Route::get('/'.$appPath, function (Request $request) use ($appPath, $webAppUrl, $flutterWebEntry) {

		$webHost = parse_url($webAppUrl(), PHP_URL_HOST);
		
        if ($request->getHost() === $webHost) {
            return $flutterWebEntry();
        }

        $query = $request->getQueryString();
        $destination = $webAppUrl().'/'.$appPath;

        return redirect()->away($destination.($query ? '?'.$query : ''));
    })->name('frontend.'.$appPath);
}

// Legal pages rendered from the administrator-managed `legal_documents` table.
Route::get('/privacy', [LegalDocumentPageController::class, 'show'])
    ->defaults('slug', 'privacy')
    ->name('legal.privacy');
Route::get('/terms', [LegalDocumentPageController::class, 'show'])
    ->defaults('slug', 'terms')
    ->name('legal.terms');

Route::get('/contact', [ContactController::class, 'show'])->name('contact.show');
Route::post('/contact', [ContactController::class, 'store'])->middleware('throttle:guest-support')->name('contact.store');

Route::get('/ref/{code}', function (string $code) use ($webAppUrl) {
    abort_unless(preg_match('/^[A-Za-z0-9_-]{1,64}$/', $code) === 1, 404);

    return response()->view('referral-redirect', [
        'referralCode' => strtoupper($code),
        'appUrl' => 'tlstore://register?'.http_build_query(['ref' => strtoupper($code)]),
        'webUrl' => $webAppUrl().'/register?'.http_build_query(['ref' => strtoupper($code)]),
    ], 200, ['Cache-Control' => 'no-store, no-cache, must-revalidate']);
})->name('referral.redirect');

// Modules that have a dedicated console instead of the generic module CRUD.
$consoleResources = [
    'apps', 'ads', 'subscription-plans', 'package-addons',
    'review-templates', 'review-questions', 'app-versions', 'rank-levels',
];

Route::prefix('admin')->name('admin.')->group(function () use ($consoleResources): void {
    Route::get('/login', [AdminConsoleController::class, 'loginForm'])->name('login');
    Route::post('/login', [AdminConsoleController::class, 'login'])->middleware('throttle:admin-auth')->name('login.submit');

    Route::middleware(EnsureAdminWebAccount::class)->group(function () use ($consoleResources): void {
        Route::post('/logout', [AdminConsoleController::class, 'logout'])->name('logout');
        Route::get('/', [AdminConsoleController::class, 'dashboard'])->name('dashboard');
        Route::get('/gateway-payments', [GatewayPaymentAdminController::class, 'index'])->name('gateway-payments.index');
        Route::get('/gateway-payments/{intent}', [GatewayPaymentAdminController::class, 'show'])->whereNumber('intent')->name('gateway-payments.show');
        Route::post('/gateway-payments/{intent}/revalidate', [GatewayPaymentAdminController::class, 'revalidate'])->whereNumber('intent')->middleware('throttle:30,1')->name('gateway-payments.revalidate');
        Route::post('/gateway-payments/{intent}/decision', [GatewayPaymentAdminController::class, 'decide'])->whereNumber('intent')->middleware('throttle:30,1')->name('gateway-payments.decision');
        Route::get('/gateway-balances', [GatewayPaymentAdminController::class, 'balances'])->middleware('throttle:20,1')->name('gateway-balances.index');
        // Friendly settings console: one tab per system_settings group.
        Route::get('/settings', [SystemSettingsController::class, 'index'])->name('settings.index');
        Route::patch('/settings', [SystemSettingsController::class, 'update'])->middleware('throttle:60,1')->name('settings.update');
        // Provider credentials written straight to the deployment's .env file.
        Route::patch('/settings/api-keys', [EnvironmentSettingsController::class, 'update'])->middleware('throttle:30,1')->name('settings.environment.update');
        Route::get('/notifications', [NotificationTemplateAdminController::class, 'index'])->name('notifications.index');
        Route::patch('/notifications/settings', [NotificationTemplateAdminController::class, 'updateSettings'])->name('notifications.settings');
        Route::post('/notifications/test', [NotificationTemplateAdminController::class, 'sendTest'])->middleware('throttle:3,1')->name('notifications.test');
        Route::get('/notifications/templates/{template}/edit', [NotificationTemplateAdminController::class, 'edit'])->whereNumber('template')->name('notifications.templates.edit');
        Route::patch('/notifications/templates/{template}', [NotificationTemplateAdminController::class, 'update'])->whereNumber('template')->name('notifications.templates.update');
        // Telegram announcements, bot configuration and delivery history.
        Route::get('/telegram', [TelegramAdminController::class, 'index'])->name('telegram.index');
        Route::patch('/telegram/settings', [TelegramAdminController::class, 'updateSettings'])->middleware('throttle:30,1')->name('telegram.settings');
        Route::post('/telegram/test-connection', [TelegramAdminController::class, 'testConnection'])->middleware('throttle:6,1')->name('telegram.test-connection');
        Route::post('/telegram/test-message', [TelegramAdminController::class, 'sendTest'])->middleware('throttle:6,1')->name('telegram.test-message');
        Route::post('/telegram/messages', [TelegramAdminController::class, 'send'])->middleware('throttle:20,1')->name('telegram.send');
        Route::post('/telegram/messages/{message}/resend', [TelegramAdminController::class, 'resend'])->whereNumber('message')->middleware('throttle:20,1')->name('telegram.resend');
        Route::get('/telegram/messages/{message}/image', [TelegramAdminController::class, 'image'])->whereNumber('message')->name('telegram.image');
        Route::get('/support-tickets', [AdminSupportTicketController::class, 'index'])->name('support-tickets.index');
        Route::get('/support-tickets/{ticket}', [AdminSupportTicketController::class, 'show'])->whereNumber('ticket')->name('support-tickets.show');
        Route::post('/support-tickets/{ticket}/messages', [AdminSupportTicketController::class, 'reply'])->whereNumber('ticket')->name('support-tickets.reply');
        Route::patch('/support-tickets/{ticket}', [AdminSupportTicketController::class, 'update'])->whereNumber('ticket')->name('support-tickets.update');
        Route::get('/review-templates/{template}/versions', [AdminConsoleController::class, 'templateVersions'])->whereNumber('template')->name('review-templates.versions');
        Route::post('/review-templates/{template}/versions', [AdminConsoleController::class, 'createTemplateVersion'])->whereNumber('template')->name('review-templates.versions.store');
        Route::post('/review-templates/{template}/versions/{version}/publish', [AdminConsoleController::class, 'publishTemplateVersion'])->whereNumber('template')->whereNumber('version')->name('review-templates.versions.publish');
        Route::get('/modules/{module}/{record}/proof', [AdminConsoleController::class, 'moderationProof'])->name('modules.proof');
        Route::get('/users', [UserAdminController::class, 'index'])->name('users.index');
        Route::get('/users/{user}', [UserAdminController::class, 'show'])->whereNumber('user')->name('users.show');
        Route::get('/users/{user}/wallet', [UserAdminController::class, 'wallet'])->whereNumber('user')->name('users.wallet');
        Route::get('/users/{user}/tasks', [UserAdminController::class, 'tasks'])->whereNumber('user')->name('users.tasks');
        Route::get('/users/{user}/withdrawals', [UserAdminController::class, 'withdrawals'])->whereNumber('user')->name('users.withdrawals');
        Route::get('/users/{user}/referrals', [UserAdminController::class, 'referrals'])->whereNumber('user')->name('users.referrals');
        Route::get('/users/{user}/notifications', [UserAdminController::class, 'notifications'])->whereNumber('user')->name('users.notifications');
        Route::get('/users/{user}/activity', [UserAdminController::class, 'activity'])->whereNumber('user')->name('users.activity');
        Route::patch('/users/{user}/profile', [UserAdminController::class, 'updateProfile'])->whereNumber('user')->name('users.profile.update');
        Route::post('/users/{user}/impersonate', [UserAdminController::class, 'impersonate'])->whereNumber('user')->middleware('throttle:12,1')->name('users.impersonate');
        Route::post('/users/{user}/actions/{action}', [UserAdminController::class, 'action'])->whereNumber('user')->name('users.action');
        // Dedicated withdrawals workspace (replaces /admin/modules/withdrawal-moderation).
        Route::get('/withdrawals', [WithdrawalAdminController::class, 'index'])->name('withdrawals.index');
        Route::get('/withdrawals/data', [WithdrawalAdminController::class, 'data'])->name('withdrawals.data');
        Route::get('/withdrawals/{withdrawal}', [WithdrawalAdminController::class, 'show'])->whereNumber('withdrawal')->name('withdrawals.show');
        Route::post('/withdrawals/{withdrawal}/settle', [WithdrawalAdminController::class, 'settle'])
            ->whereNumber('withdrawal')->middleware('throttle:30,1')->name('withdrawals.settle');
        Route::get('/modules/withdrawal-moderation', fn () => redirect()->route('admin.withdrawals.index'))->name('modules.withdrawals');

        // Dedicated campaign-request workspace (replaces /admin/modules/campaign-orders).
        Route::get('/campaigns', [CampaignOrderAdminController::class, 'index'])->name('campaigns.index');
        Route::get('/campaigns/data', [CampaignOrderAdminController::class, 'data'])->name('campaigns.data');
        Route::get('/campaigns/{order}', [CampaignOrderAdminController::class, 'show'])->whereNumber('order')->name('campaigns.show');
        Route::post('/campaigns/{order}/decide', [CampaignOrderAdminController::class, 'decide'])
            ->whereNumber('order')->middleware('throttle:30,1')->name('campaigns.decide');
        Route::get('/modules/campaign-orders', fn () => redirect()->route('admin.campaigns.index'))->name('modules.campaign-orders');

        // Standalone deposit-method + withdrawal-method pages (replace the
        // generic /admin/modules/{payment-options,withdrawal-options} CRUD).
        Route::get('/payment-options', [PaymentOptionAdminController::class, 'index'])->name('payment-options.index');
        Route::get('/payment-options/data', [PaymentOptionAdminController::class, 'data'])->name('payment-options.data');
        Route::get('/payment-options/{option}', [PaymentOptionAdminController::class, 'show'])->whereNumber('option')->name('payment-options.show');
        Route::post('/payment-options', [PaymentOptionAdminController::class, 'store'])->middleware('throttle:30,1')->name('payment-options.store');
        Route::patch('/payment-options/{option}', [PaymentOptionAdminController::class, 'update'])->whereNumber('option')->name('payment-options.update');
        Route::post('/payment-options/{option}/toggle', [PaymentOptionAdminController::class, 'toggle'])->whereNumber('option')->name('payment-options.toggle');
        Route::delete('/payment-options/{option}', [PaymentOptionAdminController::class, 'destroy'])->whereNumber('option')->name('payment-options.destroy');

        Route::get('/withdrawal-options', [WithdrawalOptionAdminController::class, 'index'])->name('withdrawal-options.index');
        Route::get('/withdrawal-options/data', [WithdrawalOptionAdminController::class, 'data'])->name('withdrawal-options.data');
        Route::get('/withdrawal-options/{option}', [WithdrawalOptionAdminController::class, 'show'])->whereNumber('option')->name('withdrawal-options.show');
        Route::post('/withdrawal-options', [WithdrawalOptionAdminController::class, 'store'])->middleware('throttle:30,1')->name('withdrawal-options.store');
        Route::patch('/withdrawal-options/{option}', [WithdrawalOptionAdminController::class, 'update'])->whereNumber('option')->name('withdrawal-options.update');
        Route::post('/withdrawal-options/{option}/toggle', [WithdrawalOptionAdminController::class, 'toggle'])->whereNumber('option')->name('withdrawal-options.toggle');
        Route::delete('/withdrawal-options/{option}', [WithdrawalOptionAdminController::class, 'destroy'])->whereNumber('option')->name('withdrawal-options.destroy');

        Route::get('/modules/payment-options', fn () => redirect()->route('admin.payment-options.index'))->name('modules.payment-options');
        Route::get('/modules/payment-options/create', fn () => redirect()->route('admin.payment-options.index'))->name('modules.payment-options.create');
        Route::get('/modules/payment-options/{record}/edit', fn (string $record) => redirect()->route('admin.payment-options.index', ['edit' => $record]))
            ->whereNumber('record')->name('modules.payment-options.edit');

        Route::get('/modules/withdrawal-options', fn () => redirect()->route('admin.withdrawal-options.index'))->name('modules.withdrawal-options');
        Route::get('/modules/withdrawal-options/create', fn () => redirect()->route('admin.withdrawal-options.index'))->name('modules.withdrawal-options.create');
        Route::get('/modules/withdrawal-options/{record}/edit', fn (string $record) => redirect()->route('admin.withdrawal-options.index', ['edit' => $record]))
            ->whereNumber('record')->name('modules.withdrawal-options.edit');

        // Standalone social-platform + administrator-account pages (replace the
        // generic /admin/modules/{social-handles,admins} CRUD).
        Route::get('/social-platforms', [SocialPlatformAdminController::class, 'index'])->name('social-platforms.index');
        Route::get('/social-platforms/data', [SocialPlatformAdminController::class, 'data'])->name('social-platforms.data');
        Route::get('/social-platforms/{platform}', [SocialPlatformAdminController::class, 'show'])->whereNumber('platform')->name('social-platforms.show');
        Route::post('/social-platforms', [SocialPlatformAdminController::class, 'store'])->middleware('throttle:30,1')->name('social-platforms.store');
        Route::patch('/social-platforms/{platform}', [SocialPlatformAdminController::class, 'update'])->whereNumber('platform')->name('social-platforms.update');
        Route::post('/social-platforms/{platform}/toggle', [SocialPlatformAdminController::class, 'toggle'])->whereNumber('platform')->name('social-platforms.toggle');
        Route::delete('/social-platforms/{platform}', [SocialPlatformAdminController::class, 'destroy'])->whereNumber('platform')->name('social-platforms.destroy');

        Route::get('/admins', [AdminAccountAdminController::class, 'index'])->name('admins.index');
        Route::get('/admins/data', [AdminAccountAdminController::class, 'data'])->name('admins.data');
        Route::get('/admins/{account}', [AdminAccountAdminController::class, 'show'])->whereNumber('account')->name('admins.show');
        Route::post('/admins', [AdminAccountAdminController::class, 'store'])->middleware('throttle:20,1')->name('admins.store');
        Route::patch('/admins/{account}', [AdminAccountAdminController::class, 'update'])->whereNumber('account')->name('admins.update');
        Route::post('/admins/{account}/toggle', [AdminAccountAdminController::class, 'toggle'])->whereNumber('account')->middleware('throttle:20,1')->name('admins.toggle');
        Route::delete('/admins/{account}', [AdminAccountAdminController::class, 'destroy'])->whereNumber('account')->name('admins.destroy');

        Route::get('/modules/social-handles', fn () => redirect()->route('admin.social-platforms.index'))->name('modules.social-handles');
        Route::get('/modules/social-handles/create', fn () => redirect()->route('admin.social-platforms.index'))->name('modules.social-handles.create');
        Route::get('/modules/social-handles/{record}/edit', fn (string $record) => redirect()->route('admin.social-platforms.index', ['edit' => $record]))
            ->whereNumber('record')->name('modules.social-handles.edit');

        Route::get('/modules/admins', fn () => redirect()->route('admin.admins.index'))->name('modules.admins');
        Route::get('/modules/admins/create', fn () => redirect()->route('admin.admins.index'))->name('modules.admins.create');
        Route::get('/modules/admins/{record}/edit', fn (string $record) => redirect()->route('admin.admins.index', ['edit' => $record]))
            ->whereNumber('record')->name('modules.admins.edit');

        // Standalone review-campaign workspace (replaces the generic
        // /admin/modules/review-campaigns CRUD). Create and edit are real pages;
        // the campaign report and each review report open as AJAX dialogs.
        Route::get('/review-campaigns', [ReviewCampaignAdminController::class, 'index'])->name('review-campaigns.index');
        Route::get('/review-campaigns/data', [ReviewCampaignAdminController::class, 'data'])->name('review-campaigns.data');
        Route::get('/review-campaigns/create', [ReviewCampaignAdminController::class, 'create'])->name('review-campaigns.create');
        Route::post('/review-campaigns', [ReviewCampaignAdminController::class, 'store'])->middleware('throttle:30,1')->name('review-campaigns.store');
        Route::get('/review-campaigns/lookups/apps', [ReviewCampaignAdminController::class, 'lookupApps'])->middleware('throttle:120,1')->name('review-campaigns.lookup.apps');
        Route::get('/review-campaigns/lookups/owners', [ReviewCampaignAdminController::class, 'lookupOwners'])->middleware('throttle:120,1')->name('review-campaigns.lookup.owners');
        Route::get('/review-campaigns/{campaign}/edit', [ReviewCampaignAdminController::class, 'edit'])->whereNumber('campaign')->name('review-campaigns.edit');
        Route::patch('/review-campaigns/{campaign}', [ReviewCampaignAdminController::class, 'update'])->whereNumber('campaign')->middleware('throttle:30,1')->name('review-campaigns.update');
        Route::post('/review-campaigns/{campaign}/toggle', [ReviewCampaignAdminController::class, 'toggle'])->whereNumber('campaign')->middleware('throttle:30,1')->name('review-campaigns.toggle');
        Route::get('/review-campaigns/{campaign}/report', [ReviewCampaignAdminController::class, 'report'])->whereNumber('campaign')->name('review-campaigns.report');
        Route::get('/review-campaigns/{campaign}/reviews/{submission}', [ReviewCampaignAdminController::class, 'review'])
            ->whereNumber('campaign')->whereNumber('submission')->name('review-campaigns.review');

        Route::get('/modules/review-campaigns', fn () => redirect()->route('admin.review-campaigns.index'))->name('modules.review-campaigns');
        Route::get('/modules/review-campaigns/create', fn () => redirect()->route('admin.review-campaigns.create'))->name('modules.review-campaigns.create');
        Route::get('/modules/review-campaigns/{record}/edit', fn (string $record) => redirect()->route('admin.review-campaigns.edit', ['campaign' => $record]))
            ->whereNumber('record')->name('modules.review-campaigns.edit');

        // Dedicated module consoles (catalog, publishing, packages).
        // Every interaction is JSON; the index only renders the shell.
        Route::get('/console/{resource}', [ModuleConsoleController::class, 'index'])
            ->whereIn('resource', $consoleResources)->name('console.index');
        Route::get('/console/{resource}/data', [ModuleConsoleController::class, 'data'])
            ->whereIn('resource', $consoleResources)->name('console.data');
        Route::post('/console/{resource}', [ModuleConsoleController::class, 'store'])
            ->whereIn('resource', $consoleResources)->name('console.store');
        Route::patch('/console/{resource}/{record}', [ModuleConsoleController::class, 'update'])->whereNumber('record')
            ->whereIn('resource', $consoleResources)->name('console.update');
        Route::post('/console/{resource}/{record}/toggle', [ModuleConsoleController::class, 'toggle'])->whereNumber('record')
            ->whereIn('resource', $consoleResources)->name('console.toggle');
        Route::delete('/console/{resource}/{record}', [ModuleConsoleController::class, 'destroy'])->whereNumber('record')
            ->whereIn('resource', $consoleResources)->name('console.destroy');

        // The old generic module URLs keep working by forwarding to the consoles.
        Route::get('/modules/{resource}', fn (string $resource) => redirect()->route('admin.console.index', $resource))
            ->whereIn('resource', $consoleResources)->name('modules.console');
        Route::get('/modules/{resource}/create', fn (string $resource) => redirect()->route('admin.console.index', $resource))
            ->whereIn('resource', $consoleResources)->name('modules.console.create');

        Route::get('/modules/{module}', [AdminConsoleController::class, 'index'])->name('modules.index');
        Route::get('/modules/{module}/create', [AdminConsoleController::class, 'create'])->name('modules.create');
        Route::post('/modules/{module}', [AdminConsoleController::class, 'store'])->name('modules.store');
        Route::get('/modules/{module}/{record}/edit', [AdminConsoleController::class, 'edit'])->name('modules.edit');
        Route::patch('/modules/{module}/{record}', [AdminConsoleController::class, 'update'])->name('modules.update');
        Route::delete('/modules/{module}/{record}', [AdminConsoleController::class, 'destroy'])->name('modules.destroy');
        Route::post('/modules/{module}/{record}/actions/{action}', [AdminConsoleController::class, 'moduleAction'])->name('modules.action');
    });
});

// Hosted gateways return to this thin bridge, which reopens the mobile app.
Route::get('/payments/return', function (Request $request) {
    $intentId = filter_var($request->query('intent_id'), FILTER_VALIDATE_INT);
    abort_unless($intentId !== false && $intentId > 0, 404);

    return redirect()->away('trustlens://payment-return?intent_id='.$intentId);
})->name('payments.return');

Route::get('/auth/telegram-widget', function (Request $request, TelegramBotUsername $telegramBot) use ($webAppUrl) {
    $data = $request->validate([
        'state' => ['required', 'string', 'min:24', 'max:100', 'regex:/^[A-Za-z0-9_-]+$/'],
        'web' => ['sometimes', 'boolean'],
        'screen' => ['sometimes', 'in:login,register'],
    ]);
    $username = $telegramBot->get();
    abort_unless($username, 503, 'Telegram sign-in is not configured.');

    return response()->view('auth.telegram-widget', [
        'botUsername' => $username,
        'state' => $data['state'],
        'isWebCallback' => filter_var($data['web'] ?? false, FILTER_VALIDATE_BOOLEAN),
        'webScreen' => $data['screen'] ?? 'login',
        'webCallbackUrl' => $webAppUrl(),
    ]);
})->name('auth.telegram.widget');

Route::get('/firebase-messaging-sw.js', function () {
    $worker = public_path('web/firebase-messaging-sw.js');
    abort_unless(is_file($worker), 404, 'Firebase web messaging worker is missing.');

    return response()->file($worker, [
        'Content-Type' => 'application/javascript; charset=utf-8',
        'Service-Worker-Allowed' => '/',
        'Cache-Control' => 'no-cache, no-store, must-revalidate',
    ]);
})->name('firebase.messaging.worker');

// Local preview path while the public root displays the campaign page.
Route::get('/web-app/{path?}', $flutterWebEntry)
    ->where('path', '.*')
    ->name('webapp.local');

// On the web-app subdomain, send Flutter's client-side routes to the app.
// The bundle is stored in public/web, so its generated /web/ asset base works
// from both the subdomain root and nested routes.
Route::get('/{path}', function (Request $request) use ($webAppUrl, $flutterWebEntry) {
    $webHost = parse_url($webAppUrl(), PHP_URL_HOST);

    abort_unless($request->getHost() === $webHost, 404);

    return $flutterWebEntry();
})->where('path', '^(?!api(?:/|$)|payments/return$|auth/telegram-widget$|firebase-messaging-sw\.js$|up$|storage(?:/|$)).*')
    ->name('webapp.spa');
