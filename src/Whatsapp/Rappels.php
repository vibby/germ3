<?php

namespace App\Whatsapp;

use App\Entity\MessageWhatsapp;
use App\Entity\Personne;
use App\Entity\Trimestre;
use App\Planning\Statut;
use App\Planning\Synchronisation\Synchroniseur;
use App\Repository\AffectationRepository;
use App\Repository\MessageWhatsappRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Rappelle à chacun, par WhatsApp, ce qu'il fait un samedi donné. */
final class Rappels
{
    /**
     * Texte de départ du modèle, modifiable dans les paramètres. Il ne dit pas de quel planning
     * il s'agit : l'appartenance religieuse est une donnée sensible.
     */
    public const TEXTE = 'Bonjour {{1}}, c’est Onésime, l’assistant du planning. Petit rappel : tu es au planning du {{2}} pour {{3}}. En cas d’empêchement, préviens vite ton responsable.';
    public const TEXTE_MAX = 1024;

    /** Valeurs d'exemple, demandées par Meta pour vérifier le modèle. */
    public const EXEMPLE = ['Camille', 'samedi 2 janv.', 'sonorisation'];

    /** Rappels automatiques : tant de jours avant le service. */
    public const ECHEANCES = [14, 3];

    /** Heures de Paris entre lesquelles les rappels automatiques partent. */
    public const HEURE_DEBUT = 9;
    public const HEURE_FIN = 20;

