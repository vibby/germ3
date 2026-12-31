<?php

namespace App\Whatsapp;

use App\Entity\SentMessage;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Messagerie\Messagerie;
use App\Messagerie\Modeles\Modeles;
use App\Messagerie\Reponse;
use App\Planning\Statut;
use App\Planning\Synchronisation\Synchroniseur;
use App\Repository\AssignmentRepository;
use App\Repository\SentMessageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Rappelle à chacun, par WhatsApp ou par e-mail, ce qu'il fait un samedi donné. */
final class Rappels
{
    /**
     * Texte de départ du modèle, modifiable dans les paramètres. Il ne dit pas de quel planning
     * il s'agit : l'appartenance religieuse est une donnée sensible.
     */
    public const TEXTE = 'Bonjour {{1}}, c’est Onésime, l’assistant du planning. Petit rappel : tu es au planning du {{2}} pour {{3}}. En cas d’empêchement, préviens vite ton responsable.';

    /** Valeurs d'exemple, demandées par Meta pour vérifier le modèle. */
    public const EXEMPLE = ['Camille', 'samedi 2 janv.', 'sonorisation'];

    /** Rappels automatiques : tant de jours avant le service. */
    public const ECHEANCES = [14, 3];

    /** Heures de Paris entre lesquelles les rappels automatiques partent. */
    public const HEURE_DEBUT = 9;
    public const HEURE_FIN = 20;

    public function __construct(
        private readonly \App\Repository\AssignmentRepository $affectations,
        private readonly \App\Repository\SentMessageRepository $messages,
        private readonly Messagerie $messagerie,
        private readonly ReglagesWhatsapp $reglages,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
        private readonly Modeles $modeles,
    ) {
    }

    /**
     * Passage de la tâche horaire : rappelle à J-14, puis à J-3, chaque personne de
     * service. Un rappel déjà parti depuis l'échéance, même à la main, suffit. Un
     * envoi refusé est retenté le lendemain.
     *
     * @return array{envoyes: int, erreurs: list<string>}
     */
    public function envoyerLesDus(): array
    {
        $resultat = ['envoyes' => 0, 'erreurs' => []];
        $maintenant = $this->horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'));
        $heure = (int) $maintenant->format('G');
        if ($heure < self::HEURE_DEBUT || $heure >= self::HEURE_FIN) {
            return $resultat;
        }
        $aujourdhui = new \DateTimeImmutable($maintenant->format('Y-m-d'));

        $jours = $this->affectations->createQueryBuilder('a')
            ->select('IDENTITY(a.quarter) AS trimestre, a.date AS jour')->distinct()
            ->where('a.person IS NOT NULL AND a.date >= :debut AND a.date <= :fin')
            ->setParameter('debut', $aujourdhui, Types::DATE_IMMUTABLE)
            ->setParameter('fin', $aujourdhui->modify(sprintf('+%d days', max(self::ECHEANCES))), Types::DATE_IMMUTABLE)
            ->orderBy('a.date')
            ->getQuery()->getResult();
        foreach ($jours as ['trimestre' => $id, 'jour' => $jour]) {
            $trimestre = $this->em->find(\App\Entity\Quarter::class, $id);
            $date = $jour->format('Y-m-d');
            $echeance = $this->echeance($jour, $aujourdhui);
            $rappels = $this->preparer($trimestre, $date);
            $choisis = [];
            foreach ($rappels as $personneId => $rappel) {
                if (null === $rappel['empechement'] && Statut::Refuse !== $rappel['statut'] && $this->estDu($rappel['personne'], $jour, $echeance, $maintenant)) {
                    $choisis[$personneId] = $rappel['dernier']?->getId() ?? 0;
                }
            }
            if ([] === $choisis) {
                continue;
            }
            $envoi = $this->envoyer($trimestre, $date, $choisis);
            $resultat['envoyes'] += $envoi['envoyes'];
            $resultat['erreurs'] = [...$resultat['erreurs'], ...array_map(fn (string $e) => sprintf('Rappel du %s, %s', Synchroniseur::dateLisible($date), $e), $envoi['erreurs'])];
        }

        return $resultat;
    }

    /** Le début de l'échéance en cours : J-14, ou J-3 une fois ce jour arrivé. */
    private function echeance(\DateTimeImmutable $jour, \DateTimeImmutable $aujourdhui): \DateTimeImmutable
    {
        $echeances = self::ECHEANCES;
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
    private function estDu(\App\Entity\Person $personne, \DateTimeImmutable $jour, \DateTimeImmutable $echeance, \DateTimeImmutable $maintenant): bool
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
     * @return array<int, array{personne: \App\Entity\Person, parametres: list<string>, texte: string, empechement: ?string, statut: Statut, dernier: ?\App\Entity\SentMessage, echec: ?string}>
     */
    public function preparer(\App\Entity\Quarter $trimestre, string $date): array
    {
        $jour = new \DateTimeImmutable($date);
        $postes = $personnes = $statuts = [];
        foreach ($this->affectations->findBy(['quarter' => $trimestre, 'date' => $jour]) as $a) {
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
            $parametres = [$personne->getFirstName(), Synchroniseur::dateLisible($date), implode(' et ', array_unique($postes[$id]))];
            $plusRecent = $this->messages->findOneBy(['person' => $personne, 'date' => $jour], ['id' => 'DESC']);
            $rappels[$id] = [
                'personne' => $personne,
                'parametres' => $parametres,
                'texte' => $this->texte($parametres),
                'empechement' => $this->messagerie->empechement($personne),
                'statut' => 1 === \count($statuts[$id]) ? reset($statuts[$id]) : Statut::Planifie,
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
    public function envoyer(\App\Entity\Quarter $trimestre, string $date, array $choisis): array
    {
        $envoyes = 0;
        $erreurs = [];
        foreach ($this->preparer($trimestre, $date) as $id => $rappel) {
            if (!isset($choisis[$id]) || null !== $rappel['empechement'] || ($rappel['dernier']?->getId() ?? 0) !== $choisis[$id]) {
                continue;
            }
            $message = new \App\Entity\SentMessage($rappel['personne'], new \DateTimeImmutable($date), $rappel['texte'], $this->horloge->now());
            try {
                $this->messagerie->envoyer($message, $this->reglages->modele(), $rappel['parametres'], null, [Reponse::CONFIRME, Reponse::PLUS_DISPONIBLE]);
                ++$envoyes;
            } catch (EnvoiRefuse $e) {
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
    private function texte(array $parametres): string
    {
        return $this->modeles->remplir('rappel', $parametres);
    }
}
