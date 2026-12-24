<?php

namespace App\Whatsapp;

use App\Entity\MessageWhatsapp;
use App\Entity\Personne;
use App\Entity\Trimestre;
use App\Planning\Statut;
use App\Planning\Synchronisation\Synchroniseur;
use App\Repository\AffectationRepository;
use App\Repository\MessageWhatsappRepository;
use Doctrine\ORM\EntityManagerInterface;

/** Rappelle à chacun, par WhatsApp, ce qu'il fait un samedi donné. */
final class Rappels
{
    /**
     * Texte du modèle à faire valider par Meta. Il ne dit pas de quel planning
     * il s'agit : l'appartenance religieuse est une donnée sensible.
     */
    public const TEXTE = 'Bonjour {{1}}, petit rappel : tu es au planning du {{2}} pour {{3}}. En cas d’empêchement, préviens vite ton responsable.';

    public function __construct(
        private readonly AffectationRepository $affectations,
        private readonly MessageWhatsappRepository $messages,
        private readonly ClientWhatsapp $client,
        private readonly ReglagesWhatsapp $reglages,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * Un rappel par personne, même si elle tient plusieurs rôles.
     *
     * @return array<int, array{personne: Personne, parametres: list<string>, texte: string, empechement: ?string, statut: Statut, dernier: ?MessageWhatsapp, echec: ?string}>
     */
    public function preparer(Trimestre $trimestre, string $date): array
    {
        $jour = new \DateTimeImmutable($date);
        $roles = $personnes = $statuts = [];
        foreach ($this->affectations->findBy(['trimestre' => $trimestre, 'date' => $jour]) as $a) {
            if (null !== $p = $a->getPersonne()) {
                $personnes[$p->getId()] = $p;
                $statuts[$p->getId()][$a->getStatut()->value] = $a->getStatut();
                $roles[$p->getId()][$a->getRole()->getOrdre().'-'.$a->getRole()->getId()] = mb_strtolower($a->getRole()->getLibelle());
            }
        }
        uasort($personnes, fn (Personne $a, Personne $b) => $a->getNom() <=> $b->getNom());

        $rappels = [];
        foreach ($personnes as $id => $personne) {
            ksort($roles[$id], \SORT_NATURAL);
            $parametres = [mb_convert_case($personne->getNom(), \MB_CASE_TITLE), Synchroniseur::dateLisible($date), implode(' et ', array_unique($roles[$id]))];
            $plusRecent = $this->messages->findOneBy(['personne' => $personne, 'date' => $jour], ['id' => 'DESC']);
            $rappels[$id] = [
                'personne' => $personne,
                'parametres' => $parametres,
                'texte' => self::texte($parametres),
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
            $message = new MessageWhatsapp($rappel['personne'], new \DateTimeImmutable($date), $rappel['texte']);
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

    /** @param list<string> $parametres */
    public static function texte(array $parametres): string
    {
        return strtr(self::TEXTE, ['{{1}}' => $parametres[0], '{{2}}' => $parametres[1], '{{3}}' => $parametres[2]]);
    }
}
