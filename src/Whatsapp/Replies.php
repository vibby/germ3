<?php

namespace App\Whatsapp;

use App\Entity\Assignment;
use App\Entity\Alert;
use App\Entity\ReceivedMessage;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Planning\Availability\Availabilities;
use App\Planning\Grid\Text;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
use App\Planning\Quarter\QuarterPeriod;
use Doctrine\DBAL\Types\Types;
use App\Repository\AssignmentRepository;
use App\Repository\ReceivedMessageRepository;
use App\Repository\SentMessageRepository;
use App\Repository\PersonRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Comprend les réponses aux rappels : confirmation ou désistement.
 *
 * Seuls les boutons et quelques réponses courtes sont reconnus. Au moindre
 * doute, le message reste à lire par le responsable. Le Sheet n'est pas modifié.
 * Un désistement lance une demande de remplacement (voir Remplacements).
 */
final class Replies
{
    /** Boutons « réponse rapide » du modèle de rappel. */
    public const BUTTON_YES = 'Je confirme';
    public const BUTTON_NO = 'Je ne suis plus disponible';

    /** Message entier, sans accents ni ponctuation. */
    private const YES = ['JE CONFIRME', 'OUI', 'OUI JE CONFIRME', 'OK', 'D ACCORD'];
    /** Réponses au message des services du trimestre. */
    private const ALL_GOOD = ['TOUT EST BON', 'C EST BON', 'OUI', 'OK', 'D ACCORD', 'JE CONFIRME', 'PARFAIT', 'MERCI'];

    private const NO = ['JE NE SUIS PLUS DISPONIBLE', 'JE NE SUIS PAS DISPONIBLE', 'PLUS DISPONIBLE', 'JE NE PEUX PAS', 'JE PEUX PAS', 'NON', 'NON JE NE PEUX PAS'];

    public function __construct(
        private readonly \App\Repository\ReceivedMessageRepository $received,
        private readonly \App\Repository\SentMessageRepository $sent,
        private readonly \App\Repository\AssignmentRepository $assignments,
        private readonly \App\Repository\PersonRepository $people,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly Replacements $replacements,
        private readonly LoggerInterface $logger,
        private readonly Availabilities $availabilities,
    ) {
    }

