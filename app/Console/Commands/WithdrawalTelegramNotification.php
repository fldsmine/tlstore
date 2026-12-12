<?php

namespace App\Console\Commands;

use App\Application\Receipts\WithdrawalReceiptFile;
use App\Application\Telegram\TelegramClient;
use App\Application\Telegram\TelegramDispatcher;
use App\Application\Telegram\TelegramNotifier;
use App\Application\Telegram\TelegramSettings;
use App\Models\TelegramMessage;
use App\Models\WithdrawalRequest;
use Illuminate\Console\Command;

/**
 * Sends one withdrawal notification immediately, instead of waiting for the
 * queue worker that the automatic jobs rely on.
 *
 * Exists for two moments: proving a freshly configured bot really posts to the
 * group (the failure the console cannot show — "bot is not a member of the
 * chat", "chat not found", a revoked token — is printed here verbatim), and
 * re-sending a single message without touching the withdrawal itself.
 *
 *     php artisan telegram:withdrawal --dry-run
 *     php artisan telegram:withdrawal
 *     php artisan telegram:withdrawal 42 --event=paid
 */
class WithdrawalTelegramNotification extends Command
{
    protected $signature = 'telegram:withdrawal
        {withdrawal? : Withdrawal request id (defaults to the most recent one)}
        {--event= : request|paid|rejected (defaults to the withdrawal\'s own state)}
        {--resend : Deliver even if this message was already marked sent}
        {--dry-run : Print the chat, the message and the attachment without calling Telegram}';

    protected $description = 'Send a withdrawal request/decision Telegram notification now (bypassing the queue)';

    public function handle(
        TelegramSettings $settings,
        TelegramNotifier $notifier,
        TelegramDispatcher $dispatcher,
        TelegramClient $client,
        WithdrawalReceiptFile $receipts,
    ): int {
        if (! $settings->configured()) {
            $this->error('Telegram is not configured. Set TELEGRAM_NOTIFY_BOT_TOKEN and TELEGRAM_NOTIFY_CHAT_ID (or save them under Platform content → Telegram messaging).');

            return self::FAILURE;
        }

        $chatId = (string) $settings->chatId();
        $this->line('Bot: <info>'.($settings->maskedToken() ?? 'unknown').'</info>  Chat: <info>'.$chatId.'</info>');

        $withdrawal = $this->withdrawal();
        if ($withdrawal === null) {
            return self::FAILURE;
        }

        $event = $this->event($withdrawal);
        if ($event === null) {
            return self::FAILURE;
        }

        $this->line('Withdrawal <info>#'.$withdrawal->id.'</info> ('.$this->status($withdrawal).'), event: <info>'.$event.'</info>');

        $switch = $event === 'request'
            ? $settings->withdrawalNotificationsEnabled()
            : $settings->withdrawalStatusUpdatesEnabled();
        if (! $switch) {
            $this->warn('That automatic notification is switched off, so the queue would skip it. Sending anyway to prove the bot works.');
        }

        $kind = $event === 'request' ? TelegramMessage::KIND_WITHDRAWAL_REQUEST : TelegramMessage::KIND_WITHDRAWAL_STATUS;
        $dedupeKey = $event === 'request'
            ? 'withdrawal-request:'.$withdrawal->id
            : 'withdrawal-status:'.$withdrawal->id.':'.$event;
        // A decision message describes the decision being asked about, even when
        // the row has not been settled yet: `--event=paid` must not print
        // "WITHDRAWAL PENDING".
        $described = $withdrawal;
        if ($event !== 'request' && $this->status($withdrawal) !== $event) {
            $described = clone $withdrawal;
            $described->status = $event;
        }
        $body = $event === 'request' ? $notifier->withdrawalRequest($withdrawal) : $notifier->withdrawalDecision($described);

        $existing = TelegramMessage::query()->where('dedupe_key', $dedupeKey)->first();
        if ($existing?->status === TelegramMessage::STATUS_SENT && ! $this->option('resend')) {
            $this->info('Already sent'.($existing->sent_at ? ' at '.$existing->sent_at->toDateTimeString() : '').' (message '.$existing->telegram_message_id.'). Use --resend to send it again.');

            return self::SUCCESS;
        }

        $attachment = null;
        if ($event === 'request' && ! $this->option('dry-run')) {
            $attachment = $receipts->make($withdrawal);
            if ($attachment === null) {
                $this->warn('The receipt could not be rendered; the message will be sent as text (check the log for telegram.receipt_render_failed).');
            }
        }

        $this->newLine();
        $this->line($body);
        $this->newLine();
        $this->line($attachment === null
            ? ($this->option('dry-run')
                ? 'Attachment: <comment>the receipt is rendered on a real send</comment>'
                : 'Attachment: <comment>none</comment>')
            : 'Attachment: <info>'.$attachment['type'].'</info> '.$attachment['relative']);

        if ($this->option('dry-run')) {
            $this->newLine();
            $this->info('Dry run: nothing was sent.');

            return self::SUCCESS;
        }

        $message = $existing ?? new TelegramMessage(['dedupe_key' => $dedupeKey]);
        $message->fill([
            'kind' => $kind,
            'chat_id' => $chatId,
            'body' => $body,
            'attachment_type' => $attachment['type'] ?? null,
            'attachment_path' => $attachment['relative'] ?? null,
            'status' => TelegramMessage::STATUS_QUEUED,
            'error' => null,
            'withdrawal_request_id' => $withdrawal->id,
            'meta' => array_filter([
                'delete_after_send' => $attachment !== null,
                'disable_web_page_preview' => true,
                'sent_from_command' => true,
            ], static fn ($value): bool => $value !== null),
        ])->save();

        // Who the bot is and whether it may post here: the two failures that
        // look like "nothing was sent" from the admin console.
        $me = $client->getMe();
        if ($me->ok) {
            $this->line('Bot username: <info>@'.(string) ($me->result()['username'] ?? 'unknown').'</info>');
        } else {
            $this->warn('getMe failed: '.$me->error);
        }

        $result = $dispatcher->deliver($message);

        if ($result->failed()) {
            $this->error('Telegram rejected the message: '.$result->error);
            $this->line('Row #'.$message->id.' in telegram_messages is marked failed; the details are in the log.');

            return self::FAILURE;
        }

        $this->info('Sent. Telegram message id '.$result->messageId.', logged as row #'.$message->id.'.');

        return self::SUCCESS;
    }

    private function withdrawal(): ?WithdrawalRequest
    {
        $id = $this->argument('withdrawal');

        $query = WithdrawalRequest::query()->with(['user:id,full_name,username', 'wallet:id,wallet_type', 'option:id,name']);

        $withdrawal = $id === null
            ? $query->latest('id')->first()
            : $query->find((int) $id);

        if ($withdrawal === null) {
            $this->error($id === null
                ? 'There is no withdrawal request to notify about.'
                : 'Withdrawal #'.(int) $id.' does not exist.');

            return null;
        }

        return $withdrawal;
    }

    /** `status` is cast to a backed enum; never string-cast it directly. */
    private function status(WithdrawalRequest $withdrawal): string
    {
        $status = $withdrawal->status;

        return $status instanceof \BackedEnum ? (string) $status->value : (string) $status;
    }

    private function event(WithdrawalRequest $withdrawal): ?string
    {
        $status = $this->status($withdrawal);
        $event = $this->option('event');
        $event = is_string($event) && trim($event) !== '' ? strtolower(trim($event)) : match (true) {
            in_array($status, ['pending', 'processing'], true) => 'request',
            default => $status,
        };

        if (! in_array($event, ['request', 'paid', 'rejected'], true)) {
            $this->error('--event must be request, paid or rejected (withdrawal #'.$withdrawal->id.' is '.$status.').');

            return null;
        }

        if ($event !== 'request' && $event !== $status) {
            $this->warn('Withdrawal #'.$withdrawal->id.' is '.$status.'; the message will read as a '.$event.' decision. The automatic job only posts it once that decision is actually made.');
        }

        return $event;
    }
}
