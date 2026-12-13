<?php

namespace App\Mail\Transport;

use Illuminate\Http\Client\Factory as HttpFactory;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;

/**
 * Delivers Laravel mail through Hostinger's HTTPS Mail API.
 *
 * This uses HTTPS (port 443), which works on Render plans that block outbound
 * SMTP. A mailbox resource ID can be configured directly or resolved from the
 * API token's managed mailbox list.
 */
final class HostingerMailApiTransport extends AbstractTransport
{
    private const API_BASE_URL = 'https://api.mail.hostinger.com';

    private ?string $resolvedMailboxResourceId = null;

    public function __construct(
        private readonly HttpFactory $http,
        #[\SensitiveParameter] private readonly string $apiToken,
        private readonly string $mailboxResourceId,
        private readonly string $senderAddress,
        private readonly int $timeout = 10,
    ) {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();
        if (! $original instanceof Email) {
            throw new TransportException('Hostinger Mail API can send structured email messages only.');
        }

        $token = trim($this->apiToken);
        if ($token === '') {
            throw new TransportException('Hostinger Mail API is missing its API token.');
        }

        try {
            $mailboxResourceId = $this->mailboxResourceId();
            $payload = $this->payload($original, $message->getEnvelope());
            $response = $this->request($token)
                ->post(self::API_BASE_URL.'/api/v1/mailboxes/'.rawurlencode($mailboxResourceId).'/send', $payload);
        } catch (TransportException $exception) {
            throw $exception;
        } catch (\Throwable) {
            // Do not retain HTTP exception details: they can contain request or
            // response data. The calling delivery layer logs only this class.
            throw new TransportException('Hostinger Mail API request failed; check API access and service availability.');
        }

        if (! $response->successful()) {
            throw new TransportException(sprintf('Hostinger Mail API rejected the message with HTTP %d.', $response->status()));
        }

        $message->appendDebug('Message accepted by Hostinger Mail API.');
    }

    public function __toString(): string
    {
        return 'hostinger-mail-api';
    }

    private function request(string $token)
    {
        return $this->http
            ->withToken($token)
            ->acceptJson()
            ->asJson()
            ->timeout(max(1, $this->timeout));
    }

    private function mailboxResourceId(): string
    {
        if ($this->resolvedMailboxResourceId !== null) {
            return $this->resolvedMailboxResourceId;
        }

        $configuredId = trim($this->mailboxResourceId);
        if ($configuredId !== '') {
            return $this->resolvedMailboxResourceId = $configuredId;
        }

        $senderAddress = strtolower(trim($this->senderAddress));
        if ($senderAddress === '') {
            throw new TransportException('Hostinger Mail API requires MAIL_FROM_ADDRESS to match a managed mailbox.');
        }

        try {
            $response = $this->request(trim($this->apiToken))->get(self::API_BASE_URL.'/api/v1/me');
        } catch (\Throwable) {
            throw new TransportException('Hostinger Mail API could not resolve the configured sender mailbox.');
        }

        if (! $response->successful()) {
            throw new TransportException(sprintf('Hostinger Mail API mailbox lookup failed with HTTP %d.', $response->status()));
        }

        $mailboxes = $response->json('data.mailboxes');
        if (! is_array($mailboxes)) {
            throw new TransportException('Hostinger Mail API returned an invalid mailbox list.');
        }

        foreach ($mailboxes as $mailbox) {
            if (! is_array($mailbox)) {
                continue;
            }

            $address = strtolower(trim((string) ($mailbox['address'] ?? '')));
            $resourceId = trim((string) ($mailbox['resourceId'] ?? ''));
            if ($address === $senderAddress && $resourceId !== '') {
                return $this->resolvedMailboxResourceId = $resourceId;
            }
        }

        throw new TransportException('The Hostinger API token cannot manage the configured MAIL_FROM_ADDRESS mailbox.');
    }

    /** @return array<string, mixed> */
    private function payload(Email $email, Envelope $envelope): array
    {
        $to = $this->addresses($email->getTo());
        $cc = $this->addresses($email->getCc());
        $bcc = $this->addresses($email->getBcc());

        // Laravel's envelope may specify recipients independently from headers.
        // Preserve the envelope if the message itself has no visible recipient.
        if ($to === [] && $cc === [] && $bcc === []) {
            $to = $this->addresses($envelope->getRecipients());
        }
        if ($to === [] && $cc === [] && $bcc === []) {
            throw new TransportException('Hostinger Mail API requires at least one recipient.');
        }

        $payload = array_filter([
            'to' => $to,
            'cc' => $cc,
            'bcc' => $bcc,
            'displayName' => ($email->getFrom()[0] ?? null)?->getName(),
            'subject' => $email->getSubject(),
            'text' => $this->body($email->getTextBody()),
            'html' => $this->body($email->getHtmlBody()),
        ], static fn (mixed $value): bool => $value !== null && $value !== [] && $value !== '');

        $attachments = $this->attachments($email);
        if ($attachments !== []) {
            $payload['attachments'] = $attachments;
        }

        return $payload;
    }

    /** @param array<int, Address> $addresses
     * @return list<string>
     */
    private function addresses(array $addresses): array
    {
        return array_values(array_unique(array_map(
            static fn ($address): string => $address->getAddress(),
            $addresses,
        )));
    }

    /** @param resource|string|null $body */
    private function body(mixed $body): ?string
    {
        if (is_string($body)) {
            return $body;
        }

        if (is_resource($body)) {
            if (stream_get_meta_data($body)['seekable'] ?? false) {
                rewind($body);
            }

            $content = stream_get_contents($body);

            return $content === false ? null : $content;
        }

        return null;
    }

    /** @return list<array{filename: string, content: string, contentType: string, encoding: string, cid?: string}> */
    private function attachments(Email $email): array
    {
        $attachments = [];
        foreach ($email->getAttachments() as $attachment) {
            if (! $attachment instanceof DataPart) {
                throw new TransportException('Hostinger Mail API received an unsupported email attachment.');
            }

            $item = [
                'filename' => $attachment->getFilename() ?: 'attachment',
                'content' => base64_encode($attachment->getBody()),
                'contentType' => $attachment->getContentType(),
                'encoding' => 'base64',
            ];

            if ($attachment->getDisposition() === 'inline') {
                $item['cid'] = $attachment->getContentId();
            }

            $attachments[] = $item;
        }

        return $attachments;
    }
}
