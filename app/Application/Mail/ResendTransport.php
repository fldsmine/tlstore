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

/** Sends Laravel mail through Resend's HTTPS email API. */
final class ResendTransport implements TransportInterface
{
    private const MAPPED_HEADERS = [
        'to', 'cc', 'bcc', 'from', 'sender', 'reply-to', 'subject', 'date',
        'message-id', 'mime-version', 'content-type', 'content-transfer-encoding',
        'content-disposition', 'return-path',
    ];

    public function __construct(
        private readonly string $apiKey,
        private readonly string $baseUrl = 'https://api.resend.com',
        private readonly int $timeoutSeconds = 15,
    ) {}

    public function __toString(): string
    {
        return 'resend+api://api.resend.com/emails';
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if (! $message instanceof Message) {
            throw new TransportException('The Resend API transport needs a MIME message; raw RFC 822 sending is not supported.');
        }
        if (trim($this->apiKey) === '') {
            throw new TransportException('Resend has no API key. Set RESEND_API_KEY in the server environment settings.');
        }

        $envelope ??= $message->getEnvelope();
        try {
            $response = Http::withToken($this->apiKey)
                ->acceptJson()
                ->asJson()
                ->timeout($this->timeoutSeconds)
                ->connectTimeout(min(5, $this->timeoutSeconds))
                ->post($this->endpoint(), $this->payload($message, $envelope));
        } catch (ConnectionException $error) {
            throw new TransportException('Resend API could not be reached at '.$this->endpoint().': '.$error->getMessage(), 0, $error);
        }

        if (! $response->successful()) {
            throw new TransportException($this->refusal($response));
        }

        $id = $response->json('id');
        if (! is_string($id) || $id === '') {
            throw new TransportException('Resend accepted the request without returning an email id.');
        }

        return new SentMessage($message, $envelope);
    }

    public function endpoint(): string
    {
        $base = rtrim(trim($this->baseUrl) !== '' ? trim($this->baseUrl) : 'https://api.resend.com', '/');

        return str_ends_with($base, '/emails') ? $base : $base.'/emails';
    }

    /** @return array<string, mixed> */
    public function payload(Message $message, Envelope $envelope): array
    {
        $headers = $message->getHeaders();
        $to = $this->emails($this->mailboxes($headers->get('To')));
        $cc = $this->emails($this->mailboxes($headers->get('Cc')));

        $visible = array_map('mb_strtolower', array_merge($to, $cc));
        $bcc = [];
        foreach ($envelope->getRecipients() as $recipient) {
            $email = $recipient->getAddress();
            if (! in_array(mb_strtolower($email), $visible, true)) $bcc[] = $email;
        }

        // Resend requires at least one To recipient; support bcc-only messages
        // by using the first envelope recipient as the visible To address.
        if ($to === [] && $bcc !== []) $to[] = array_shift($bcc);
        if ($to === []) throw new TransportException('Resend requires at least one recipient.');

        $body = ['html' => null, 'text' => null, 'attachments' => [], 'inline' => []];
        $this->collectBodies($message->getBody(), $body);

        $payload = [
            'from' => $this->formatAddress($envelope->getSender()),
            'to' => $to,
            'subject' => (string) ($headers->get('Subject')?->getBody() ?? ''),
        ];
        if ($cc !== []) $payload['cc'] = $cc;
        if ($bcc !== []) $payload['bcc'] = $bcc;
        $replyTo = $this->mailboxes($headers->get('Reply-To'));
        if ($replyTo !== []) $payload['reply_to'] = $this->emails($replyTo);
        if ($body['html'] !== null) $payload['html'] = $body['html'];
        if ($body['text'] !== null) $payload['text'] = $body['text'];
        if ($body['html'] === null && $body['text'] === null) $payload['html'] = '';
        if ($body['attachments'] !== []) $payload['attachments'] = $body['attachments'];
        if ($body['inline'] !== []) $payload['attachments'] = array_merge($payload['attachments'] ?? [], $body['inline']);

        $custom = $this->customHeaders($message);
        if ($custom !== []) $payload['headers'] = $custom;

        return $payload;
    }

    /** @param array{html: ?string, text: ?string, attachments: array<int, array<string, string>>, inline: array<int, array<string, string>>} $out */
    private function collectBodies(?AbstractPart $part, array &$out): void
    {
        if ($part === null) return;
        if ($part instanceof DataPart) {
            $attachment = [
                'filename' => $part->getFilename() ?: 'attachment',
                'content' => base64_encode($part->getBody()),
                'content_type' => $part->getMediaType().'/'.$part->getMediaSubtype(),
            ];
            if ($part->getDisposition() === 'inline') {
                $attachment['content_id'] = trim($part->getContentId(), '<>');
                $out['inline'][] = $attachment;
            } else {
                $out['attachments'][] = $attachment;
            }
            return;
        }
        if ($part instanceof TextPart) {
            if (mb_strtolower($part->getMediaSubtype()) === 'html') $out['html'] ??= $this->partText($part);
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

    /** @return array<int, array{email: string, name?: string}> */
    private function mailboxes(mixed $header): array
    {
        if ($header instanceof MailboxListHeader) {
            return array_map(fn (Address $address): array => $this->mailbox($address), $header->getAddresses());
        }
        if ($header instanceof MailboxHeader) return [$this->mailbox($header->getAddress())];
        return [];
    }

    /** @return array{email: string, name?: string} */
    private function mailbox(Address $address): array
    {
        $mailbox = ['email' => $address->getAddress()];
        if ($address->getName() !== '') $mailbox['name'] = $address->getName();
        return $mailbox;
    }

    /** @param array<int, array{email: string, name?: string}> $boxes
     *  @return list<string>
     */
    private function emails(array $boxes): array
    {
        return array_map(static fn (array $box): string => $box['email'], $boxes);
    }

    private function formatAddress(Address $address): string
    {
        return $address->getName() === ''
            ? $address->getAddress()
            : $address->getName().' <'.$address->getAddress().'>';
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
        $message = is_array($body) ? (string) ($body['message'] ?? '') : '';
        $name = is_array($body) ? (string) ($body['name'] ?? '') : '';
        if ($message === '') $message = trim(mb_substr((string) $response->body(), 0, 400)) ?: 'no reason given';
        $hint = $response->status() === 401 ? ' Check RESEND_API_KEY.' : ($response->status() === 403 ? ' Check that the sender domain is verified in Resend.' : '');
        return 'Resend refused the message [HTTP '.$response->status().($name !== '' ? ' '.$name : '').']: '.$message.'.'.$hint;
    }
}
