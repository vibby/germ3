<?php

namespace App\Messagerie;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Chez OVH, PHP ne peut pas lire le code de retour de sendmail : proc_close()
 * rend -1 alors que l'e-mail est parti. Symfony y voit un échec (« Process
 * failed with exit code -1: »). Ce cas, sans aucun message d'erreur, est
 * compté comme envoyé et noté dans le journal ; un vrai refus de sendmail a un
 * code positif ou un message, et reste une erreur.
 */
#[AsDecorator('mailer.transports')]
final class TransportSendmailOvh implements TransportInterface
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
            if (!self::estLeCodeIllisible($e)) {
                throw $e;
            }
            $this->logger->warning('E-mail remis à sendmail, code de retour illisible (-1) : compté comme envoyé.');

            return new SentMessage($message, $envelope ?? Envelope::create($message));
        }
    }

    public static function estLeCodeIllisible(\Throwable $e): bool
    {
        return 1 === preg_match('/^Process failed with exit code -1:\s*$/', $e->getMessage());
    }

    public function __toString(): string
    {
        return (string) $this->transport;
    }
}
