<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace FlarumServerless\Mail;

use Flarum\Mail\DriverInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use FlarumServerless\Bridge\CloudflareBindingsClient;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Support\MessageBag;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;

/**
 * Serverless Flarum Mail driver sending transactional emails through the Cloudflare Worker
 * email gateway (Cloudflare Email Service, Resend API, or structured Worker Log fallback).
 */
class CloudflareEmailDriver implements DriverInterface
{
    public function __construct(
        private readonly CloudflareBindingsClient $client
    ) {
    }

    public function availableSettings(): array
    {
        return [];
    }

    public function validate(SettingsRepositoryInterface $settings, Factory $validator): MessageBag
    {
        return new MessageBag();
    }

    public function canSend(): bool
    {
        return ! $this->client->isLocal();
    }

    public function buildTransport(SettingsRepositoryInterface $settings): TransportInterface
    {
        $client = $this->client;

        return new class($client) extends AbstractTransport {
            public function __construct(private readonly CloudflareBindingsClient $client)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                $original = $message->getOriginalMessage();
                $recipients = array_map(
                    static fn ($addr) => $addr->getAddress(),
                    $message->getEnvelope()->getRecipients()
                );

                $payload = [
                    'from' => $message->getEnvelope()->getSender()->getAddress(),
                    'to' => $recipients,
                    'subject' => $original instanceof Email ? (string) $original->getSubject() : 'Notification',
                    'text' => $original instanceof Email ? (string) ($original->getTextBody() ?? '') : '',
                    'html' => $original instanceof Email ? (string) ($original->getHtmlBody() ?? '') : '',
                    'raw' => $message->toString(),
                ];

                $this->client->sendEmail($payload);
            }

            public function __toString(): string
            {
                return 'cloudflare-email://gateway';
            }
        };
    }
}
