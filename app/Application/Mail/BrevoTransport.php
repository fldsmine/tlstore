<?php

declare(strict_types=1);

namespace App\Application\Mail;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Header\MailboxHeader;
use Symfony\Component\Mime\Header\MailboxListHeader;
use Symfony\Component\Mime\Header\UnstructuredHeader;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\Part\AbstractMultipartPart;
use Symfony\Component\Mime\Part\AbstractPart;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\TextPart;
use Symfony\Component\Mime\RawMessage;

/**
 * Brevo (formerly Sendinblue) mail transport over its HTTPS API.
 *
 * Brevo's dashboard key (`xkeysib-…`) is an API key, not an SMTP password, so
 * the platform posts the message to `POST /v3/smtp/email` instead of opening a
 * socket. That keeps outbound port 587 off the requirement list and avoids a
 * provider package: the payload Brevo wants is small and this class is the
 * whole adapter. Hosts that only allow SMTP can use Brevo's relay through the
 * plain `smtp` mailer instead — see docs/mail-brevo.md.
 *
 * One message becomes one API call. Anything Brevo refuses is surfaced as a
 * Symfony `TransportException` carrying Brevo's own `code`/`message`, so the
 * admin console's test send says *why* (unverified sender, revoked key) rather
 * than "the mail failed".
 */
final class BrevoTransport implements TransportInterface
{
    /** Headers that map onto their own Brevo payload fields. */
    private const MAPPED_HEADERS = [
        'to', 'cc', 'bcc', 'from', 'sender', 'reply-to', 'subject', 'date',
        'message-id', 'mime-version', 'content-type', 'content-transfer-encoding',
        'content-disposition', 'return-path',
    ];

    public function __construct(
        private readonly string $apiKey,
        private readonly string $baseUrl = 'https://api.brevo.com',
        private readonly int $timeoutSeconds = 15,
    ) {}

    public function __toString(): string
    {
        return 'brevo+api://api.brevo.com';
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if (! $message instanceof Message) {
            throw new TransportException('The Brevo transport needs a MIME message; raw RFC 822 sending is not supported.');
        }

        if (trim($this->apiKey) === '') {
            throw new TransportException('Brevo has no API key. Set BREVO_API_KEY in the server environment, or paste it under Admin → Settings → Environment → Mail transport → Brevo.');
        }

        $envelope ??= $message->getEnvelope();
        $payload = $this->payload($message, $envelope);

        try {
            $response = Http::withHeaders([
                'api-key' => $this->apiKey,
                'accept' => 'application/json',
            ])
                ->timeout($this->timeoutSeconds)
                ->connectTimeout(min(5, $this->timeoutSeconds))
                ->asJson()
                ->post($this->endpoint(), $payload);
        } catch (ConnectionException $error) {
            throw new TransportException('Brevo could not be reached at '.$this->endpoint().': '.$error->getMessage(), 0, $error);
        }

        if (! $response->successful()) {
            throw new TransportException($this->refusal($response));
        }

        // Brevo answers 201 with `{"messageId": "<…@smtp-relay.mailin.fr>"}`.
        // SentMessage re-derives the message id from the message headers, which
        // is what the rest of the application logs, so nothing more to carry.
        return new SentMessage($message, $envelope);
    }

    /**
     * `https://api.brevo.com` and `https://api.brevo.com/v3` both work, with or
     * without the trailing slash an operator copied from the dashboard.
     */
    public function endpoint(): string
    {
        $base = rtrim(trim($this->baseUrl) !== '' ? trim($this->baseUrl) : 'https://api.brevo.com', '/');

        return str_ends_with($base, '/v3') ? $base.'/smtp/email' : $base.'/v3/smtp/email';
    }

    /**
     * The v3 transactional payload. Public so the shape can be asserted in
     * tests without reaching into the private builders.
     *
     * @return array<string, mixed>
     */
    public function payload(Message $message, Envelope $envelope): array
    {
        $headers = $message->getHeaders();

        $to = $this->mailboxes($headers->get('To'));
        $cc = $this->mailboxes($headers->get('Cc'));

        // Bcc lives in the envelope only: it is stripped from the headers of the
        // delivered copy, so everything in the envelope that is not already a
        // visible recipient belongs here.
        $visible = array_map(static fn (array $box): string => mb_strtolower($box['email']), array_merge($to, $cc));
        $bcc = [];
        foreach ($envelope->getRecipients() as $recipient) {
            $email = mb_strtolower($recipient->getAddress());
            if (! in_array($email, $visible, true)) {
                $bcc[$email] = $this->mailbox($recipient);
            }
        }
        $bcc = array_values($bcc);

        // Brevo requires at least one `to`; a bcc-only send (rare, but the mail
        // API allows it) borrows the first envelope recipient.
        if ($to === [] && $bcc !== []) {
            $to[] = array_shift($bcc);
        }

        $body = ['html' => null, 'text' => null, 'attachments' => []];
        $this->collectBodies($message->getBody(), $body);

        $payload = [
            'sender' => $this->mailbox($envelope->getSender()),
            'to' => $to,
            'subject' => (string) ($headers->get('Subject')?->getBody() ?? ''),
        ];

        if ($cc !== []) {
            $payload['cc'] = $cc;
        }
        if ($bcc !== []) {
            $payload['bcc'] = $bcc;
        }

        // Brevo takes a single Reply-To; the first one wins.
        $replyTo = $this->mailboxes($headers->get('Reply-To'));
        if ($replyTo !== []) {
            $payload['replyTo'] = $replyTo[0];
        }

        // Brevo wants one of the two bodies; an HTML mail with no plain-text part
        // is normal for this application, so `htmlContent` is authoritative and
        // `textContent` is only sent when the template actually produced it.
        if ($body['html'] !== null) {
            $payload['htmlContent'] = $body['html'];
        }
        if ($body['text'] !== null) {
            $payload['textContent'] = $body['text'];
        }
        if ($body['html'] === null && $body['text'] === null) {
            $payload['htmlContent'] = '';
        }

        if ($body['attachments'] !== []) {
            $payload['attachment'] = $body['attachments'];
        }

        $custom = $this->customHeaders($message);
        if ($custom !== []) {
            $payload['headers'] = $custom;
        }

        return $payload;
    }

