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
     * Texte de départ du modèle, modifiable dans les paramètres. Il ne dit pas de quel planning
     * il s'agit : l'appartenance religieuse est une donnée sensible.
     */
    public const TEXTE = 'Bonjour {{1}}, c’est Onésime, l’assistant du planning. Petit rappel : tu es au planning du {{2}} pour {{3}}. En cas d’empêchement, préviens vite ton responsable.';
    public const TEXTE_MAX = 1024;

    /** Valeurs d'exemple, demandées par Meta pour vérifier le modèle. */
    public const EXEMPLE = ['Camille', 'samedi 2 janv.', 'sonorisation'];

    public function __construct(
        private readonly AffectationRepository $affectations,
        private readonly MessageWhatsappRepository $messages,
        private readonly ClientWhatsapp $client,
        private readonly ReglagesWhatsapp $reglages,
        private readonly EntityManagerInterface $em,
    ) {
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
