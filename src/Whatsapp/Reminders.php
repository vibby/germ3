<?php

namespace App\Whatsapp;

use App\Entity\SentMessage;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Messaging\Messenger;
use App\Messaging\Templates\Templates;
use App\Messaging\Reply;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
use App\Repository\AssignmentRepository;
use App\Repository\SentMessageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Rappelle à chacun, par WhatsApp ou par e-mail, ce qu'il fait un samedi donné. */
final class Reminders
{
    /**
     * Texte de départ du modèle, modifiable dans les paramètres. Il ne dit pas de quel planning
     * il s'agit : l'appartenance religieuse est une donnée sensible.
     */
    public const TEXT = 'Bonjour {{1}}, c’est Onésime, l’assistant du planning. Petit rappel : tu es au planning du {{2}} pour {{3}}. En cas d’empêchement, préviens vite ton responsable.';

    /** Valeurs d'exemple, demandées par Meta pour vérifier le modèle. */
    public const EXAMPLE = ['Camille', 'samedi 2 janv.', 'sonorisation'];

    /** Rappels automatiques : tant de jours avant le service. */
    public const DEADLINES = [14, 3];

    /** Heures de Paris entre lesquelles les rappels automatiques partent. */
    public const START_HOUR = 9;
    public const END_HOUR = 20;

    public function __construct(
        private readonly \App\Repository\AssignmentRepository $assignments,
        private readonly \App\Repository\SentMessageRepository $messages,
        private readonly Messenger $messenger,
        private readonly WhatsappSettings $settings,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly Templates $templates,
    ) {
    }

    /**
     * Passage de la tâche horaire : rappelle à J-14, puis à J-3, chaque personne de
     * service. Un rappel déjà parti depuis l'échéance, même à la main, suffit. Un
     * envoi refusé est retenté le lendemain.
     *
     * @return array{envoyes: int, erreurs: list<string>}
     */
    public function sendDue(): array
    {
        $result = ['envoyes' => 0, 'erreurs' => []];
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'));
        $time = (int) $now->format('G');
        if ($time < self::START_HOUR || $time >= self::END_HOUR) {
            return $result;
        }
        $today = new \DateTimeImmutable($now->format('Y-m-d'));

        $days = $this->assignments->createQueryBuilder('a')
            ->select('IDENTITY(a.quarter) AS trimestre, a.date AS jour')->distinct()
            ->where('a.person IS NOT NULL AND a.date >= :debut AND a.date <= :fin')
            ->setParameter('debut', $today, Types::DATE_IMMUTABLE)
            ->setParameter('fin', $today->modify(sprintf('+%d days', max(self::DEADLINES))), Types::DATE_IMMUTABLE)
            ->orderBy('a.date')
            ->getQuery()->getResult();
        foreach ($days as ['trimestre' => $id, 'jour' => $day]) {
            $quarter = $this->em->find(\App\Entity\Quarter::class, $id);
            $date = $day->format('Y-m-d');
            $dueDate = $this->deadline($day, $today);
            $reminders = $this->preparedOne($quarter, $date);
            $chosen = [];
            foreach ($reminders as $personId => $reminder) {
                if (null === $reminder['empechement'] && Status::Refused !== $reminder['statut'] && $this->isDue($reminder['personne'], $day, $dueDate, $now)) {
                    $chosen[$personId] = $reminder['dernier']?->getId() ?? 0;
                }
            }
            if ([] === $chosen) {
                continue;
            }
            $sending = $this->send($quarter, $date, $chosen);
            $result['envoyes'] += $sending['envoyes'];
            $result['erreurs'] = [...$result['erreurs'], ...array_map(fn (string $e) => sprintf('Rappel du %s, %s', Synchronizer::readableDate($date), $e), $sending['erreurs'])];
        }

        return $result;
    }

    /** Le début de l'échéance en cours : J-14, ou J-3 une fois ce jour arrivé. */
    private function deadline(\DateTimeImmutable $day, \DateTimeImmutable $today): \DateTimeImmutable
    {
        $dueDates = self::DEADLINES;
        sort($dueDates);
        foreach ($dueDates as $days) {
            $start = $day->modify(sprintf('-%d days', $days));
            if ($start <= $today) {
                return $start;
            }
        }

        return $day;
    }

