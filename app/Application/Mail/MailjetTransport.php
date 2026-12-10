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

/** Sends Laravel mail through Mailjet's v3.1 transactional email API. */
final class MailjetTransport implements TransportInterface
{
    private const MAPPED_HEADERS = [
        'to', 'cc', 'bcc', 'from', 'sender', 'reply-to', 'subject', 'date',
        'message-id', 'mime-version', 'content-type', 'content-transfer-encoding',
        'content-disposition', 'return-path',
    ];

    public function __construct(
        private readonly string $apiKey,
        private readonly string $secretKey,
        private readonly string $baseUrl = 'https://api.mailjet.com',
        private readonly int $timeoutSeconds = 15,
    ) {}

    public function __toString(): string
    {
        return 'mailjet+api://api.mailjet.com/v3.1/send';
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if (! $message instanceof Message) {
            throw new TransportException('The Mailjet API transport needs a MIME message; raw RFC 822 sending is not supported.');
        }

        if (trim($this->apiKey) === '' || trim($this->secretKey) === '') {
            throw new TransportException('Mailjet API credentials are missing. Set MAILJET_API_KEY and MAILJET_SECRET_KEY in the server environment.');
        }

        $envelope ??= $message->getEnvelope();
        $payload = ['Messages' => [$this->messagePayload($message, $envelope)]];

        try {
            $response = Http::withBasicAuth($this->apiKey, $this->secretKey)
                ->acceptJson()
                ->asJson()
                ->timeout($this->timeoutSeconds)
                ->connectTimeout(min(5, $this->timeoutSeconds))
                ->post($this->endpoint(), $payload);
        } catch (ConnectionException $error) {
            throw new TransportException('Mailjet API could not be reached at '.$this->endpoint().': '.$error->getMessage(), 0, $error);
        }

        if (! $response->successful()) {
            throw new TransportException($this->refusal($response));
        }

        $messages = $response->json('Messages');
        $result = is_array($messages) ? ($messages[0] ?? null) : null;
        if (is_array($result) && strtolower((string) ($result['Status'] ?? '')) !== 'success') {
            $errors = $result['Errors'] ?? [];
            $detail = is_array($errors) && isset($errors[0]['ErrorMessage'])
                ? (string) $errors[0]['ErrorMessage']
                : 'Mailjet did not accept the message.';
            throw new TransportException('Mailjet refused the message: '.$detail);
        }

        return new SentMessage($message, $envelope);
    }

    public function endpoint(): string
    {
        $base = rtrim(trim($this->baseUrl) !== '' ? trim($this->baseUrl) : 'https://api.mailjet.com', '/');

        return str_ends_with($base, '/v3.1') ? $base.'/send' : $base.'/v3.1/send';
    }

    /** @return array<string, mixed> */
    public function messagePayload(Message $message, Envelope $envelope): array
    {
        $headers = $message->getHeaders();
        $to = $this->mailboxes($headers->get('To'));
        $cc = $this->mailboxes($headers->get('Cc'));

        $visible = array_map(static fn (array $box): string => mb_strtolower($box['Email']), array_merge($to, $cc));
        $bcc = [];
        foreach ($envelope->getRecipients() as $recipient) {
            $email = mb_strtolower($recipient->getAddress());
            if (! in_array($email, $visible, true)) {
                $bcc[$email] = $this->mailbox($recipient);
            }
        }
        $bcc = array_values($bcc);

        // Mailjet requires a To recipient; use an envelope recipient for bcc-only mail.
        if ($to === [] && $bcc !== []) {
            $to[] = array_shift($bcc);
        }
        if ($to === []) {
            throw new TransportException('Mailjet requires at least one recipient.');
        }

        $body = ['html' => null, 'text' => null, 'attachments' => [], 'inline' => []];
        $this->collectBodies($message->getBody(), $body);

        $payload = [
            'From' => $this->mailbox($envelope->getSender()),
            'To' => $to,
            'Subject' => (string) ($headers->get('Subject')?->getBody() ?? ''),
        ];
        if ($cc !== []) $payload['Cc'] = $cc;
        if ($bcc !== []) $payload['Bcc'] = $bcc;

        $replyTo = $this->mailboxes($headers->get('Reply-To'));
        if ($replyTo !== []) $payload['ReplyTo'] = $replyTo[0];
        if ($body['html'] !== null) $payload['HTMLPart'] = $body['html'];
        if ($body['text'] !== null) $payload['TextPart'] = $body['text'];
        if ($body['html'] === null && $body['text'] === null) $payload['HTMLPart'] = '';
        if ($body['attachments'] !== []) $payload['Attachments'] = $body['attachments'];
        if ($body['inline'] !== []) $payload['InlinedAttachments'] = $body['inline'];

        $custom = $this->customHeaders($message);
        if ($custom !== []) $payload['Headers'] = $custom;

        return $payload;
    }

