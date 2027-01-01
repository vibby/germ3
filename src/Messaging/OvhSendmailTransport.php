<?php

namespace App\Messaging;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * At OVH, PHP cannot read sendmail's exit code: proc_close() returns -1 even
 * though the e-mail was sent. Symfony sees a failure in it ("Process failed
 * with exit code -1:"). This case, without any error message, is counted as
 * sent and noted in the log; a real refusal from sendmail has a positive code
 * or a message, and stays an error.
 */
#[AsDecorator('mailer.transports')]
final class OvhSendmailTransport implements TransportInterface
{
    public function __construct(
        #[AutowireDecorated] private readonly TransportInterface $transport,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        try {
            return $this->transport->send($message, $envelope);
        } catch (TransportException $e) {
            if (!self::isUnreadableCode($e)) {
                throw $e;
            }
            $this->logger->warning('E-mail remis à sendmail, code de retour illisible (-1) : compté comme envoyé.');

            return new SentMessage($message, $envelope ?? Envelope::create($message));
        }
    }

    public static function isUnreadableCode(\Throwable $e): bool
    {
        return 1 === preg_match('/^Process failed with exit code -1:\s*$/', $e->getMessage());
    }

    public function __toString(): string
    {
        return (string) $this->transport;
    }
}