    /** Pas de rappel réussi depuis le début de l'échéance, ni d'échec dans les dernières 24 heures. */
    private function isDue(\App\Entity\Person $person, \DateTimeImmutable $day, \DateTimeImmutable $dueDate, \DateTimeImmutable $now): bool
    {
        $start = new \DateTimeImmutable($dueDate->format('Y-m-d'), new \DateTimeZone('Europe/Paris'));
        foreach ($this->messages->findBy(['person' => $person, 'date' => $day, 'subject' => null, 'request' => null]) as $message) {
            $succeeded = null === $message->getError();
            if (($succeeded && $message->getCreatedAt() >= $start) || (!$succeeded && $message->getCreatedAt() > $now->modify('-1 day'))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Un rappel par personne, même si elle tient plusieurs postes.
     *
     * @return array<int, array{personne: \App\Entity\Person, parametres: list<string>, texte: string, empechement: ?string, statut: Status, dernier: ?\App\Entity\SentMessage, echec: ?string}>
     */
    public function preparedOne(\App\Entity\Quarter $quarter, string $date): array
    {
        $day = new \DateTimeImmutable($date);
        $duties = $people = $statuses = [];
        foreach ($this->assignments->findBy(['quarter' => $quarter, 'date' => $day]) as $a) {
            if (null !== $p = $a->getPerson()) {
                $people[$p->getId()] = $p;
                $statuses[$p->getId()][$a->getStatus()->value] = $a->getStatus();
                $duties[$p->getId()][$a->getDuty()->getRank().'-'.$a->getDuty()->getId()] = mb_strtolower($a->getDuty()->getLabel());
            }
        }
        uasort($people, fn (\App\Entity\Person $a, \App\Entity\Person $b) => $a->getName() <=> $b->getName());

        $reminders = [];
        foreach ($people as $id => $person) {
            ksort($duties[$id], \SORT_NATURAL);
            $parameters = [$person->getFirstName(), Synchronizer::readableDate($date), implode(' et ', array_unique($duties[$id]))];
            $mostRecent = $this->messages->findOneBy(['person' => $person, 'date' => $day], ['id' => 'DESC']);
            $reminders[$id] = [
                'personne' => $person,
                'parametres' => $parameters,
                'texte' => $this->text($parameters),
                'empechement' => $this->messenger->obstacle($person),
                'statut' => 1 === \count($statuses[$id]) ? reset($statuses[$id]) : Status::Planned,
                'dernier' => $this->messages->findOneBy(['person' => $person, 'date' => $day, 'error' => null], ['id' => 'DESC']),
                'echec' => $mostRecent?->getError(),
            ];
        }

        return $reminders;
    }

    /**
     * @param array<int, int> $chosen personne => dernier message affiché (0 : aucun). S'il y en a
     *                                 eu un autre depuis, le formulaire a déjà été envoyé.
     *
     * @return array{envoyes: int, erreurs: list<string>}
     */
    public function send(\App\Entity\Quarter $quarter, string $date, array $chosen): array
    {
        $sentOnes = 0;
        $errors = [];
        foreach ($this->preparedOne($quarter, $date) as $id => $reminder) {
            if (!isset($chosen[$id]) || null !== $reminder['empechement'] || ($reminder['dernier']?->getId() ?? 0) !== $chosen[$id]) {
                continue;
            }
            $message = new \App\Entity\SentMessage($reminder['personne'], new \DateTimeImmutable($date), $reminder['texte'], $this->clock->now());
            try {
                $this->messenger->send($message, $this->settings->template(), $reminder['parametres'], null, [Reply::CONFIRMED, Reply::NO_LONGER_AVAILABLE]);
                ++$sentOnes;
            } catch (SendRefused $e) {
                $message->failed($e->getMessage());
                $errors[] = sprintf('%s : %s', $reminder['personne']->getName(), $e->getMessage());
            }
            // Enregistré tout de suite : un arrêt en route ne fait pas oublier ce qui est parti.
            $this->em->persist($message);
            $this->em->flush();
        }

        return ['envoyes' => $sentOnes, 'erreurs' => $errors];
    }

    /** @param list<string> $parameters */
    private function text(array $parameters): string
    {
        return $this->templates->fill('rappel', $parameters);
    }
}