    /** @param array{html: ?string, text: ?string, attachments: array<int, array<string, string>>, inline: array<int, array<string, string>>} $out */
    private function collectBodies(?AbstractPart $part, array &$out): void
    {
        if ($part === null) return;

        if ($part instanceof DataPart) {
            $attachment = [
                'ContentType' => $part->getMediaType().'/'.$part->getMediaSubtype(),
                'Filename' => $part->getFilename() ?: 'attachment',
                'Base64Content' => base64_encode($part->getBody()),
            ];
            if ($part->getDisposition() === 'inline') {
                $attachment['ContentID'] = trim($part->getContentId(), '<>');
                $out['inline'][] = $attachment;
            } else {
                $out['attachments'][] = $attachment;
            }
            return;
        }

        if ($part instanceof TextPart) {
            $subtype = mb_strtolower($part->getMediaSubtype());
            if ($subtype === 'html') $out['html'] ??= $this->partText($part);
            else $out['text'] ??= $this->partText($part);
            return;
        }

        if ($part instanceof AbstractMultipartPart) {
            foreach ($part->getParts() as $child) $this->collectBodies($child, $out);
        }
    }

    private function partText(TextPart $part): string
    {
        $body = $part->getBody();
        $charset = mb_strtolower((string) $part->getPreparedHeaders()->getHeaderParameter('Content-Type', 'charset'));
        if ($charset !== '' && $charset !== 'utf-8' && function_exists('mb_convert_encoding')) {
            return (string) mb_convert_encoding($body, 'UTF-8', $charset);
        }
        return $body;
    }

    /** @return array<int, array{Email: string, Name?: string}> */
    private function mailboxes(mixed $header): array
    {
        if ($header instanceof MailboxListHeader) {
            return array_map(fn (Address $address): array => $this->mailbox($address), $header->getAddresses());
        }
        if ($header instanceof MailboxHeader) return [$this->mailbox($header->getAddress())];
        return [];
    }

    /** @return array{Email: string, Name?: string} */
    private function mailbox(Address $address): array
    {
        $box = ['Email' => $address->getAddress()];
        if ($address->getName() !== '') $box['Name'] = $address->getName();
        return $box;
    }

    /** @return array<string, string> */
    private function customHeaders(Message $message): array
    {
        $custom = [];
        foreach ($message->getHeaders()->all() as $header) {
            if (! $header instanceof UnstructuredHeader || in_array(mb_strtolower($header->getName()), self::MAPPED_HEADERS, true)) continue;
            $custom[$header->getName()] = $header->getBody();
        }
        return $custom;
    }

    private function refusal(Response $response): string
    {
        $body = $response->json();
        $messages = is_array($body) ? ($body['Messages'] ?? null) : null;
        $errors = is_array($messages) ? ($messages[0]['Errors'] ?? []) : [];
        $reason = is_array($errors) && isset($errors[0]['ErrorMessage']) ? (string) $errors[0]['ErrorMessage'] : '';
        if ($reason === '') $reason = trim(mb_substr((string) $response->body(), 0, 400)) ?: 'no reason given';

        $hint = match ($response->status()) {
            401 => ' Check MAILJET_API_KEY and MAILJET_SECRET_KEY.',
            400 => ' Check the sender is validated in Mailjet and the recipient/message fields are valid.',
            429 => ' Mailjet rate limit reached; retry later.',
            default => '',
        };
        return 'Mailjet refused the message [HTTP '.$response->status().']: '.$reason.'.'.$hint;
    }
}
