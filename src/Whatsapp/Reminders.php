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
        $resultat = ['envoyes' => 0, 'erreurs' => []];
        $maintenant = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'));
        $heure = (int) $maintenant->format('G');
        if ($heure < self::START_HOUR || $heure >= self::END_HOUR) {
            return $resultat;
        }
        $aujourdhui = new \DateTimeImmutable($maintenant->format('Y-m-d'));

        $jours = $this->assignments->createQueryBuilder('a')
            ->select('IDENTITY(a.quarter) AS trimestre, a.date AS jour')->distinct()
            ->where('a.person IS NOT NULL AND a.date >= :debut AND a.date <= :fin')
            ->setParameter('debut', $aujourdhui, Types::DATE_IMMUTABLE)
            ->setParameter('fin', $aujourdhui->modify(sprintf('+%d days', max(self::DEADLINES))), Types::DATE_IMMUTABLE)
            ->orderBy('a.date')
            ->getQuery()->getResult();
        foreach ($jours as ['trimestre' => $id, 'jour' => $jour]) {
            $trimestre = $this->em->find(\App\Entity\Quarter::class, $id);
            $date = $jour->format('Y-m-d');
            $echeance = $this->deadline($jour, $aujourdhui);
            $rappels = $this->prepare($trimestre, $date);
            $choisis = [];
            foreach ($rappels as $personneId => $rappel) {
                if (null === $rappel['empechement'] && Status::Refused !== $rappel['statut'] && $this->isDue($rappel['personne'], $jour, $echeance, $maintenant)) {
                    $choisis[$personneId] = $rappel['dernier']?->getId() ?? 0;
                }
            }
            if ([] === $choisis) {
                continue;
            }
            $envoi = $this->send($trimestre, $date, $choisis);
            $resultat['envoyes'] += $envoi['envoyes'];
            $resultat['erreurs'] = [...$resultat['erreurs'], ...array_map(fn (string $e) => sprintf('Rappel du %s, %s', Synchronizer::readableDate($date), $e), $envoi['erreurs'])];
        }

        return $resultat;
    }

    /** Le début de l'échéance en cours : J-14, ou J-3 une fois ce jour arrivé. */
    private function deadline(\DateTimeImmutable $jour, \DateTimeImmutable $aujourdhui): \DateTimeImmutable
    {
        $echeances = self::DEADLINES;
        sort($echeances);
        foreach ($echeances as $jours) {
            $debut = $jour->modify(sprintf('-%d days', $jours));
            if ($debut <= $aujourdhui) {
                return $debut;
            }
        }

        return $jour;
    }

    /** Pas de rappel réussi depuis le début de l'échéance, ni d'échec dans les dernières 24 heures. */
    private function isDue(\App\Entity\Person $personne, \DateTimeImmutable $jour, \DateTimeImmutable $echeance, \DateTimeImmutable $maintenant): bool
    {
        $debut = new \DateTimeImmutable($echeance->format('Y-m-d'), new \DateTimeZone('Europe/Paris'));
        foreach ($this->messages->findBy(['person' => $personne, 'date' => $jour, 'subject' => null, 'request' => null]) as $message) {
            $reussi = null === $message->getError();
            if (($reussi && $message->getCreatedAt() >= $debut) || (!$reussi && $message->getCreatedAt() > $maintenant->modify('-1 day'))) {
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
    public function prepare(\App\Entity\Quarter $trimestre, string $date): array
    {
        $jour = new \DateTimeImmutable($date);
        $postes = $personnes = $statuts = [];
        foreach ($this->assignments->findBy(['quarter' => $trimestre, 'date' => $jour]) as $a) {
            if (null !== $p = $a->getPerson()) {
                $personnes[$p->getId()] = $p;
                $statuts[$p->getId()][$a->getStatus()->value] = $a->getStatus();
                $postes[$p->getId()][$a->getDuty()->getRank().'-'.$a->getDuty()->getId()] = mb_strtolower($a->getDuty()->getLabel());
            }
        }
        uasort($personnes, fn (\App\Entity\Person $a, \App\Entity\Person $b) => $a->getName() <=> $b->getName());

        $rappels = [];
        foreach ($personnes as $id => $personne) {
            ksort($postes[$id], \SORT_NATURAL);
            $parametres = [$personne->getFirstName(), Synchronizer::readableDate($date), implode(' et ', array_unique($postes[$id]))];
            $plusRecent = $this->messages->findOneBy(['person' => $personne, 'date' => $jour], ['id' => 'DESC']);
            $rappels[$id] = [
                'personne' => $personne,
                'parametres' => $parametres,
                'texte' => $this->text($parametres),
                'empechement' => $this->messenger->obstacle($personne),
                'statut' => 1 === \count($statuts[$id]) ? reset($statuts[$id]) : Status::Planned,
                'dernier' => $this->messages->findOneBy(['person' => $personne, 'date' => $jour, 'error' => null], ['id' => 'DESC']),
                'echec' => $plusRecent?->getError(),
            ];
        }

        return $rappels;
    }

    /**
     * @param array<int, int> $choisis personne => dernier message affiché (0 : aucun). S'il y en a
     *                                 eu un autre depuis, le formulaire a déjà été envoyé.
     *
     * @return array{envoyes: int, erreurs: list<string>}
     */
    public function send(\App\Entity\Quarter $trimestre, string $date, array $choisis): array
    {
        $envoyes = 0;
        $erreurs = [];
        foreach ($this->prepare($trimestre, $date) as $id => $rappel) {
            if (!isset($choisis[$id]) || null !== $rappel['empechement'] || ($rappel['dernier']?->getId() ?? 0) !== $choisis[$id]) {
                continue;
            }
            $message = new \App\Entity\SentMessage($rappel['personne'], new \DateTimeImmutable($date), $rappel['texte'], $this->clock->now());
            try {
                $this->messenger->send($message, $this->settings->template(), $rappel['parametres'], null, [Reply::CONFIRMED, Reply::NO_LONGER_AVAILABLE]);
                ++$envoyes;
            } catch (SendRefused $e) {
                $message->failed($e->getMessage());
                $erreurs[] = sprintf('%s : %s', $rappel['personne']->getName(), $e->getMessage());
            }
            // Enregistré tout de suite : un arrêt en route ne fait pas oublier ce qui est parti.
            $this->em->persist($message);
            $this->em->flush();
        }

        return ['envoyes' => $envoyes, 'erreurs' => $erreurs];
    }

    /** @param list<string> $parametres */
    private function text(array $parametres): string
    {
        return $this->templates->fill('rappel', $parametres);
    }
}
