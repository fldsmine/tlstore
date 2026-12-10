<?php

namespace App\Providers;

use App\Application\Mail\BrevoTransport;
use App\Application\Mail\MailjetTransport;
use App\Application\Mail\ResendTransport;
use App\Application\Settings\EnvironmentFile;
use App\Application\Withdrawals\Providers\BachsPayoutProvider;
use App\Application\Withdrawals\WithdrawalProviders;
use App\Features\Vas\Application\VasProviderRegistry;
use App\Features\Vas\Infrastructure\Providers\VtpassProvider;
use App\Features\Vas\Infrastructure\Providers\VtuNgProvider;
use App\Models\LedgerEntry;
use App\Models\Notification;
use App\Observers\LedgerEntryObserver;
use App\Observers\NotificationObserver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Mailer\Transport\TransportInterface;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The console edits the deployment's .env file; tests bind a temp file.
        $this->app->bind(EnvironmentFile::class, static fn (): EnvironmentFile => new EnvironmentFile(base_path('.env')));

        // VAS upstreams, in fallback order: when the admin's saved choice has no
        // credentials the first configured provider receives the traffic.
        $this->app->singleton(VasProviderRegistry::class, static fn ($app): VasProviderRegistry => new VasProviderRegistry([
            $app->make(VtpassProvider::class),
            $app->make(VtuNgProvider::class),
        ]));

        // Payout providers behind the console's auto-pay actions. Bachs is the
        // only one implemented today; a second one is added here and in
        // `config/trustlens.php → withdrawal_providers`, and the settings picker
        // offers it automatically once its key is saved.
        $this->app->singleton(WithdrawalProviders::class, static fn ($app): WithdrawalProviders => new WithdrawalProviders([
            $app->make(BachsPayoutProvider::class),
        ]));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $general = gs();
        config(['settings' => $general]);

        // Brevo's dashboard key is an API key, so the provider is a transport
        // that posts to https://api.brevo.com/v3/smtp/email instead of an SMTP
        // relay. Registered here (not in a service provider of its own) because
        // `mail.mailers.brevo.transport` is the only thing that refers to it.
        Mail::extend('brevo', static fn (array $config): TransportInterface => new BrevoTransport(
            (string) ($config['api_key'] ?? ''),
            (string) ($config['base_url'] ?? 'https://api.brevo.com'),
            (int) ($config['timeout'] ?? 15),
        ));
        Mail::extend('mailjet', static fn (array $config): TransportInterface => new MailjetTransport(
            (string) ($config['api_key'] ?? ''),
            (string) ($config['secret_key'] ?? ''),
            (string) ($config['base_url'] ?? 'https://api.mailjet.com'),
            (int) ($config['timeout'] ?? 15),
        ));
        Mail::extend('resend', static fn (array $config): TransportInterface => new ResendTransport(
            (string) ($config['api_key'] ?? ''),
            (string) ($config['base_url'] ?? 'https://api.resend.com'),
            (int) ($config['timeout'] ?? 15),
        ));

        // Cache-busting version, exposed to every view as $assetVersion and
        // consumed by versioned_asset() / asset_version(). A composer (not
        // View::share) keeps the variable honest when the config value changes
        // inside the same process, e.g. in tests.
        View::composer('*', static function (\Illuminate\View\View $view): void {
            $view->with('assetVersion', asset_version());
        });

        RateLimiter::for('withdrawal-request', function (Request $request): Limit {
            $userId = $request->user()?->getAuthIdentifier();

            return Limit::perMinute(8)->by($userId ? 'withdrawal-user:'.$userId : $request->ip());
        });

        // The public contact form is unauthenticated: cap submissions per source
        // address *and* per email address so one script cannot flood the inbox.
        RateLimiter::for('guest-support', function (Request $request): array {
            $email = mb_strtolower(trim((string) $request->input('email', '')));

            return [
                Limit::perMinute(4)->by('guest-support-ip:'.$request->ip()),
                Limit::perHour(6)->by('guest-support-email:'.sha1($email)),
            ];
        });

        // Administrator sign-in is a high-value target: throttle per account
        // *and* per source address, so neither password spraying across many
        // accounts nor repeated attempts against one account get more than a
        // handful of tries per minute.
        RateLimiter::for('admin-auth', function (Request $request): array {
            $email = mb_strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(5)->by('admin-auth:'.sha1($email.'|'.$request->ip())),
                Limit::perMinute(20)->by('admin-auth-ip:'.$request->ip()),
            ];
        });
        Notification::observe(NotificationObserver::class);
        LedgerEntry::observe(LedgerEntryObserver::class);
    }
}
