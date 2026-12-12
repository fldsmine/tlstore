<?php

namespace Tests\Feature;

use App\Application\Actions\Moderation\SettleWithdrawal;
use App\Application\Actions\Wallets\RequestWithdrawal;
use App\Application\Telegram\TelegramSettings;
use App\Enums\WalletType;
use App\Models\Admin;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WithdrawalOption;
use App\Models\WithdrawalRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * `php artisan telegram:withdrawal` — the one-shot send used to prove a freshly
 * configured bot really posts to the group, and to resend a single message
 * without touching the withdrawal.
 */
class WithdrawalTelegramNotificationCommandTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '987654321:AAHcommand-bot-token-0123456789';

    private const CHAT = '@tlstore_dev';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Http::preventStrayRequests();

        // The queue is synchronous under test: fake it so the automatic jobs do
        // not send first, leaving the command as the only sender.
        Queue::fake();
    }

    public function test_a_dry_run_shows_the_message_without_sending_it(): void
    {
        $this->configureTelegram();
        Http::fake();

        $withdrawal = $this->requestWithdrawal($this->user(), settle: false);

        $this->artisan('telegram:withdrawal', ['withdrawal' => $withdrawal->id, '--dry-run' => true])
            ->expectsOutputToContain('NEW WITHDRAWAL REQUEST')
            ->expectsOutputToContain('NGN 500.00')
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(0, TelegramMessage::query()->count());
    }

    public function test_it_posts_the_request_with_the_receipt_and_records_it(): void
    {
        $this->configureTelegram();
        $sent = [];
        Http::fake(function ($request) use (&$sent) {
            $sent[] = ['url' => $request->url(), 'body' => (string) $request->body()];

            return Http::response(['ok' => true, 'result' => ['message_id' => 77]], 200);
        });

        $withdrawal = $this->requestWithdrawal($this->user(), settle: false);

        $this->artisan('telegram:withdrawal', ['withdrawal' => $withdrawal->id])
            ->expectsOutputToContain('Sent. Telegram message id 77')
            ->assertSuccessful();

        $message = TelegramMessage::query()->firstOrFail();
        $this->assertSame(TelegramMessage::KIND_WITHDRAWAL_REQUEST, $message->kind);
        $this->assertSame(TelegramMessage::STATUS_SENT, $message->status);
        $this->assertSame(77, $message->telegram_message_id);
        $this->assertSame($withdrawal->id, $message->withdrawal_request_id);
        $this->assertSame('withdrawal-request:'.$withdrawal->id, $message->dedupe_key);
        $this->assertSame(self::CHAT, $message->chat_id);
        $this->assertContains($message->attachment_type, ['photo', 'document']);

        $delivery = collect($sent)->first(fn (array $call) => (bool) preg_match('#/(sendPhoto|sendDocument)$#', $call['url']));
        $this->assertNotNull($delivery, 'The receipt must be attached to the request post.');
        $this->assertStringContainsString('name="'.$message->attachment_type.'"', $delivery['body']);
        $this->assertStringContainsString('NEW WITHDRAWAL REQUEST', $delivery['body']);
    }

    public function test_it_posts_the_paid_status_for_a_settled_withdrawal(): void
    {
        $this->configureTelegram();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 81]])]);

        $withdrawal = $this->requestWithdrawal($this->user(), settle: true);

        $this->artisan('telegram:withdrawal', ['withdrawal' => $withdrawal->id, '--event' => 'paid'])
            ->expectsOutputToContain('Sent. Telegram message id 81')
            ->assertSuccessful();

        $message = TelegramMessage::query()->where('kind', TelegramMessage::KIND_WITHDRAWAL_STATUS)->firstOrFail();
        $this->assertSame('withdrawal-status:'.$withdrawal->id.':paid', $message->dedupe_key);
        $this->assertStringContainsString('WITHDRAWAL PAID', (string) $message->body);
    }

    public function test_a_rejected_delivery_prints_the_telegram_error_and_marks_the_row_failed(): void
    {
        $this->configureTelegram();
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Forbidden: bot is not a member of the channel chat'], 403),
        ]);

        $withdrawal = $this->requestWithdrawal($this->user(), settle: false);

        $this->artisan('telegram:withdrawal', ['withdrawal' => $withdrawal->id])
            ->expectsOutputToContain('bot is not a member of the channel chat')
            ->assertExitCode(1);

        $message = TelegramMessage::query()->firstOrFail();
        $this->assertSame(TelegramMessage::STATUS_FAILED, $message->status);
        $this->assertStringContainsString('bot is not a member', (string) $message->error);
    }

    public function test_it_refuses_to_run_before_the_bot_is_configured(): void
    {
        Http::fake();

        $withdrawal = $this->requestWithdrawal($this->user(), settle: false);

        $this->artisan('telegram:withdrawal', ['withdrawal' => $withdrawal->id])
            ->expectsOutputToContain('Telegram is not configured')
            ->assertExitCode(1);

        Http::assertNothingSent();
        $this->assertSame(0, TelegramMessage::query()->count());
    }

    public function test_it_defaults_to_the_most_recent_withdrawal_and_skips_a_sent_message(): void
    {
        $this->configureTelegram();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 90]])]);

        $this->requestWithdrawal($this->user(), settle: false);

        $this->artisan('telegram:withdrawal')->assertSuccessful();
        $this->artisan('telegram:withdrawal')
            ->expectsOutputToContain('Already sent')
            ->assertSuccessful();

        $this->assertSame(1, TelegramMessage::query()->count());
    }

    private function requestWithdrawal(User $user, bool $settle): WithdrawalRequest
    {
        $wallet = Wallet::query()->create([
            'user_id' => $user->id,
            'wallet_type' => WalletType::Referral,
            'currency' => 'NGN',
            'status' => 'active',
        ]);
        $wallet->forceFill(['balance_minor' => 1000000])->save();

        $option = WithdrawalOption::query()->create([
            'option_id' => 'bank-transfer-'.Str::lower(Str::random(6)),
            'name' => 'Bank transfer',
            'fields' => ['account_number', 'bank_name'],
            'currency' => 'NGN',
            'tax' => 0,
            'min_withdrawal' => 0,
            'is_available' => true,
            'order' => 0,
        ]);

        $withdrawal = app(RequestWithdrawal::class)->handle(
            $user,
            $wallet->id,
            $option->id,
            50000,
            ['account_number' => '0123456789', 'bank_name' => 'GTBank'],
            'wd-'.Str::uuid(),
        );

        if ($settle) {
            app(SettleWithdrawal::class)->handle($this->admin(), $withdrawal, 'paid', 'BANK-REF-7788', null);
        }

        return $withdrawal->refresh();
    }

    private function configureTelegram(): void
    {
        $admin = $this->admin();
        $settings = app(TelegramSettings::class);
        $settings->saveToken(self::TOKEN, $admin->id);
        $settings->saveChatId(self::CHAT, $admin->id);
        $settings->saveFlag(TelegramSettings::ENABLED, true, $admin->id);
        $settings->saveFlag(TelegramSettings::ANNOUNCEMENTS, true, $admin->id);
        $settings->saveFlag(TelegramSettings::WITHDRAWALS, true, $admin->id);
        $settings->saveFlag(TelegramSettings::STATUS_UPDATES, true, $admin->id);
        $settings->forgetCachedValues();
    }

    private function user(): User
    {
        return User::query()->create([
            'full_name' => 'Telegram Notify User',
            'username' => 'tg-'.Str::lower(Str::random(8)),
            'email' => Str::lower(Str::random(8)).'@example.test',
            'preferred_currency' => 'NGN',
            'wallet_currency' => 'NGN',
            'role' => 'reviewer',
            'status' => 'active',
        ]);
    }

    private function admin(): Admin
    {
        return Admin::query()->firstOrCreate(
            ['email' => 'telegram-admin@tlstore.test'],
            [
                'full_name' => 'Telegram Admin',
                'password' => 'StrongPassword!2345',
                'role' => 'super_admin',
                'status' => 'active',
            ],
        );
    }
}
