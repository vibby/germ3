<?php

namespace App\Tests\Messagerie;

use App\Messagerie\TransportSendmailOvh;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

final class TransportSendmailOvhTest extends TestCase
{
    private static function transport(string $erreur): TransportSendmailOvh
    {
        return new TransportSendmailOvh(new class($erreur) implements TransportInterface {
            public function __construct(private readonly string $erreur)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                throw new TransportException($this->erreur);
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

    public function testLeCodeIllisibleDOvhCompteCommeEnvoye(): void
    {
        $envoye = self::transport('Process failed with exit code -1: ')->send(self::email());
        self::assertSame('camille@example.org', $envoye->getEnvelope()->getRecipients()[0]->getAddress());
    }

    public function testUnVraiRefusResteUneErreur(): void
    {
        foreach (['Process failed with exit code 1: ', 'Process failed with exit code -1: sendmail: fatal: bad address', 'Connection refused'] as $erreur) {
            try {
                self::transport($erreur)->send(self::email());
                self::fail($erreur);
            } catch (TransportException $e) {
                self::assertSame($erreur, $e->getMessage());
            }
        }
    }
}
