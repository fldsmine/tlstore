<?php

use App\Features\System\Http\Controllers\Web\DownloadController;
use App\Features\System\Http\Controllers\Web\LandingPageController;
use App\Features\System\Http\Controllers\Web\LegalDocumentPageController;
use App\Features\System\Http\Controllers\Web\WellKnownController;
use App\Features\Admin\Http\Controllers\Web\AdminConsoleController;
use App\Features\Admin\Http\Controllers\Web\AppUsageAdminController;
use App\Features\Admin\Http\Controllers\Web\ModuleConsoleController;
use App\Features\Admin\Http\Controllers\Web\CampaignOrderAdminController;
use App\Features\Admin\Http\Controllers\Web\AdminAccountAdminController;
use App\Features\Admin\Http\Controllers\Web\SocialPlatformAdminController;
use App\Features\Admin\Http\Controllers\Web\ReviewCampaignAdminController;
use App\Features\Admin\Http\Controllers\Web\SubscriptionGroupAdminController;
use App\Features\Admin\Http\Controllers\Web\DepositModerationController;
use App\Features\Admin\Http\Controllers\Web\ReviewModerationController;
use App\Features\Admin\Http\Controllers\Web\AdShareModerationController;
use App\Features\Admin\Http\Controllers\Web\ExchangeRateAdminController;
use App\Features\Admin\Http\Controllers\Web\AppListingGeneratorController;
use App\Features\Admin\Http\Controllers\Web\HolidayAdminController;
use App\Features\Admin\Http\Controllers\Web\PaymentOptionAdminController;
use App\Features\Admin\Http\Controllers\Web\WithdrawalOptionAdminController;
use App\Features\Admin\Http\Controllers\Web\WithdrawalAdminController;
use App\Features\Admin\Http\Controllers\Web\UserAdminController;
use App\Features\Admin\Http\Controllers\Web\GatewayPaymentAdminController;
use App\Features\Admin\Http\Controllers\Web\AdminSupportTicketController;
use App\Features\Admin\Http\Controllers\Web\NotificationTemplateAdminController;
use App\Features\Admin\Http\Controllers\Web\EmailTemplateAdminController;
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

    // `no-cache` revalidates on every load but still lets the browser keep the
    // document in its back/forward cache. `no-store` (what this used to send)
    // opts out of that cache, so returning from an external tab — a social
    // follow, a gateway checkout — reloaded the app and lost the page the user
    // was on. The bundle files keep their no-store headers.
    return response()->file($entryPoint, [
        'Cache-Control' => 'no-cache, must-revalidate',
    ]);
};

// The bundle's own files, for web hosts whose document root is still Laravel's
// `public` folder. `index.html` uses base `/`, so the app asks for
// `/main.dart.js`, `/flutter_bootstrap.js`, `/assets/...` — none of which exist
// at that path. Answering those with the app shell is a blank page (the browser
// is handed HTML where it expects JavaScript), so serve the real file out of
// `public/web` and let `$flutterWebEntry` handle routes. Pointing the web
// vhost's document root at `public/web` (review/WEB_DEPLOYMENT.md) skips this.
$flutterWebAsset = static function (Request $request): ?Symfony\Component\HttpFoundation\BinaryFileResponse {
    static $root = null;
    $root ??= realpath(public_path('web'));

    $relative = ltrim($request->path(), '/');

    if ($root === false || $relative === '') {
        return null;
    }

    $file = realpath($root.DIRECTORY_SEPARATOR.$relative);

    if ($file === false || ! is_file($file) || ! str_starts_with($file, $root.DIRECTORY_SEPARATOR)) {
        return null;
    }

    // Only the things a Flutter build actually ships. Anything else in the
    // folder (the service-worker template, a stray export) stays unreachable.
    $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));

    if (! in_array($extension, [
        'css', 'data', 'eot', 'gif', 'html', 'ico', 'jpeg', 'jpg', 'js', 'json',
        'map', 'mem', 'otf', 'png', 'svg', 'ttf', 'txt', 'wasm', 'webp', 'woff',
        'woff2',
    ], true)) {
        return null;
    }

    return response()->file($file, ['Cache-Control' => 'no-cache, must-revalidate']);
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

// One stable link for the app: serves the uploaded APK on Android and forwards
// iOS to the App Store, falling back to the store listing when no build is up.
Route::get('/download/{platform?}', [DownloadController::class, 'show'])
    ->whereIn('platform', ['android', 'ios'])
    ->name('download.show');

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
    'apps', 'ads', 'sponsored-tasks', 'sponsored-submissions', 'subscription-plans',
    'package-addons', 'review-templates', 'review-questions', 'app-versions', 'rank-levels',
];