    /**
     * À appeler avant d'enregistrer le message.
     *
     * @param bool             $quoted   le message répond à un message précis
     * @param ?\App\Entity\SentMessage $reminder ce message, si c'est un de nos rappels
     */
    public function handle(\App\Entity\ReceivedMessage $message, bool $quoted, ?\App\Entity\SentMessage $reminder): void
    {
        $response = self::understand($message->getText());
        $person = $message->getPerson();
        if (null === $response || null === $person || ($quoted && null === $reminder)) {
            return;
        }
        $today = new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));
        $day = $reminder?->getDate() ?? $this->onlyRemindedDay($message, $today);
        if (null === $day || $day < $today) {
            return;
        }
        $slots = $this->assignments->findBy(['person' => $person, 'date' => $day]);
        $prior = $this->received->lastReply($person, $day);
        // Un « ok » isolé après une première réponse peut parler d'autre chose.
        if ([] === $slots || (null !== $prior && !$quoted && Status::Confirmed === $response)) {
            return;
        }

        $message->understand($response, $day);
        // Meta peut livrer dans le désordre : la réponse écrite en dernier l'emporte.
        if (null === $prior || $prior->getSentAt() <= $message->getSentAt()) {
            $this->apply($slots, $response);
        }
    }

    /**
     * « Tout est bon », en réponse au message des services du trimestre : toutes
     * les places à venir de la personne, ce trimestre, sont confirmées. Un autre
     * texte reste à lire par le responsable.
     */
    public function allGood(\App\Entity\ReceivedMessage $message, \App\Entity\SentMessage $sending): void
    {
        $text = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', Text::key($message->getText())));
        if (!\in_array($text, self::ALL_GOOD, true)) {
            return;
        }
        $slots = $this->confirmQuarter($sending);
        if ([] !== $slots) {
            $message->understand(Status::Confirmed, $slots[0]->getDate());
        }
    }

    /**
     * Confirme les places à venir, encore planifiées, du trimestre de ce message des services.
     *
     * @return list<\App\Entity\Assignment> les places confirmées, par date
     */
    public function confirmQuarter(\App\Entity\SentMessage $sending): array
    {
        $today = new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));
        $period = QuarterPeriod::containing($sending->getDate()->format('Y-m-d'));
        $slots = $this->assignments->createQueryBuilder('a')
            ->where('a.person = :personne AND a.date >= :debut AND a.date < :fin AND a.status = :planifie')
            ->setParameter('personne', $sending->getPerson())
            ->setParameter('debut', max($today, $period->start()), Types::DATE_IMMUTABLE)
            ->setParameter('fin', $period->next()->start(), Types::DATE_IMMUTABLE)
            ->setParameter('planifie', Status::Planned)
            ->orderBy('a.date')
            ->getQuery()->getResult();
        foreach ($slots as $slot) {
            $slot->setStatus(Status::Confirmed);
        }

        return $slots;
    }

    /**
     * Après une nouvelle réponse sur la page des disponibilités : un samedi à venir où
     * la personne est placée mais plus disponible vaut désistement.
     *
     * @return int nombre de jours libérés
     */
    public function withdrawUnavailable(\App\Entity\Person $person, QuarterPeriod $period): int
    {
        $today = new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));
        $byDay = [];
        foreach ($this->assignments->findBy(['person' => $person]) as $slot) {
            $date = $slot->getDate()->format('Y-m-d');
            if ($slot->getDate() >= $today && Status::Refused !== $slot->getStatus()
                && QuarterPeriod::containing($slot->getDuty()->saturdayOf($date))->code() === $period->code()
                && !$this->availabilities->isAvailable($person, $slot->getDuty()->saturdayOf($date))) {
                $byDay[$date][] = $slot;
            }
        }
        ksort($byDay);
        foreach ($byDay as $slots) {
            $this->apply($slots, Status::Refused);
        }
        $this->em->flush();

        return \count($byDay);
    }

    /** Une réponse courte (oui, non, tout est bon…), même si elle n'a rien changé : ce n'est pas un message à qui répondre. */
    public static function isShortReply(string $text): bool
    {
        $key = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', Text::key($text)));

        return null !== self::understand($text) || \in_array($key, self::ALL_GOOD, true);
    }

    private static function understand(string $text): ?Status
    {
        $text = trim((string) preg_replace('/[^\p{L}\p{N}\[\]]+/u', ' ', Text::key($text)));

        return match (true) {
            \in_array($text, self::YES, true) => Status::Confirmed,
            \in_array($text, self::NO, true) => Status::Refused,
            default => null,
        };
    }

    /** Sans rappel cité, il faut un seul samedi possible et un numéro qui n'est pas partagé. */
    private function onlyRemindedDay(\App\Entity\ReceivedMessage $message, \DateTimeImmutable $today): ?\DateTimeImmutable
    {
        $number = $message->getPhone() ?? $message->getPerson()->getPhone();
        if (null !== $number && $this->people->count(['phone' => $number]) > 1) {
            return null;
        }
        $days = $this->sent->remindedDays($message->getPerson(), $today);

        return 1 === \count($days) ? $days[0] : null;
    }

    /**
     * Confirmation ou désistement. Un désistement libère la place, prévient le
     * responsable et demande un remplaçant. Le flush est à faire par l'appelant.
     *
     * @param non-empty-list<\App\Entity\Assignment> $slots de la même personne, le même jour
     */
    public function apply(array $slots, Status $response): void
    {
        $duties = $changed = [];
        $wasWithdrawn = false;
        foreach ($slots as $slot) {
            if ($response === $slot->getStatus()) {
                continue;
            }
            $wasWithdrawn = $wasWithdrawn || Status::Refused === $slot->getStatus();
            $slot->setStatus($response);
            $duties[] = mb_strtolower($slot->getDuty()->getLabel());
            $changed[] = $slot;
        }
        if ([] === $duties || (Status::Confirmed === $response && !$wasWithdrawn)) {
            return;
        }
        $reached = 0;
        if (Status::Refused === $response) {
            foreach ($changed as $slot) {
                try {
                    $reached += $this->replacements->request($slot);
                } catch (\Throwable $e) {
                    // La réception du message ne doit pas échouer.
                    $this->logger->warning('Demande de remplacement non envoyée : {erreur}', ['erreur' => $e->getMessage()]);
                }
            }
        }
        $this->em->persist(new \App\Entity\Alert($slots[0]->getQuarter(), sprintf(
            match (true) {
                Status::Refused !== $response => 'Le %s, %s : %s est finalement disponible.',
                $reached > 0 => 'Le %s, %s : %s ne peut pas venir. La place est proposée par WhatsApp à '.$reached.' personne(s) disponible(s).',
                default => 'Le %s, %s : %s ne peut pas venir, et personne de disponible n’a pu être prévenu. Trouvez un remplaçant et corrigez le Google Sheet.',
            },
            Synchronizer::readableDate($slots[0]->getDate()->format('Y-m-d')),
            implode(' et ', array_unique($duties)),
            $slots[0]->getPerson()->getFirstName(),
        ), $slots[0]->getDuty()));
    }
}