    public function __construct(
        private readonly AffectationRepository $affectations,
        private readonly MessageWhatsappRepository $messages,
        private readonly ClientWhatsapp $client,
        private readonly ReglagesWhatsapp $reglages,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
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
        if (!$this->reglages->estConfigure() || $heure < self::HEURE_DEBUT || $heure >= self::HEURE_FIN) {
            return $resultat;
        }
        $aujourdhui = new \DateTimeImmutable($maintenant->format('Y-m-d'));

        $jours = $this->affectations->createQueryBuilder('a')
            ->select('IDENTITY(a.trimestre) AS trimestre, a.date AS jour')->distinct()
            ->where('a.personne IS NOT NULL AND a.date >= :debut AND a.date <= :fin')
            ->setParameter('debut', $aujourdhui, Types::DATE_IMMUTABLE)
            ->setParameter('fin', $aujourdhui->modify(sprintf('+%d days', max(self::ECHEANCES))), Types::DATE_IMMUTABLE)
            ->orderBy('a.date')
            ->getQuery()->getResult();
        foreach ($jours as ['trimestre' => $id, 'jour' => $jour]) {
            $trimestre = $this->em->find(Trimestre::class, $id);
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
    private function estDu(Personne $personne, \DateTimeImmutable $jour, \DateTimeImmutable $echeance, \DateTimeImmutable $maintenant): bool
    {
        $debut = new \DateTimeImmutable($echeance->format('Y-m-d'), new \DateTimeZone('Europe/Paris'));
        foreach ($this->messages->findBy(['personne' => $personne, 'date' => $jour, 'sujet' => null, 'demande' => null]) as $message) {
            $reussi = null === $message->getErreur();
            if (($reussi && $message->getCreeLe() >= $debut) || (!$reussi && $message->getCreeLe() > $maintenant->modify('-1 day'))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Un rappel par personne, même si elle tient plusieurs postes.
     *
     * @return array<int, array{personne: Personne, parametres: list<string>, texte: string, empechement: ?string, statut: Statut, dernier: ?MessageWhatsapp, echec: ?string}>
     */
    public function preparer(Trimestre $trimestre, string $date): array
    {
        $jour = new \DateTimeImmutable($date);
        $postes = $personnes = $statuts = [];
        foreach ($this->affectations->findBy(['trimestre' => $trimestre, 'date' => $jour]) as $a) {
            if (null !== $p = $a->getPersonne()) {
                $personnes[$p->getId()] = $p;
                $statuts[$p->getId()][$a->getStatut()->value] = $a->getStatut();
                $postes[$p->getId()][$a->getPoste()->getOrdre().'-'.$a->getPoste()->getId()] = mb_strtolower($a->getPoste()->getLibelle());
            }
        }
        uasort($personnes, fn (Personne $a, Personne $b) => $a->getNom() <=> $b->getNom());

        $rappels = [];
        foreach ($personnes as $id => $personne) {
            ksort($postes[$id], \SORT_NATURAL);
            $parametres = [mb_convert_case($personne->getNom(), \MB_CASE_TITLE), Synchroniseur::dateLisible($date), implode(' et ', array_unique($postes[$id]))];
            $plusRecent = $this->messages->findOneBy(['personne' => $personne, 'date' => $jour], ['id' => 'DESC']);
            $rappels[$id] = [
                'personne' => $personne,
                'parametres' => $parametres,
                'texte' => $this->texte($parametres),
                'empechement' => match (true) {
                    null === $personne->getTelephone() => 'pas de numéro',
                    null === $personne->getAccordWhatsappLe() => 'n’a pas donné son accord',
                    default => null,
                },
                'statut' => 1 === \count($statuts[$id]) ? reset($statuts[$id]) : Statut::Planifie,
                'dernier' => $this->messages->findOneBy(['personne' => $personne, 'date' => $jour, 'erreur' => null], ['id' => 'DESC']),
                'echec' => $plusRecent?->getErreur(),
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
    public function envoyer(Trimestre $trimestre, string $date, array $choisis): array
    {
        $envoyes = 0;
        $erreurs = [];
        foreach ($this->preparer($trimestre, $date) as $id => $rappel) {
            if (!isset($choisis[$id]) || null !== $rappel['empechement'] || ($rappel['dernier']?->getId() ?? 0) !== $choisis[$id]) {
                continue;
            }
            $message = new MessageWhatsapp($rappel['personne'], new \DateTimeImmutable($date), $rappel['texte'], $this->horloge->now());
            try {
                $message->envoye($this->client->envoyerModele($rappel['personne']->getTelephone(), $this->reglages->modele(), ReglagesWhatsapp::LANGUE, $rappel['parametres']));
                ++$envoyes;
            } catch (EnvoiRefuse $e) {
                $message->echoue($e->getMessage());
                $erreurs[] = sprintf('%s : %s', $rappel['personne']->getNom(), $e->getMessage());
            }
            // Enregistré tout de suite : un arrêt en route ne fait pas oublier ce qui est parti.
            $this->em->persist($message);
            $this->em->flush();
        }

        return ['envoyes' => $envoyes, 'erreurs' => $erreurs];
    }

    /** Ce qui empêcherait Meta d'accepter ce texte, ou l'application de l'envoyer. */
    public static function erreurDeTexte(string $texte): ?string
    {
        preg_match_all('/\{\{([123])\}\}/', $texte, $trouves);
        $variables = $trouves[1];
        sort($variables);

        return match (true) {
            '' === trim($texte) => 'Écrivez le texte du rappel.',
            mb_strlen($texte) > self::TEXTE_MAX => sprintf('Le texte dépasse %d caractères.', self::TEXTE_MAX),
            ['1', '2', '3'] !== $variables => 'Le texte doit contenir une fois chacun {{1}}, {{2}} et {{3}}.',
            1 === preg_match('/[{}]/', (string) preg_replace('/\{\{[123]\}\}/', '', $texte)) => 'Les accolades servent seulement à écrire {{1}}, {{2}} et {{3}}.',
            1 === preg_match('/^\s*\{\{|\}\}[\s\p{P}]*$/u', $texte) => 'Le texte ne peut ni commencer ni finir par {{1}}, {{2}} ou {{3}}.',
            1 === preg_match('/\}\}\s*\{\{/', $texte) => 'Séparez {{1}}, {{2}} et {{3}} par des mots.',
            default => null,
        };
    }

    /** @param list<string> $parametres */
    private function texte(array $parametres): string
    {
        return strtr($this->reglages->texte(), ['{{1}}' => $parametres[0], '{{2}}' => $parametres[1], '{{3}}' => $parametres[2]]);
    }
}