// The path comes from ADMIN_PATH (config('admin.path')) so a deployment can move
// the console; the route names stay `admin.*`.
Route::prefix(config('admin.path'))->name('admin.')->group(function () use ($consoleResources): void {
    Route::get('/login', [AdminConsoleController::class, 'loginForm'])->name('login');
    Route::post('/login', [AdminConsoleController::class, 'login'])->middleware('throttle:admin-auth')->name('login.submit');

    Route::middleware(EnsureAdminWebAccount::class)->group(function () use ($consoleResources): void {
        Route::post('/logout', [AdminConsoleController::class, 'logout'])->name('logout');
        Route::get('/', [AdminConsoleController::class, 'dashboard'])->name('dashboard');
        // App usage: mobile vs web, active members, sign-ins, devices. Read-only,
        // filtered by `?days=` and `?platform=` so it can be linked from the
        // overview and bookmarked.
        Route::get('/app-usage', [AppUsageAdminController::class, 'index'])
            ->middleware('admin.role:app-usage')->name('app-usage.index');
        Route::get('/gateway-payments', [GatewayPaymentAdminController::class, 'index'])->middleware('admin.role:gateway-payments')->name('gateway-payments.index');
        Route::get('/gateway-payments/{intent}', [GatewayPaymentAdminController::class, 'show'])->whereNumber('intent')->middleware('admin.role:gateway-payments')->name('gateway-payments.show');
        Route::post('/gateway-payments/{intent}/revalidate', [GatewayPaymentAdminController::class, 'revalidate'])->whereNumber('intent')->middleware('throttle:30,1')->middleware('admin.role:gateway-payments')->name('gateway-payments.revalidate');
        Route::post('/gateway-payments/{intent}/decision', [GatewayPaymentAdminController::class, 'decide'])->whereNumber('intent')->middleware('throttle:30,1')->middleware('admin.role:gateway-payments')->name('gateway-payments.decision');
        Route::get('/gateway-balances', [GatewayPaymentAdminController::class, 'balances'])->middleware('throttle:20,1')->middleware('admin.role:gateway-balances')->name('gateway-balances.index');
        // Friendly settings console: one tab per system_settings group.
        Route::get('/settings', [SystemSettingsController::class, 'index'])->middleware('admin.role:settings')->name('settings.index');
        Route::patch('/settings', [SystemSettingsController::class, 'update'])->middleware('throttle:60,1')->middleware('admin.role:settings')->name('settings.update');
        // Provider credentials written straight to the deployment's .env file.
        Route::patch('/settings/api-keys', [EnvironmentSettingsController::class, 'update'])->middleware('throttle:30,1')->middleware('admin.role:settings.api-keys')->name('settings.environment.update');
        Route::get('/notifications', [NotificationTemplateAdminController::class, 'index'])->middleware('admin.role:notifications')->name('notifications.index');
        Route::patch('/notifications/settings', [NotificationTemplateAdminController::class, 'updateSettings'])->middleware('admin.role:notifications')->name('notifications.settings');
        Route::post('/notifications/test', [NotificationTemplateAdminController::class, 'sendTest'])->middleware('throttle:3,1')->middleware('admin.role:notifications')->name('notifications.test');
        Route::post('/notifications/push-test', [NotificationTemplateAdminController::class, 'sendTestPush'])->middleware('throttle:6,1')->middleware('admin.role:notifications')->name('notifications.push-test');
        // The shared header, prompt and footer wrapped around every template body.
        Route::get('/notifications/email-template', [EmailTemplateAdminController::class, 'index'])->middleware('admin.role:notifications')->name('notifications.email-template');
        Route::patch('/notifications/email-template', [EmailTemplateAdminController::class, 'update'])->middleware('throttle:30,1')->middleware('admin.role:notifications')->name('notifications.email-template.update');
        Route::get('/notifications/email-template/preview', [EmailTemplateAdminController::class, 'preview'])->middleware('admin.role:notifications')->name('notifications.email-template.preview');
        // The layout form spoofs PATCH, so the unsaved preview accepts both verbs.
        Route::match(['post', 'patch'], '/notifications/email-template/preview', [EmailTemplateAdminController::class, 'previewChanges'])->middleware('throttle:20,1')->middleware('admin.role:notifications')->name('notifications.email-template.preview-changes');
        Route::get('/notifications/templates/{template}/edit', [NotificationTemplateAdminController::class, 'edit'])->whereNumber('template')->middleware('admin.role:notifications')->name('notifications.templates.edit');
        Route::patch('/notifications/templates/{template}', [NotificationTemplateAdminController::class, 'update'])->whereNumber('template')->middleware('admin.role:notifications')->name('notifications.templates.update');
        // Telegram announcements, bot configuration and delivery history.
        Route::get('/telegram', [TelegramAdminController::class, 'index'])->middleware('admin.role:telegram')->name('telegram.index');
        Route::patch('/telegram/settings', [TelegramAdminController::class, 'updateSettings'])->middleware('throttle:30,1')->middleware('admin.role:telegram')->name('telegram.settings');
        Route::post('/telegram/test-connection', [TelegramAdminController::class, 'testConnection'])->middleware('throttle:6,1')->middleware('admin.role:telegram')->name('telegram.test-connection');
        Route::post('/telegram/test-message', [TelegramAdminController::class, 'sendTest'])->middleware('throttle:6,1')->middleware('admin.role:telegram')->name('telegram.test-message');
        Route::post('/telegram/messages', [TelegramAdminController::class, 'send'])->middleware('throttle:20,1')->middleware('admin.role:telegram')->name('telegram.send');
        Route::post('/telegram/messages/{message}/resend', [TelegramAdminController::class, 'resend'])->whereNumber('message')->middleware('throttle:20,1')->middleware('admin.role:telegram')->name('telegram.resend');
        Route::get('/telegram/messages/{message}/image', [TelegramAdminController::class, 'image'])->whereNumber('message')->middleware('admin.role:telegram')->name('telegram.image');
        Route::get('/support-tickets', [AdminSupportTicketController::class, 'index'])->middleware('admin.role:support')->name('support-tickets.index');
        Route::get('/support-tickets/{ticket}', [AdminSupportTicketController::class, 'show'])->whereNumber('ticket')->middleware('admin.role:support')->name('support-tickets.show');
        Route::post('/support-tickets/{ticket}/messages', [AdminSupportTicketController::class, 'reply'])->whereNumber('ticket')->middleware('admin.role:support')->name('support-tickets.reply');
        Route::patch('/support-tickets/{ticket}', [AdminSupportTicketController::class, 'update'])->whereNumber('ticket')->middleware('admin.role:support')->name('support-tickets.update');
        Route::get('/review-templates/{template}/versions', [AdminConsoleController::class, 'templateVersions'])->whereNumber('template')->middleware('admin.role:content')->name('review-templates.versions');
        Route::post('/review-templates/{template}/versions', [AdminConsoleController::class, 'createTemplateVersion'])->whereNumber('template')->middleware('admin.role:content')->name('review-templates.versions.store');
        Route::post('/review-templates/{template}/versions/{version}/publish', [AdminConsoleController::class, 'publishTemplateVersion'])->whereNumber('template')->whereNumber('version')->middleware('admin.role:content')->name('review-templates.versions.publish');
        Route::get('/users', [UserAdminController::class, 'index'])->middleware('admin.role:users')->name('users.index');
        Route::get('/users/data', [UserAdminController::class, 'data'])->middleware('admin.role:users')->name('users.data');
        Route::get('/users/{user}/panel/{tab}', [UserAdminController::class, 'panel'])->whereNumber('user')
            ->whereIn('tab', ['overview', 'wallet', 'tasks', 'withdrawals', 'referrals', 'notifications', 'activity'])
            ->middleware('admin.role:users')->name('users.panel');
        Route::get('/users/{user}', [UserAdminController::class, 'show'])->whereNumber('user')->middleware('admin.role:users')->name('users.show');
        Route::get('/users/{user}/wallet', [UserAdminController::class, 'wallet'])->whereNumber('user')->middleware('admin.role:users')->name('users.wallet');
        Route::get('/users/{user}/tasks', [UserAdminController::class, 'tasks'])->whereNumber('user')->middleware('admin.role:users')->name('users.tasks');
        Route::get('/users/{user}/withdrawals', [UserAdminController::class, 'withdrawals'])->whereNumber('user')->middleware('admin.role:users')->name('users.withdrawals');
        Route::get('/users/{user}/referrals', [UserAdminController::class, 'referrals'])->whereNumber('user')->middleware('admin.role:users')->name('users.referrals');
        Route::get('/users/{user}/notifications', [UserAdminController::class, 'notifications'])->whereNumber('user')->middleware('admin.role:users')->name('users.notifications');
        Route::get('/users/{user}/activity', [UserAdminController::class, 'activity'])->whereNumber('user')->middleware('admin.role:users')->name('users.activity');
        Route::patch('/users/{user}/profile', [UserAdminController::class, 'updateProfile'])->whereNumber('user')->middleware('admin.role:users.manage')->name('users.profile.update');
        Route::post('/users/{user}/impersonate', [UserAdminController::class, 'impersonate'])->whereNumber('user')->middleware('throttle:12,1')->middleware('admin.role:users.impersonate')->name('users.impersonate');
        Route::post('/users/{user}/actions/{action}', [UserAdminController::class, 'action'])->whereNumber('user')->middleware('admin.role:users')->name('users.action');
        // Dedicated withdrawals workspace (replaces /admin/modules/withdrawal-moderation).
        Route::get('/withdrawals', [WithdrawalAdminController::class, 'index'])->middleware('admin.role:withdrawals')->name('withdrawals.index');
        Route::get('/withdrawals/data', [WithdrawalAdminController::class, 'data'])->middleware('admin.role:withdrawals')->name('withdrawals.data');
        Route::get('/withdrawals/{withdrawal}', [WithdrawalAdminController::class, 'show'])->whereNumber('withdrawal')->middleware('admin.role:withdrawals')->name('withdrawals.show');
        Route::post('/withdrawals/{withdrawal}/settle', [WithdrawalAdminController::class, 'settle'])
            ->whereNumber('withdrawal')->middleware('throttle:30,1')->middleware('admin.role:withdrawals')->name('withdrawals.settle');
        // Batch payouts: claim a run, reject with a reason, export the payment
        // sheet (optionally advancing the selection), and auto pay one or all.
        Route::post('/withdrawals/bulk/processing', [WithdrawalAdminController::class, 'bulkProcessing'])
            ->middleware('throttle:30,1')->middleware('admin.role:withdrawals')->name('withdrawals.bulk.processing');
        Route::post('/withdrawals/bulk/reject', [WithdrawalAdminController::class, 'bulkReject'])
            ->middleware('throttle:20,1')->middleware('admin.role:withdrawals')->name('withdrawals.bulk.reject');
        Route::post('/withdrawals/bulk/paid', [WithdrawalAdminController::class, 'bulkPaid'])
            ->middleware('throttle:20,1')->middleware('admin.role:withdrawals')->name('withdrawals.bulk.paid');
        Route::post('/withdrawals/bulk/download', [WithdrawalAdminController::class, 'download'])
            ->middleware('throttle:20,1')->middleware('admin.role:withdrawals')->name('withdrawals.bulk.download');
        Route::post('/withdrawals/auto-pay', [WithdrawalAdminController::class, 'autoPayAll'])
            ->middleware('throttle:10,1')->middleware('admin.role:withdrawals')->name('withdrawals.auto_pay.all');
        Route::post('/withdrawals/{withdrawal}/auto-pay', [WithdrawalAdminController::class, 'autoPay'])
            ->whereNumber('withdrawal')->middleware('throttle:60,1')->middleware('admin.role:withdrawals')->name('withdrawals.auto_pay');
        Route::get('/withdrawals/{withdrawal}/payout-status', [WithdrawalAdminController::class, 'payoutStatus'])
            ->whereNumber('withdrawal')->middleware('throttle:60,1')->middleware('admin.role:withdrawals')->name('withdrawals.payout_status');
        Route::get('/modules/withdrawal-moderation', fn () => redirect()->route('admin.withdrawals.index'))->name('modules.withdrawals');

        // Dedicated campaign-request workspace (replaces /admin/modules/campaign-orders).
        Route::get('/campaigns', [CampaignOrderAdminController::class, 'index'])->middleware('admin.role:campaigns')->name('campaigns.index');
        Route::get('/campaigns/data', [CampaignOrderAdminController::class, 'data'])->middleware('admin.role:campaigns')->name('campaigns.data');
        Route::get('/campaigns/{order}', [CampaignOrderAdminController::class, 'show'])->whereNumber('order')->middleware('admin.role:campaigns')->name('campaigns.show');
        Route::post('/campaigns/{order}/decide', [CampaignOrderAdminController::class, 'decide'])
            ->whereNumber('order')->middleware('throttle:30,1')->middleware('admin.role:campaigns')->name('campaigns.decide');
        Route::get('/modules/campaign-orders', fn () => redirect()->route('admin.campaigns.index'))->name('modules.campaign-orders');

        // Standalone deposit-method + withdrawal-method pages (replace the
        // generic /admin/modules/{payment-options,withdrawal-options} CRUD).
        Route::get('/payment-options', [PaymentOptionAdminController::class, 'index'])->middleware('admin.role:payment-options')->name('payment-options.index');
        Route::get('/payment-options/data', [PaymentOptionAdminController::class, 'data'])->middleware('admin.role:payment-options')->name('payment-options.data');
        Route::get('/payment-options/{option}', [PaymentOptionAdminController::class, 'show'])->whereNumber('option')->middleware('admin.role:payment-options')->name('payment-options.show');
        Route::post('/payment-options', [PaymentOptionAdminController::class, 'store'])->middleware('throttle:30,1')->middleware('admin.role:payment-options')->name('payment-options.store');
        Route::patch('/payment-options/{option}', [PaymentOptionAdminController::class, 'update'])->whereNumber('option')->middleware('admin.role:payment-options')->name('payment-options.update');
        Route::post('/payment-options/{option}/toggle', [PaymentOptionAdminController::class, 'toggle'])->whereNumber('option')->middleware('admin.role:payment-options')->name('payment-options.toggle');
        Route::delete('/payment-options/{option}', [PaymentOptionAdminController::class, 'destroy'])->whereNumber('option')->middleware('admin.role:payment-options')->name('payment-options.destroy');

        Route::get('/withdrawal-options', [WithdrawalOptionAdminController::class, 'index'])->middleware('admin.role:withdrawal-options')->name('withdrawal-options.index');
        Route::get('/withdrawal-options/data', [WithdrawalOptionAdminController::class, 'data'])->middleware('admin.role:withdrawal-options')->name('withdrawal-options.data');
        Route::get('/withdrawal-options/{option}', [WithdrawalOptionAdminController::class, 'show'])->whereNumber('option')->middleware('admin.role:withdrawal-options')->name('withdrawal-options.show');
        Route::post('/withdrawal-options', [WithdrawalOptionAdminController::class, 'store'])->middleware('throttle:30,1')->middleware('admin.role:withdrawal-options')->name('withdrawal-options.store');
        Route::patch('/withdrawal-options/{option}', [WithdrawalOptionAdminController::class, 'update'])->whereNumber('option')->middleware('admin.role:withdrawal-options')->name('withdrawal-options.update');
        Route::post('/withdrawal-options/{option}/toggle', [WithdrawalOptionAdminController::class, 'toggle'])->whereNumber('option')->middleware('admin.role:withdrawal-options')->name('withdrawal-options.toggle');
        Route::delete('/withdrawal-options/{option}', [WithdrawalOptionAdminController::class, 'destroy'])->whereNumber('option')->middleware('admin.role:withdrawal-options')->name('withdrawal-options.destroy');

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
        Route::get('/social-platforms', [SocialPlatformAdminController::class, 'index'])->middleware('admin.role:social-platforms')->name('social-platforms.index');
        Route::get('/social-platforms/data', [SocialPlatformAdminController::class, 'data'])->middleware('admin.role:social-platforms')->name('social-platforms.data');
        Route::get('/social-platforms/{platform}', [SocialPlatformAdminController::class, 'show'])->whereNumber('platform')->middleware('admin.role:social-platforms')->name('social-platforms.show');
        Route::post('/social-platforms', [SocialPlatformAdminController::class, 'store'])->middleware('throttle:30,1')->middleware('admin.role:social-platforms')->name('social-platforms.store');
        Route::patch('/social-platforms/{platform}', [SocialPlatformAdminController::class, 'update'])->whereNumber('platform')->middleware('admin.role:social-platforms')->name('social-platforms.update');
        Route::post('/social-platforms/{platform}/toggle', [SocialPlatformAdminController::class, 'toggle'])->whereNumber('platform')->middleware('admin.role:social-platforms')->name('social-platforms.toggle');
        Route::delete('/social-platforms/{platform}', [SocialPlatformAdminController::class, 'destroy'])->whereNumber('platform')->middleware('admin.role:social-platforms')->name('social-platforms.destroy');

        Route::get('/admins', [AdminAccountAdminController::class, 'index'])->middleware('admin.role:admins')->name('admins.index');
        Route::get('/admins/data', [AdminAccountAdminController::class, 'data'])->middleware('admin.role:admins')->name('admins.data');
        Route::get('/admins/{account}', [AdminAccountAdminController::class, 'show'])->whereNumber('account')->middleware('admin.role:admins')->name('admins.show');
        Route::post('/admins', [AdminAccountAdminController::class, 'store'])->middleware('throttle:20,1')->middleware('admin.role:admins')->name('admins.store');
        Route::patch('/admins/{account}', [AdminAccountAdminController::class, 'update'])->whereNumber('account')->middleware('admin.role:admins')->name('admins.update');
        // Role-only update, used by the selector on each card.
        Route::patch('/admins/{account}/role', [AdminAccountAdminController::class, 'role'])->whereNumber('account')->middleware('admin.role:admins.roles')->name('admins.role');
        Route::post('/admins/{account}/toggle', [AdminAccountAdminController::class, 'toggle'])->whereNumber('account')->middleware('throttle:20,1')->middleware('admin.role:admins')->name('admins.toggle');
        Route::delete('/admins/{account}', [AdminAccountAdminController::class, 'destroy'])->whereNumber('account')->middleware('admin.role:admins')->name('admins.destroy');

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
        Route::get('/review-campaigns', [ReviewCampaignAdminController::class, 'index'])->middleware('admin.role:review-campaigns')->name('review-campaigns.index');
        Route::get('/review-campaigns/data', [ReviewCampaignAdminController::class, 'data'])->middleware('admin.role:review-campaigns')->name('review-campaigns.data');
        Route::get('/review-campaigns/create', [ReviewCampaignAdminController::class, 'create'])->middleware('admin.role:review-campaigns')->name('review-campaigns.create');
        Route::post('/review-campaigns', [ReviewCampaignAdminController::class, 'store'])->middleware('throttle:30,1')->middleware('admin.role:review-campaigns')->name('review-campaigns.store');
        Route::get('/review-campaigns/lookups/apps', [ReviewCampaignAdminController::class, 'lookupApps'])->middleware('throttle:120,1')->middleware('admin.role:review-campaigns')->name('review-campaigns.lookup.apps');
        Route::get('/review-campaigns/lookups/owners', [ReviewCampaignAdminController::class, 'lookupOwners'])->middleware('throttle:120,1')->middleware('admin.role:review-campaigns')->name('review-campaigns.lookup.owners');
        Route::get('/review-campaigns/{campaign}/edit', [ReviewCampaignAdminController::class, 'edit'])->whereNumber('campaign')->middleware('admin.role:review-campaigns')->name('review-campaigns.edit');
        Route::patch('/review-campaigns/{campaign}', [ReviewCampaignAdminController::class, 'update'])->whereNumber('campaign')->middleware('throttle:30,1')->middleware('admin.role:review-campaigns')->name('review-campaigns.update');
        Route::post('/review-campaigns/{campaign}/toggle', [ReviewCampaignAdminController::class, 'toggle'])->whereNumber('campaign')->middleware('throttle:30,1')->middleware('admin.role:review-campaigns')->name('review-campaigns.toggle');
        Route::get('/review-campaigns/{campaign}/report', [ReviewCampaignAdminController::class, 'report'])->whereNumber('campaign')->middleware('admin.role:review-campaigns')->name('review-campaigns.report');
        Route::get('/review-campaigns/{campaign}/reviews/{submission}', [ReviewCampaignAdminController::class, 'review'])
            ->whereNumber('campaign')->whereNumber('submission')->middleware('admin.role:review-campaigns')->name('review-campaigns.review');

        Route::get('/modules/review-campaigns', fn () => redirect()->route('admin.review-campaigns.index'))->name('modules.review-campaigns');
        Route::get('/modules/review-campaigns/create', fn () => redirect()->route('admin.review-campaigns.create'))->name('modules.review-campaigns.create');
        Route::get('/modules/review-campaigns/{record}/edit', fn (string $record) => redirect()->route('admin.review-campaigns.edit', ['campaign' => $record]))
            ->whereNumber('record')->name('modules.review-campaigns.edit');

        // Standalone subscription-group workspace (replaces the generic
        // /admin/modules/subscription-groups CRUD). Groups own their CRUD here;
        // plans stay in the subscription-plans console. The page is also the
        // overview report: plans per group, activation, members, monthly value.
        Route::get('/subscription-groups', [SubscriptionGroupAdminController::class, 'index'])->middleware('admin.role:content')->name('subscription-groups.index');
        Route::get('/subscription-groups/data', [SubscriptionGroupAdminController::class, 'data'])->middleware('admin.role:content')->name('subscription-groups.data');
        Route::get('/subscription-groups/{group}', [SubscriptionGroupAdminController::class, 'show'])->whereNumber('group')->middleware('admin.role:content')->name('subscription-groups.show');
        Route::post('/subscription-groups', [SubscriptionGroupAdminController::class, 'store'])->middleware('throttle:30,1')->middleware('admin.role:content')->name('subscription-groups.store');
        Route::patch('/subscription-groups/{group}', [SubscriptionGroupAdminController::class, 'update'])->whereNumber('group')->middleware('throttle:30,1')->middleware('admin.role:content')->name('subscription-groups.update');
        Route::post('/subscription-groups/{group}/toggle', [SubscriptionGroupAdminController::class, 'toggle'])->whereNumber('group')->middleware('admin.role:content')->name('subscription-groups.toggle');
        Route::delete('/subscription-groups/{group}', [SubscriptionGroupAdminController::class, 'destroy'])->whereNumber('group')->middleware('admin.role:content')->name('subscription-groups.destroy');
        Route::get('/modules/subscription-groups', fn () => redirect()->route('admin.subscription-groups.index'))->name('modules.subscription-groups');
        Route::get('/modules/subscription-groups/create', fn () => redirect()->route('admin.subscription-groups.index'))->name('modules.subscription-groups.create');
        Route::get('/modules/subscription-groups/{record}/edit', fn (string $record) => redirect()->route('admin.subscription-groups.index', ['edit' => $record]))
            ->whereNumber('record')->name('modules.subscription-groups.edit');

        // Manual deposit queue (replaces /admin/modules/deposit-moderation).
        // Approve/reject are JSON and each one notifies the user.
        Route::get('/deposits', [DepositModerationController::class, 'index'])->middleware('admin.role:moderation.deposits')->name('deposits.index');
        Route::get('/deposits/data', [DepositModerationController::class, 'data'])->middleware('admin.role:moderation.deposits')->name('deposits.data');
        Route::get('/deposits/{deposit}', [DepositModerationController::class, 'show'])->whereNumber('deposit')->middleware('admin.role:moderation.deposits')->name('deposits.show');
        Route::post('/deposits/{deposit}/decision', [DepositModerationController::class, 'decide'])
            ->whereNumber('deposit')->middleware('throttle:60,1')->middleware('admin.role:moderation.deposits')->name('deposits.decide');
        Route::get('/deposits/{deposit}/proof', [DepositModerationController::class, 'proof'])->whereNumber('deposit')->middleware('admin.role:moderation.deposits')->name('deposits.proof');
        Route::get('/modules/deposit-moderation', fn () => redirect()->route('admin.deposits.index'))->name('modules.deposit-moderation');

        // App review moderation queue (replaces /admin/modules/review-moderation).
        Route::get('/reviews', [ReviewModerationController::class, 'index'])->middleware('admin.role:moderation.reviews')->name('reviews.index');
        Route::get('/reviews/data', [ReviewModerationController::class, 'data'])->middleware('admin.role:moderation.reviews')->name('reviews.data');
        Route::get('/reviews/{submission}', [ReviewModerationController::class, 'show'])->whereNumber('submission')->middleware('admin.role:moderation.reviews')->name('reviews.show');
        Route::post('/reviews/{submission}/decision', [ReviewModerationController::class, 'decide'])
            ->whereNumber('submission')->middleware('throttle:60,1')->middleware('admin.role:moderation.reviews')->name('reviews.decide');
        Route::get('/modules/review-moderation', fn () => redirect()->route('admin.reviews.index'))->name('modules.review-moderation');

        // Ad share moderation queue (replaces /admin/modules/share-moderation).
        Route::get('/ad-shares', [AdShareModerationController::class, 'index'])->middleware('admin.role:moderation.social')->name('ad-shares.index');
        Route::get('/ad-shares/data', [AdShareModerationController::class, 'data'])->middleware('admin.role:moderation.social')->name('ad-shares.data');
        Route::get('/ad-shares/{event}', [AdShareModerationController::class, 'show'])->whereNumber('event')->middleware('admin.role:moderation.social')->name('ad-shares.show');
        Route::post('/ad-shares/{event}/decision', [AdShareModerationController::class, 'decide'])
            ->whereNumber('event')->middleware('throttle:60,1')->middleware('admin.role:moderation.social')->name('ad-shares.decide');
        Route::get('/ad-shares/{event}/proof', [AdShareModerationController::class, 'proof'])->whereNumber('event')->middleware('admin.role:moderation.social')->name('ad-shares.proof');
        Route::get('/modules/share-moderation', fn () => redirect()->route('admin.ad-shares.index'))->name('modules.share-moderation');

        // Exchange-rate console (replaces /admin/modules/exchange-rates).
        // Live reload writes a dated snapshot per tracked currency; manual edits
        // write an operator snapshot for one pair when the feed is late or down.
        Route::get('/exchange-rates', [ExchangeRateAdminController::class, 'index'])->middleware('admin.role:exchange-rates')->name('exchange-rates.index');
        Route::get('/exchange-rates/data', [ExchangeRateAdminController::class, 'data'])->middleware('admin.role:exchange-rates')->name('exchange-rates.data');
        Route::get('/exchange-rates/{base}/{quote}', [ExchangeRateAdminController::class, 'show'])
            ->where(['base' => '[A-Za-z]{3}', 'quote' => '[A-Za-z]{3}'])
            ->middleware('admin.role:exchange-rates')->name('exchange-rates.show');
        Route::post('/exchange-rates/manual', [ExchangeRateAdminController::class, 'manual'])
            ->middleware('throttle:60,1')->middleware('admin.role:exchange-rates')->name('exchange-rates.manual');
        Route::post('/exchange-rates/refresh', [ExchangeRateAdminController::class, 'refresh'])
            ->middleware('throttle:6,1')->middleware('admin.role:exchange-rates')->name('exchange-rates.refresh');
        Route::get('/modules/exchange-rates', fn () => redirect()->route('admin.exchange-rates.index'))->name('modules.exchange-rates');
        Route::get('/modules/exchange-rates/create', fn () => redirect()->route('admin.exchange-rates.index'))->name('modules.exchange-rates.create');
        Route::get('/modules/exchange-rates/{record}/edit', fn () => redirect()->route('admin.exchange-rates.index'))
            ->whereNumber('record')->name('modules.exchange-rates.edit');

        // AI listing generator: every configured agent, its own count/artwork
        // options, and a button that queues `listings:generate --agent=…`.
        // The run is queued (a model call plus artwork outlives a request) and
        // the page polls its row for the command's console output.
        Route::get('/listings-generator', [AppListingGeneratorController::class, 'index'])
            ->middleware('admin.role:listings-generator')->name('listings-generator.index');
        Route::post('/listings-generator/run', [AppListingGeneratorController::class, 'run'])
            ->middleware('throttle:12,1')->middleware('admin.role:listings-generator')->name('listings-generator.run');
        Route::get('/listings-generator/runs', [AppListingGeneratorController::class, 'runs'])
            ->middleware('throttle:60,1')->middleware('admin.role:listings-generator')->name('listings-generator.runs');

        // Public holidays: the days app reviews and ad shares close. The days
        // live in `holidays`; the message, resume time and master switch live
        // in System settings (`holidays.*`). Writes are plain form posts.
        Route::get('/holidays', [HolidayAdminController::class, 'index'])
            ->middleware('admin.role:holidays')->name('holidays.index');
        Route::get('/holidays/preview', [HolidayAdminController::class, 'preview'])
            ->middleware('throttle:60,1')->middleware('admin.role:holidays')->name('holidays.preview');
        Route::post('/holidays', [HolidayAdminController::class, 'store'])
            ->middleware('throttle:60,1')->middleware('admin.role:holidays')->name('holidays.store');
        Route::post('/holidays/import', [HolidayAdminController::class, 'import'])
            ->middleware('throttle:12,1')->middleware('admin.role:holidays')->name('holidays.import');
        Route::patch('/holidays/{holiday}', [HolidayAdminController::class, 'update'])
            ->whereNumber('holiday')->middleware('throttle:60,1')->middleware('admin.role:holidays')->name('holidays.update');
        Route::post('/holidays/{holiday}/toggle', [HolidayAdminController::class, 'toggle'])
            ->whereNumber('holiday')->middleware('throttle:60,1')->middleware('admin.role:holidays')->name('holidays.toggle');
        Route::delete('/holidays/{holiday}', [HolidayAdminController::class, 'destroy'])
            ->whereNumber('holiday')->middleware('throttle:60,1')->middleware('admin.role:holidays')->name('holidays.destroy');

        // Sponsored proofs live on the private disk (`storage/app/private`), so
        // the console streams them through this audited route instead of
        // linking at /storage/, which can never reach them.
        Route::get('/console/sponsored-submissions/{submission}/proof', [ModuleConsoleController::class, 'sponsoredProof'])
            ->whereNumber('submission')->middleware('admin.role:content')->name('console.sponsored-submissions.proof');

        // Dedicated module consoles (catalog, publishing, packages).
        // Every interaction is JSON; the index only renders the shell.
        Route::get('/console/{resource}', [ModuleConsoleController::class, 'index'])
            ->whereIn('resource', $consoleResources)->middleware('admin.role:content')->name('console.index');
        Route::get('/console/{resource}/data', [ModuleConsoleController::class, 'data'])
            ->whereIn('resource', $consoleResources)->middleware('admin.role:content')->name('console.data');
        Route::post('/console/{resource}', [ModuleConsoleController::class, 'store'])
            ->whereIn('resource', $consoleResources)->middleware('admin.role:content')->name('console.store');
        Route::patch('/console/{resource}/{record}', [ModuleConsoleController::class, 'update'])->whereNumber('record')
            ->whereIn('resource', $consoleResources)->middleware('admin.role:content')->name('console.update');
        Route::post('/console/{resource}/{record}/toggle', [ModuleConsoleController::class, 'toggle'])->whereNumber('record')
            ->whereIn('resource', $consoleResources)->middleware('admin.role:content')->name('console.toggle');
        // Multi-value listing actions (a package's availability), applied from a
        // dialog on the card rather than the two-state quick switches.
        Route::post('/console/{resource}/{record}/action', [ModuleConsoleController::class, 'action'])->whereNumber('record')
            ->whereIn('resource', $consoleResources)->middleware('admin.role:content')->name('console.action');
        Route::delete('/console/{resource}/{record}', [ModuleConsoleController::class, 'destroy'])->whereNumber('record')
            ->whereIn('resource', $consoleResources)->middleware('admin.role:content')->name('console.destroy');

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

// Hosted gateways return the customer's browser to this thin bridge. It tries
// the app's scheme, which is what a phone answers, and falls back to the web
// app, which resumes the checkout on `/topup?intent=<id>`. A plain 302 to
// `trustlens://` stranded desktop browsers on an error page.
Route::get('/payments/return', function (Request $request) {
    $intentId = filter_var($request->query('intent_id'), FILTER_VALIDATE_INT);
    abort_unless($intentId !== false && $intentId > 0, 404);

    $webAppUrl = rtrim((string) config('app.web_url'), '/');
    if ($webAppUrl === '') {
        $webAppUrl = rtrim((string) config('app.url'), '/');
    }

    return response()->view('payments.return', [
        'intentId' => $intentId,
        'appLink' => 'trustlens://payment-return?intent_id='.$intentId,
        'webLink' => $webAppUrl.'/topup?intent='.$intentId,
    ], 200, [
        'Referrer-Policy' => 'no-referrer',
        'Cache-Control' => 'no-store',
    ]);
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

// On the web-app subdomain, send Flutter's client-side routes to the app and
// its own files to the file. The bundle is built with base `/`, so both live at
// the root of that host: `/login` is a route, `/main.dart.js` is a file.
Route::get('/{path}', function (Request $request) use ($webAppUrl, $flutterWebEntry, $flutterWebAsset) {
    $webHost = parse_url($webAppUrl(), PHP_URL_HOST);

    abort_unless($request->getHost() === $webHost, 404);

    // Dotfiles (`.last_build_id`, `.htaccess`) are build metadata, not pages.
    abort_if(preg_match('#(^|/)\.#', $request->path()) === 1, 404);

    $asset = $flutterWebAsset($request);

    if ($asset !== null) {
        return $asset;
    }

    // A path that names a file but matches nothing is a broken deployment:
    // answer 404 rather than the app shell. `public/web/.htaccess` does the
    // same on a web host whose document root is the bundle itself.
    abort_if(preg_match('/\.[A-Za-z0-9]{1,5}$/', $request->path()) === 1, 404);

    return $flutterWebEntry();
})->where('path', '^(?!api(?:/|$)|payments/return$|auth/telegram-widget$|firebase-messaging-sw\.js$|up$|storage(?:/|$)).*')
    ->name('webapp.spa');