    /**
     * @param  array{html: ?string, text: ?string, attachments: array<int, array{name: string, content: string}>}  $out
     */
    private function collectBodies(?AbstractPart $part, array &$out): void
    {
        if ($part === null) {
            return;
        }

        // DataPart extends TextPart, so attachments are matched first.
        if ($part instanceof DataPart) {
            $out['attachments'][] = [
                'name' => $part->getFilename() ?: 'attachment',
                'content' => base64_encode($part->getBody()),
            ];

            return;
        }

        if ($part instanceof TextPart) {
            $subtype = mb_strtolower($part->getMediaSubtype());

            if ($subtype === 'html') {
                $out['html'] ??= $this->partText($part);
            } else {
                $out['text'] ??= $this->partText($part);
            }

            return;
        }

        if ($part instanceof AbstractMultipartPart) {
            foreach ($part->getParts() as $child) {
                $this->collectBodies($child, $out);
            }
        }
    }

    /**
     * `TextPart::getBody()` returns the raw string; the charset conversion the
     * MIME encoder would do happens here instead, so Brevo always receives UTF-8.
     * Symfony does not expose the charset as a getter, but it is on the prepared
     * `Content-Type` header of every text part.
     */
    private function partText(TextPart $part): string
    {
        $body = $part->getBody();
        $charset = mb_strtolower((string) $part->getPreparedHeaders()->getHeaderParameter('Content-Type', 'charset'));

        if ($charset !== '' && $charset !== 'utf-8' && function_exists('mb_convert_encoding')) {
            return (string) mb_convert_encoding($body, 'UTF-8', $charset);
        }

        return $body;
    }

    /**
     * @return array<int, array{email: string, name?: string}>
     */
    private function mailboxes(mixed $header): array
    {
        if ($header instanceof MailboxListHeader) {
            return array_map(fn (Address $address): array => $this->mailbox($address), $header->getAddresses());
        }

        if ($header instanceof MailboxHeader) {
            return [$this->mailbox($header->getAddress())];
        }

        return [];
    }

    /**
     * @return array{email: string, name?: string}
     */
    private function mailbox(Address $address): array
    {
        $box = ['email' => $address->getAddress()];

        if ($address->getName() !== '') {
            $box['name'] = $address->getName();
        }

        return $box;
    }

    /**
     * X-* style headers are passed through untouched; anything with a mailbox or
     * a MIME meaning is already a payload field and would confuse Brevo.
     *
     * @return array<string, string>
     */
    private function customHeaders(Message $message): array
    {
        $custom = [];

        foreach ($message->getHeaders()->all() as $header) {
            if (! $header instanceof UnstructuredHeader) {
                continue;
            }

            if (in_array(mb_strtolower($header->getName()), self::MAPPED_HEADERS, true)) {
                continue;
            }

            $custom[$header->getName()] = $header->getBody();
        }

        return $custom;
    }

    /**
     * Brevo answers `{"code": "...", "message": "..."}` for refusals. Keep the
     * HTTP status and both fields so the operator can act on the real reason.
     */
    private function refusal(Response $response): string
    {
        $body = $response->json();
        $code = is_array($body) ? (string) ($body['code'] ?? '') : '';
        $reason = is_array($body) ? (string) ($body['message'] ?? '') : '';

        if ($reason === '') {
            $reason = trim(mb_substr((string) $response->body(), 0, 300)) ?: 'no reason given';
        }

        $reason = rtrim($reason, ". \t\n");

        $hint = match (true) {
            $response->status() === 401 => ' Check BREVO_API_KEY: the key is wrong, revoked, or from another account.',
            $response->status() === 400 => ' A 400 usually means the sender address is not verified in Brevo, or an address in the message is malformed.',
            $response->status() === 429 => ' Brevo rate limit reached; the message has to be retried later.',
            default => '',
        };

        $requestId = $response->header('x-request-id');

        return 'Brevo refused the message [HTTP '.$response->status()
            .($code !== '' ? ' '.$code : '')
            .']: '.$reason.'.'.$hint
            .($requestId !== '' ? ' Request id: '.$requestId.'.' : '');
    }
}
