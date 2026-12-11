<?php

use Illuminate\Support\Facades\Route;
use App\Features\System\Http\Controllers\Api\V1\HealthController;
use App\Features\System\Http\Controllers\Api\V1\AppVersionController;
use App\Features\System\Http\Controllers\Api\V1\LegalDocumentController;
use App\Features\System\Http\Controllers\Api\V1\FrontendController;
use App\Features\Identity\Http\Controllers\Api\V1\AuthController;
use App\Features\Identity\Http\Controllers\Api\V1\TwoFactorChallengeController;
use App\Features\Admin\Http\Controllers\Api\V1\AdminGatewayPaymentController;
use App\Features\Identity\Http\Controllers\Api\V1\AdminAuthController;
use App\Features\Identity\Http\Controllers\Api\V1\ImpersonationController;
use App\Features\Marketplace\Http\Controllers\Api\V1\PublicCatalogController;
use App\Features\Marketplace\Http\Controllers\Api\V1\ListingController;
use App\Features\Marketplace\Http\Controllers\Api\V1\AppReportController;
use App\Features\Marketplace\Http\Controllers\Api\V1\DailyTaskController;
use App\Features\Marketplace\Http\Controllers\Api\V1\PlatformHolidayController;
use App\Features\Identity\Http\Controllers\Api\V1\UserSocialAccountController;
use App\Features\AppReview\Http\Controllers\Api\V1\ReviewTaskController;
use App\Features\Ads\Http\Controllers\Api\V1\AdShareController;
use App\Features\SponsoredTasks\Http\Controllers\Api\V1\SponsoredTaskController;
use App\Features\Admin\Http\Controllers\Api\V1\ModerationController;
use App\Features\Wallets\Http\Controllers\Api\V1\WalletController;
use App\Features\Wallets\Http\Controllers\Api\V1\PayoutProfileController;
use App\Features\Wallets\Http\Controllers\Api\V1\BankController;
use App\Features\Wallets\Http\Controllers\Api\V1\PayoutAccountValidationController;
use App\Features\Wallets\Http\Controllers\Api\V1\AccountHistoryController;
use App\Features\Admin\Http\Controllers\Api\V1\SystemSettingController;
use App\Features\Subscriptions\Http\Controllers\Api\V1\SubscriptionController;
use App\Features\Payments\Http\Controllers\Api\V1\TopupController;
use App\Features\Notifications\Http\Controllers\Api\V1\NotificationController;
use App\Features\Admin\Http\Controllers\Api\V1\AppCatalogController;
use App\Features\Admin\Http\Controllers\Api\V1\CampaignController;
use App\Features\Admin\Http\Controllers\Api\V1\RegionController;
use App\Features\Admin\Http\Controllers\Api\V1\SubscriptionPlanController;
use App\Features\Admin\Http\Controllers\Api\V1\PackageAddonController as AdminPackageAddonController;
use App\Features\Subscriptions\Http\Controllers\Api\V1\PackageAddonController;
use App\Features\Admin\Http\Controllers\Api\V1\CountryController;
use App\Features\Admin\Http\Controllers\Api\V1\WithdrawalOptionController;
use App\Features\Admin\Http\Controllers\Api\V1\UserManagementController;
use App\Features\Identity\Http\Controllers\Api\V1\ReferralController;
use App\Features\Admin\Http\Controllers\Api\V1\QuestionnaireController;
use App\Features\SocialFollow\Http\Controllers\Api\V1\SocialFollowController;
use App\Features\System\Http\Controllers\Api\V1\AnnouncementController as PublicAnnouncementController;
use App\Features\Admin\Http\Controllers\Api\V1\AnnouncementController as AdminAnnouncementController;
use App\Features\Rankings\Http\Controllers\Api\V1\UserRankingController;
use App\Features\Admin\Http\Controllers\Api\V1\UserRankLevelController;
use App\Features\Campaigns\Http\Controllers\Api\V1\CampaignOrderController;
use App\Features\Admin\Http\Controllers\Api\V1\CampaignOrderController as AdminCampaignOrderController;
use App\Features\Vas\Http\Controllers\Api\V1\VasCatalogController;
use App\Features\Vas\Http\Controllers\Api\V1\VasPurchaseController;
use App\Features\Vas\Http\Controllers\Api\V1\VasOrderController;
use App\Features\Vas\Http\Controllers\Api\V1\VtpassWebhookController;
use App\Features\Vas\Http\Controllers\Api\V1\VtuNgWebhookController;
use App\Features\Support\Http\Controllers\Api\V1\SupportTicketController;
use App\Features\Support\Http\Controllers\Api\V1\GuestSupportController;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', HealthController::class)->name('api.v1.health');
    Route::get('/app/version', [AppVersionController::class, 'check'])->name('api.v1.app.version');
    Route::get('/legal/{slug}', [LegalDocumentController::class, 'show'])->name('api.v1.legal.show');
    Route::get('/about', [FrontendController::class, 'about'])->name('api.v1.front.about');
    Route::get('/frontend', [FrontendController::class, 'frontend'])->name('api.v1.front.index');

    Route::prefix('auth')->name('api.v1.auth.')->group(function (): void {
        Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:6,1')->name('register');
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:6,1')->name('login');
        Route::post('/two-factor/challenge', [TwoFactorChallengeController::class, 'verify'])->middleware(['auth:sanctum', 'user.account', 'throttle:6,1'])->name('two-factor.challenge');
        Route::post('/social/{provider}', [AuthController::class, 'social'])->middleware('throttle:6,1')->name('social');
        Route::get('/social-config', [AuthController::class, 'socialConfig'])->name('social.config');
        Route::post('/forgot-password', [AuthController::class, 'sendPasswordResetLink'])->middleware('throttle:6,1')->name('password.email');
        Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:6,1')->name('password.update');
    });

    Route::get('/spotlights', [PublicCatalogController::class, 'spotlights']);
    Route::get('/countries', [PublicCatalogController::class, 'countries'])->name('api.v1.countries.index');
    Route::get('/regions', [PublicCatalogController::class, 'regions'])->name('api.v1.regions.index');
    Route::get('/faqs', [PublicCatalogController::class, 'faqs'])->name('api.v1.faqs.index');
    Route::get('/subscription-plans', [PublicCatalogController::class, 'plans'])->name('api.v1.subscription-plans.index');
    Route::get('/payment-gateways', [PublicCatalogController::class, 'paymentGateways'])->name('api.v1.payment-gateways.index');
    Route::get('/exchange-rates', [PublicCatalogController::class, 'exchangeRates'])->name('api.v1.exchange-rates.index');
    Route::get('/currencies', [PublicCatalogController::class, 'currencies'])->name('api.v1.currencies.index');
    Route::post('/webhooks/vtpass', VtpassWebhookController::class)->middleware('throttle:30,1')->name('api.v1.vas.webhook');
    Route::post('/webhooks/vtu-ng', VtuNgWebhookController::class)->middleware('throttle:30,1')->name('api.v1.vas.vtu-ng.webhook');
    // Public contact form: no token required, heavily rate limited per IP and address.
    Route::post('/guest-support', [GuestSupportController::class, 'store'])->middleware('throttle:guest-support')->name('api.v1.guest-support.store');
    Route::post('/webhooks/{provider}', [TopupController::class, 'webhook'])->name('api.v1.payments.webhook');
	Route::get('/banks', [BankController::class, 'index'])->name('api.v1.banks.index');

    Route::prefix('admin/auth')->name('api.v1.admin.auth.')->group(function (): void {
        Route::post('/login', [AdminAuthController::class, 'login'])->middleware('throttle:admin-auth')->name('login');
    });

    // Single-use hand-off from the admin console to the Flutter web app. The app
    // posts the code it received on `/?impersonation=` and receives a
    // short-lived user token.
    Route::post('/auth/impersonation', [ImpersonationController::class, 'redeem'])
        ->middleware('throttle:20,1')->name('api.v1.auth.impersonation');

    // `app.usage` records the client behind each request for the console's App
    // usage report. It runs last, so a request that is refused (banned account,
    // pending two-factor) is never counted as usage.
    Route::middleware(['auth:sanctum', 'user.account', 'user.two-factor', 'app.usage'])->group(function (): void {
        Route::get('/support-tickets', [SupportTicketController::class, 'index'])->name('api.v1.support-tickets.index');
        Route::post('/support-tickets', [SupportTicketController::class, 'store'])->middleware('throttle:10,1')->name('api.v1.support-tickets.store');
        Route::get('/support-tickets/{ticket}', [SupportTicketController::class, 'show'])->name('api.v1.support-tickets.show');
        Route::post('/support-tickets/{ticket}/messages', [SupportTicketController::class, 'reply'])->middleware('throttle:20,1')->name('api.v1.support-tickets.reply');
        Route::post('/support-tickets/{ticket}/close', [SupportTicketController::class, 'close'])->name('api.v1.support-tickets.close');
        Route::get('/announcements', [PublicAnnouncementController::class, 'index'])->name('api.v1.announcements.index');
        Route::post('/announcements/{announcement}/dismiss', [PublicAnnouncementController::class, 'dismiss'])->name('api.v1.announcements.dismiss');
        Route::post('/auth/logout', [AuthController::class, 'logout'])->name('api.v1.auth.logout');
        Route::get('/vas/catalog', [VasCatalogController::class, 'index'])->name('api.v1.vas.catalog');
        Route::get('/vas/services/{service}/plans', [VasCatalogController::class, 'plans'])
            ->whereIn('service', ['airtime', 'data', 'tv', 'electricity', 'education'])
            ->name('api.v1.vas.plans');
        Route::post('/vas/verify', [VasCatalogController::class, 'verify'])->middleware('throttle:12,1')->name('api.v1.vas.verify');
        Route::post('/vas/purchases', [VasPurchaseController::class, 'store'])->middleware('throttle:6,1')->name('api.v1.vas.purchases.store');
        Route::get('/me/vas-orders', [VasOrderController::class, 'index'])->name('api.v1.me.vas-orders.index');
        Route::get('/me/vas-orders/{order}', [VasOrderController::class, 'show'])->name('api.v1.me.vas-orders.show');
        Route::post('/me/vas-orders/{order}/check', [VasOrderController::class, 'check'])->middleware('throttle:6,1')->name('api.v1.me.vas-orders.check');
        Route::get('/me/referral-code', [ReferralController::class, 'code'])->name('api.v1.referral.code');
        Route::get('/me/referrals', [ReferralController::class, 'attributions'])->name('api.v1.referrals.index');
        Route::get('/me/referral-team', [ReferralController::class, 'team'])->name('api.v1.referrals.team');
        Route::get('/me', [AuthController::class, 'me'])->name('api.v1.me');
        Route::get('/campaigns/config', [CampaignOrderController::class, 'config'])->name('api.v1.campaigns.config');
        Route::post('/campaign-orders', [CampaignOrderController::class, 'store'])->middleware('throttle:10,1')->name('api.v1.campaign-orders.store');
        Route::get('/me/campaign-orders', [CampaignOrderController::class, 'mine'])->name('api.v1.me.campaign-orders');
        Route::get('/me/payout-profile', [PayoutProfileController::class, 'show'])->name('api.v1.me.payout-profile.show');
        Route::put('/me/payout-profile', [PayoutProfileController::class, 'update'])->name('api.v1.me.payout-profile.update');
        Route::post('/me/payout-profile/resolve-account', [PayoutAccountValidationController::class, 'resolve'])->middleware('throttle:12,1')->name('api.v1.me.payout-profile.resolve-account');
        Route::get('/me/ranking', [UserRankingController::class, 'show'])->name('api.v1.me.ranking');
        Route::get('/me/social-handles', [SocialFollowController::class, 'index'])->name('api.v1.me.social-handles');
        Route::get('/me/social-accounts', [UserSocialAccountController::class, 'index'])->name('api.v1.me.social-accounts');
        Route::put('/me/social-accounts/{platform}', [UserSocialAccountController::class, 'store'])->name('api.v1.me.social-accounts.store');
        Route::get('/me/daily-tasks/{type}', [DailyTaskController::class, 'index'])->whereIn('type', ['apps', 'ads'])->name('api.v1.me.daily-tasks');
        // Whether app reviews and ad shares are closed today (a public holiday),
        // with the message and the time tasks resume. The app asks this before
        // it opens a task, so the dialog and the server gate agree.
        Route::get('/platform-holiday', [PlatformHolidayController::class, 'show'])->name('api.v1.platform-holiday');
        Route::post('/me/social-handles/{socialHandle}/follow', [SocialFollowController::class, 'follow'])->name('api.v1.me.social-handles.follow');
        Route::patch('/me', [AuthController::class, 'updateProfile'])->name('api.v1.me.update');
        Route::delete('/me', [AuthController::class, 'deleteAccount'])->name('api.v1.me.delete');
        Route::post('/me/media/{type}', [AuthController::class, 'uploadMedia'])->whereIn('type', ['avatar', 'cover'])->name('api.v1.me.media');
        Route::delete('/me/media/{type}', [AuthController::class, 'deleteMedia'])->whereIn('type', ['avatar', 'cover'])->name('api.v1.me.media.delete');
        Route::put('/me/password', [AuthController::class, 'updatePassword'])->name('api.v1.me.password');
        Route::put('/me/security-pin', [AuthController::class, 'setSecurityPin'])->middleware('throttle:6,1')->name('api.v1.me.security-pin.update');
        Route::delete('/me/security-pin', [AuthController::class, 'removeSecurityPin'])->middleware('throttle:6,1')->name('api.v1.me.security-pin.delete');
        Route::post('/me/two-factor/setup', [AuthController::class, 'startTwoFactorSetup'])->middleware('throttle:6,1')->name('api.v1.me.two-factor.setup');
        Route::post('/me/two-factor/confirm', [AuthController::class, 'confirmTwoFactorSetup'])->middleware('throttle:6,1')->name('api.v1.me.two-factor.confirm');
        Route::delete('/me/two-factor', [AuthController::class, 'disableTwoFactor'])->middleware('throttle:6,1')->name('api.v1.me.two-factor.delete');
        Route::get('/listings/apps', [ListingController::class, 'apps'])->name('api.v1.listings.apps');
        Route::get('/listings/ads', [ListingController::class, 'ads'])->name('api.v1.listings.ads');
        Route::get('/listings/apps/{campaign}', [ListingController::class, 'app'])->name('api.v1.listings.apps.show');
        Route::post('/review-campaigns/{campaign}/reports', [AppReportController::class, 'store'])->middleware('throttle:5,1')->name('api.v1.review-campaigns.reports.store');
        Route::get('/listings/ads/{ad}', [ListingController::class, 'ad'])->name('api.v1.listings.ads.show');
        Route::post('/review-campaigns/{campaign}/claim', [ReviewTaskController::class, 'claim'])->name('api.v1.review-campaigns.claim');
        Route::post('/review-tasks/{task}/submit', [ReviewTaskController::class, 'submit'])->name('api.v1.review-tasks.submit');
        Route::get('/me/review-tasks', [ReviewTaskController::class, 'mine'])->name('api.v1.review-tasks.mine');
        Route::get('/me/review-submissions', [ReviewTaskController::class, 'submissions'])->name('api.v1.review-submissions.mine');
        Route::post('/ads/{ad}/claim', [AdShareController::class, 'claim'])->name('api.v1.ads.claim');
        Route::post('/ad-share-tasks/{task}/submit', [AdShareController::class, 'submit'])->name('api.v1.ad-share-tasks.submit');
        Route::get('/me/ad-share-tasks', [AdShareController::class, 'mine'])->name('api.v1.ad-share-tasks.mine');
        Route::get('/me/ad-share-events', [AdShareController::class, 'events'])->name('api.v1.ad-share-events.mine');
        // Platform-sponsored share tasks: open to every signed-in member, no
        // subscription needed. The feed's own `enabled` flag answers the switch.
        Route::get('/sponsored-tasks', [SponsoredTaskController::class, 'index'])->name('api.v1.sponsored-tasks.index');
        // The member's own history: proofs still owed, verdicts owed, and the
        // tasks that are already decided. Declared before the `{sponsoredTask}`
        // routes so "me" is never read as a task id.
        Route::get('/me/sponsored-task-submissions', [SponsoredTaskController::class, 'submissions'])->name('api.v1.sponsored-task-submissions.mine');
        Route::get('/sponsored-tasks/{sponsoredTask}', [SponsoredTaskController::class, 'show'])->name('api.v1.sponsored-tasks.show');
        Route::post('/sponsored-tasks/{sponsoredTask}/open', [SponsoredTaskController::class, 'open'])->name('api.v1.sponsored-tasks.open');
        Route::post('/sponsored-tasks/{sponsoredTask}/submit', [SponsoredTaskController::class, 'submit'])->name('api.v1.sponsored-tasks.submit');
        Route::get('/wallets', [WalletController::class, 'index'])->name('api.v1.wallets.index');
        Route::get('/me/account-history', [AccountHistoryController::class, 'index'])->name('api.v1.me.account-history');
        Route::get('/wallets/{wallet}/ledger', [WalletController::class, 'ledger'])->name('api.v1.wallets.ledger');
        Route::post('/wallets/topup-transfer', [WalletController::class, 'transfer'])->name('api.v1.wallets.topup-transfer');
        Route::get('/withdrawal-options', [WalletController::class, 'withdrawalOptions'])->name('api.v1.withdrawal-options.index');
        Route::get('/withdrawals', [WalletController::class, 'withdrawals'])->name('api.v1.withdrawals.index');
        Route::get('/withdrawals/{withdrawal}/receipt', [WalletController::class, 'withdrawalReceipt'])->name('api.v1.withdrawals.receipt');
        Route::post('/withdrawals', [WalletController::class, 'requestWithdrawal'])->middleware('throttle:withdrawal-request')->name('api.v1.withdrawals.store');
        Route::post('/subscriptions', [SubscriptionController::class, 'purchase'])->name('api.v1.subscriptions.purchase');
        Route::post('/subscriptions/checkout', [SubscriptionController::class, 'checkout'])->name('api.v1.subscriptions.checkout');
        Route::post('/subscriptions/{paymentIntent}/check', [SubscriptionController::class, 'check'])->name('api.v1.subscriptions.check');
        Route::get('/me/subscriptions', [SubscriptionController::class, 'mine'])->name('api.v1.subscriptions.mine');
        Route::get('/package-addons', [PackageAddonController::class, 'index'])->name('api.v1.package-addons.index');
        Route::post('/package-addons/checkout', [PackageAddonController::class, 'checkout'])->name('api.v1.package-addons.checkout');
        Route::post('/package-addons/{addon}/purchase', [PackageAddonController::class, 'purchase'])->name('api.v1.package-addons.purchase');
        // The one-time free-trial voucher a plan membership grants for its add-on.
        Route::post('/package-addons/{addon}/trial', [PackageAddonController::class, 'claimTrial'])->name('api.v1.package-addons.trial');
        Route::post('/package-addons/{paymentIntent}/check', [PackageAddonController::class, 'check'])->name('api.v1.package-addons.check');
        Route::get('/me/package-addons', [PackageAddonController::class, 'mine'])->name('api.v1.package-addons.mine');
        Route::get('/review-tasks/{task}/addon-check', [PackageAddonController::class, 'reviewEligibility'])->name('api.v1.review-tasks.addon-check');
        Route::post('/me/subscription-questionnaire', [SubscriptionController::class, 'submitQuestionnaire'])->name('api.v1.me.subscription-questionnaire');
        Route::get('/notifications', [NotificationController::class, 'index'])->name('api.v1.notifications.index');
        Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount'])->name('api.v1.notifications.unread-count');
        Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('api.v1.notifications.read');
        Route::post('/devices', [NotificationController::class, 'registerDevice'])->name('api.v1.devices.store');
        Route::delete('/devices/{device}', [NotificationController::class, 'revokeDevice'])->name('api.v1.devices.revoke');
        Route::get('/me/notification-preferences', [NotificationController::class, 'preferences'])->name('api.v1.notifications.preferences');
        Route::put('/me/notification-preferences', [NotificationController::class, 'updatePreferences'])->name('api.v1.notifications.preferences.update');
        Route::post('/topups/manual-deposits', [TopupController::class, 'submitManualDeposit'])->name('api.v1.topups.manual-deposits.store');
        Route::get('/me/manual-deposits', [TopupController::class, 'mine'])->name('api.v1.topups.manual-deposits.index');
        Route::get('/me/topups', [TopupController::class, 'topups'])->name('api.v1.topups.index');
        Route::post('/topups/checkout', [TopupController::class, 'initializeGateway'])->name('api.v1.topups.checkout');
        Route::post('/topups/{paymentIntent}/check', [TopupController::class, 'check'])->name('api.v1.topups.check');
        Route::post('/topups/{paymentIntent}/cancel', [TopupController::class, 'cancel'])->name('api.v1.topups.cancel');
        Route::get('/topups/{paymentIntent}/status', [TopupController::class, 'status'])->name('api.v1.topups.status');

    });

    Route::middleware(['auth:sanctum', 'admin.account'])->prefix('admin')->name('api.v1.admin.')->group(function (): void {
        Route::get('/support-tickets', [SupportTicketController::class, 'adminIndex'])->middleware('admin.role:support')->name('support-tickets.index');
        Route::get('/support-tickets/{ticket}', [SupportTicketController::class, 'adminShow'])->middleware('admin.role:support')->name('support-tickets.show');
        Route::post('/support-tickets/{ticket}/messages', [SupportTicketController::class, 'adminReply'])->middleware('throttle:30,1')->middleware('admin.role:support')->name('support-tickets.reply');
        Route::patch('/support-tickets/{ticket}', [SupportTicketController::class, 'adminUpdate'])->middleware('admin.role:support')->name('support-tickets.update');
        Route::get('/announcements', [AdminAnnouncementController::class, 'index'])->middleware('admin.role:content')->name('announcements.index');
        Route::post('/announcements', [AdminAnnouncementController::class, 'store'])->middleware('admin.role:content')->name('announcements.store');
        Route::patch('/announcements/{announcement}', [AdminAnnouncementController::class, 'update'])->middleware('admin.role:content')->name('announcements.update');
        Route::delete('/announcements/{announcement}', [AdminAnnouncementController::class, 'destroy'])->middleware('admin.role:content')->name('announcements.destroy');
        Route::get('/me', [AdminAuthController::class, 'me'])->name('me');
        Route::post('/auth/logout', [AdminAuthController::class, 'logout'])->name('auth.logout');
        Route::get('/app-versions', [AppVersionController::class, 'index'])->middleware('admin.role:content')->name('app-versions.index');
        Route::post('/app-versions', [AppVersionController::class, 'store'])->middleware('admin.role:content')->name('app-versions.store');
        Route::patch('/app-versions/{appVersion}', [AppVersionController::class, 'update'])->middleware('admin.role:content')->name('app-versions.update');
        Route::delete('/app-versions/{appVersion}', [AppVersionController::class, 'destroy'])->middleware('admin.role:content')->name('app-versions.destroy');
        Route::get('/moderation/reviews', [ModerationController::class, 'reviews'])->middleware('admin.role:moderation.reviews')->name('moderation.reviews');
        Route::get('/app-reports', [AppReportController::class, 'adminIndex'])->middleware('admin.role:moderation.reports')->name('app-reports.index');
        Route::get('/campaign-orders', [AdminCampaignOrderController::class, 'index'])->middleware('admin.role:campaigns')->name('campaign-orders.index');
        Route::post('/campaign-orders/{order}/decision', [AdminCampaignOrderController::class, 'decide'])->middleware('admin.role:campaigns')->name('campaign-orders.decision');
        Route::patch('/app-reports/{report}', [AppReportController::class, 'adminUpdate'])->middleware('admin.role:moderation.reports')->name('app-reports.update');
        Route::get('/moderation/shares', [ModerationController::class, 'shares'])->middleware('admin.role:moderation.social')->name('moderation.shares');
        Route::get('/moderation/manual-deposits', [ModerationController::class, 'deposits'])->middleware('admin.role:moderation.deposits')->name('moderation.deposits');
        Route::get('/moderation/withdrawals', [ModerationController::class, 'withdrawals'])->middleware('admin.role:withdrawals')->name('moderation.withdrawals');
        Route::post('/moderation/reviews/{submission}/decision', [ModerationController::class, 'decideReview'])->middleware('admin.role:moderation.reviews')->name('moderation.reviews.decide');
        Route::post('/moderation/shares/{event}/decision', [ModerationController::class, 'decideShare'])->middleware('admin.role:moderation.social')->name('moderation.shares.decide');
        Route::post('/moderation/manual-deposits/{deposit}/decision', [ModerationController::class, 'decideDeposit'])->middleware('admin.role:moderation.deposits')->name('moderation.deposits.decide');
        Route::get('/moderation/manual-deposits/{deposit}/proof', [ModerationController::class, 'depositProof'])->middleware('admin.role:moderation.deposits')->name('moderation.deposits.proof');
        Route::get('/moderation/shares/{event}/proof', [ModerationController::class, 'shareProof'])->middleware('admin.role:moderation.social')->name('moderation.shares.proof');
        Route::post('/moderation/withdrawals/{withdrawal}/settle', [ModerationController::class, 'settleWithdrawal'])->middleware('admin.role:withdrawals')->name('moderation.withdrawals.settle');
        Route::get('/gateway-payments', [AdminGatewayPaymentController::class, 'index'])->middleware('admin.role:gateway-payments')->name('gateway-payments.index');
        Route::get('/gateway-payments/{intent}', [AdminGatewayPaymentController::class, 'show'])->whereNumber('intent')->middleware('admin.role:gateway-payments')->name('gateway-payments.show');
        Route::post('/gateway-payments/{intent}/revalidate', [AdminGatewayPaymentController::class, 'revalidate'])->whereNumber('intent')->middleware('throttle:30,1')->middleware('admin.role:gateway-payments')->name('gateway-payments.revalidate');
        Route::post('/gateway-payments/{intent}/decision', [AdminGatewayPaymentController::class, 'decide'])->whereNumber('intent')->middleware('throttle:30,1')->middleware('admin.role:gateway-payments')->name('gateway-payments.decision');
        Route::get('/gateway-balances', [AdminGatewayPaymentController::class, 'balances'])->middleware('throttle:20,1')->middleware('admin.role:gateway-balances')->name('gateway-balances.index');
        Route::get('/settings', [SystemSettingController::class, 'index'])->middleware('admin.role:settings')->name('settings.index');
        Route::put('/settings/{settingKey}', [SystemSettingController::class, 'update'])->middleware('admin.role:settings')->name('settings.update');
        Route::get('/rank-levels', [UserRankLevelController::class, 'index'])->middleware('admin.role:content.rank-levels')->name('rank-levels.index');
        Route::post('/rank-levels', [UserRankLevelController::class, 'store'])->middleware('admin.role:content.rank-levels')->name('rank-levels.store');
        Route::patch('/rank-levels/{rankLevel}', [UserRankLevelController::class, 'update'])->middleware('admin.role:content.rank-levels')->name('rank-levels.update');
        Route::delete('/rank-levels/{rankLevel}', [UserRankLevelController::class, 'destroy'])->middleware('admin.role:content.rank-levels')->name('rank-levels.destroy');
        Route::get('/apps', [AppCatalogController::class, 'index'])->middleware('admin.role:content')->name('apps.index');
        Route::post('/apps', [AppCatalogController::class, 'store'])->middleware('admin.role:content')->name('apps.store');
        Route::patch('/apps/{app}', [AppCatalogController::class, 'update'])->middleware('admin.role:content')->name('apps.update');
        Route::post('/apps/{app}/screenshots', [AppCatalogController::class, 'addScreenshot'])->middleware('admin.role:content')->name('apps.screenshots.store');
        Route::delete('/apps/{app}/screenshots/{screenshot}', [AppCatalogController::class, 'deleteScreenshot'])->middleware('admin.role:content')->name('apps.screenshots.destroy');
        Route::get('/review-campaigns', [CampaignController::class, 'reviewCampaigns'])->middleware('admin.role:review-campaigns')->name('review-campaigns.index');
        Route::post('/review-campaigns', [CampaignController::class, 'createReviewCampaign'])->middleware('admin.role:review-campaigns')->name('review-campaigns.store');
        Route::patch('/review-campaigns/{campaign}', [CampaignController::class, 'updateReviewCampaign'])->middleware('admin.role:review-campaigns')->name('review-campaigns.update');
        Route::get('/ads', [CampaignController::class, 'ads'])->middleware('admin.role:content')->name('ads.index');
        Route::post('/ads', [CampaignController::class, 'createAd'])->middleware('admin.role:content')->name('ads.store');
        Route::patch('/ads/{ad}', [CampaignController::class, 'updateAd'])->middleware('admin.role:content')->name('ads.update');
        Route::post('/ads/{ad}/approve', [CampaignController::class, 'approveAd'])->middleware('admin.role:content')->name('ads.approve');
        Route::delete('/ads/{ad}', [CampaignController::class, 'destroyAd'])->middleware('admin.role:content')->name('ads.destroy');
        Route::get('/subscription-plans', [SubscriptionPlanController::class, 'index'])->middleware('admin.role:content')->name('subscription-plans.index');
        Route::post('/subscription-plans', [SubscriptionPlanController::class, 'store'])->middleware('admin.role:content')->name('subscription-plans.store');
        Route::get('/subscription-plans/{plan}/subscribers', [SubscriptionPlanController::class, 'subscribers'])->middleware('admin.role:content')->name('subscription-plans.subscribers');
        Route::get('/subscription-groups', [SubscriptionPlanController::class, 'groups'])->middleware('admin.role:content')->name('subscription-groups.index');
        Route::patch('/subscription-groups/{group}', [SubscriptionPlanController::class, 'updateGroup'])->middleware('admin.role:content')->name('subscription-groups.update');
        Route::patch('/subscription-plans/{plan}', [SubscriptionPlanController::class, 'update'])->middleware('admin.role:content')->name('subscription-plans.update');
        Route::get('/package-addons', [AdminPackageAddonController::class, 'index'])->middleware('admin.role:content')->name('package-addons.index');
        Route::post('/package-addons', [AdminPackageAddonController::class, 'store'])->middleware('admin.role:content')->name('package-addons.store');
        Route::patch('/package-addons/{addon}', [AdminPackageAddonController::class, 'update'])->middleware('admin.role:content')->name('package-addons.update');
        Route::get('/package-addons/{addon}/users', [AdminPackageAddonController::class, 'users'])->middleware('admin.role:content')->name('package-addons.users');
        Route::delete('/package-addons/{addon}', [AdminPackageAddonController::class, 'destroy'])->middleware('admin.role:content')->name('package-addons.destroy');
        Route::get('/regions', [RegionController::class, 'index'])->middleware('admin.role:content')->name('regions.index');
        Route::post('/regions', [RegionController::class, 'store'])->middleware('admin.role:content')->name('regions.store');
        Route::patch('/regions/{region}', [RegionController::class, 'update'])->middleware('admin.role:content')->name('regions.update');
        Route::get('/countries', [CountryController::class, 'index'])->middleware('admin.role:content')->name('countries.index');
        Route::post('/countries', [CountryController::class, 'store'])->middleware('admin.role:content')->name('countries.store');
        Route::patch('/countries/{country}', [CountryController::class, 'update'])->middleware('admin.role:content')->name('countries.update');
        Route::get('/withdrawal-options', [WithdrawalOptionController::class, 'index'])->middleware('admin.role:withdrawal-options')->name('withdrawal-options.index');
        Route::post('/withdrawal-options', [WithdrawalOptionController::class, 'store'])->middleware('admin.role:withdrawal-options')->name('withdrawal-options.store');
        Route::patch('/withdrawal-options/{option}', [WithdrawalOptionController::class, 'update'])->middleware('admin.role:withdrawal-options')->name('withdrawal-options.update');
        Route::get('/users', [UserManagementController::class, 'index'])->middleware('admin.role:users')->name('users.index');
        Route::get('/users/{user}', [UserManagementController::class, 'show'])->middleware('admin.role:users')->name('users.show');
        Route::patch('/users/{user}', [UserManagementController::class, 'update'])->middleware('admin.role:users.manage')->name('users.update');
        Route::post('/users/{user}/wallet-adjustments', [UserManagementController::class, 'walletAdjustment'])->middleware('throttle:12,1')->middleware('admin.role:users.wallet')->name('users.wallet-adjustments.store');
        Route::post('/users/{user}/reset-password', [UserManagementController::class, 'resetPassword'])->middleware('throttle:6,1')->middleware('admin.role:users.manage')->name('users.reset-password');
        Route::delete('/users/{user}', [UserManagementController::class, 'destroy'])->middleware('admin.role:users.manage')->name('users.destroy');
        Route::post('/users/{user}/restore', [UserManagementController::class, 'restore'])->middleware('admin.role:users.manage')->name('users.restore');
        Route::post('/users/{user}/impersonation', [UserManagementController::class, 'impersonate'])->middleware('throttle:6,1')->middleware('admin.role:users.impersonate')->name('users.impersonation.store');
        Route::get('/review-questions', [QuestionnaireController::class, 'questions'])->middleware('admin.role:content')->name('review-questions.index');
        Route::post('/review-questions', [QuestionnaireController::class, 'createQuestion'])->middleware('admin.role:content')->name('review-questions.store');
        Route::patch('/review-questions/{question}', [QuestionnaireController::class, 'updateQuestion'])->middleware('admin.role:content')->name('review-questions.update');
        Route::get('/review-templates', [QuestionnaireController::class, 'templates'])->middleware('admin.role:content')->name('review-templates.index');
        Route::post('/review-templates', [QuestionnaireController::class, 'createTemplate'])->middleware('admin.role:content')->name('review-templates.store');
        Route::post('/review-templates/{template}/versions', [QuestionnaireController::class, 'createVersion'])->middleware('admin.role:content')->name('review-template-versions.store');
        Route::post('/review-templates/{template}/versions/{version}/publish', [QuestionnaireController::class, 'publishVersion'])->middleware('admin.role:content')->name('review-template-versions.publish');
    });
});
