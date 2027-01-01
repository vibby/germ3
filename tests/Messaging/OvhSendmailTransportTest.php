<?php

namespace App\Tests\Messaging;

use App\Messaging\OvhSendmailTransport;
use App\Tests\Support\Given;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

final class OvhSendmailTransportTest extends TestCase
{
    private static function transport(string $error): OvhSendmailTransport
    {
        return new OvhSendmailTransport(new class($error) implements TransportInterface {
            public function __construct(private readonly string $error)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                throw new TransportException($this->error);
            }

            public function __toString(): string
            {
                return 'sendmail://default';
            }
        }, new NullLogger());
    }

    private static function email(): Email
    {
        return (new Email())->from(new Address('onesime@example.org'))->to('camille@example.org')->subject('Essai')->text('Bonjour');
    }

    public function testOvhUnreadableCodeCountsAsSent(): void
    {
        $sent = Given::found(self::transport('Process failed with exit code -1: ')->send(self::email()));
        self::assertSame('camille@example.org', $sent->getEnvelope()->getRecipients()[0]->getAddress());
    }

    public function testARealRefusalStaysAnError(): void
    {
        foreach (['Process failed with exit code 1: ', 'Process failed with exit code -1: sendmail: fatal: bad address', 'Connection refused'] as $error) {
            try {
                self::transport($error)->send(self::email());
                self::fail($error);
            } catch (TransportException $e) {
                self::assertSame($error, $e->getMessage());
            }
        }
    }
}
