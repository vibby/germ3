<?php

namespace App\Controller;

use Symfony\Component\Translation\TranslatableMessage;
use App\Entity\CelluleSynchronisee;
use App\Entity\Evenement;
use App\Entity\Poste;
use App\Langue\Phrases;
use App\Planning\Grille\Texte;
use App\Repository\EvenementRepository;
use App\Entity\Role;
use App\Repository\PersonneRepository;
use App\Repository\RoleRepository;
use App\Repository\PosteRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

#[Route('/postes')]
final class PosteController extends AbstractController
{
    private const PLACES_MAX = 20;

    public function __construct(
        private readonly PosteRepository $postes,
        private readonly EvenementRepository $evenements,
        private readonly RoleRepository $roles,
        private readonly \App\Repository\DepartementRepository $departements,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('', name: 'postes', methods: ['GET'])]
    public function liste(PersonneRepository $personnes): Response
    {
        $nombre = [];
        foreach ($personnes->findAll() as $personne) {
            foreach ($personne->getRoles() as $role) {
                $nombre[$role->getId()] = ($nombre[$role->getId()] ?? 0) + 1;
            }
        }

        $responsables = [];
        foreach ($personnes->findBy(['admin' => true]) as $personne) {
            if (null !== $personne->getDepartement()) {
                $responsables[$personne->getDepartement()->getId()][] = $personne;
            }
        }

        return $this->render('postes/liste.html.twig', [
            'postes' => $this->postes->enOrdre(),
            'evenements' => $this->evenements->enOrdre(),
            'nombre' => $nombre,
            'departements' => $this->departements->enOrdre(),
            'responsables' => $responsables,
            'departement_max' => \App\Entity\Departement::LONGUEUR_MAX,
        ]);
    }

    #[Route('/nouveau', name: 'poste_nouveau', methods: ['GET', 'POST'])]
    public function nouveau(Request $request): Response
    {
        return $this->formulaire($request, null);
    }

    #[Route('/{id}', name: 'poste_modifier', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function modifier(Poste $poste, Request $request): Response
    {
        return $this->formulaire($request, $poste);
    }

    #[Route('/{id}/supprimer', name: 'poste_supprimer', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function supprimer(Poste $poste, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('poste_supprimer', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $libelle = $poste->getLibelle();
        $this->relireLaLigne($poste);
        $this->em->remove($poste);
        $this->em->flush();
        $this->oublierLesRolesSansPoste();
        $this->addFlash('succes', t('Le poste « %poste% » a été supprimé. Le Google Sheet n’a pas été touché.', ['%poste%' => $libelle]));

        return $this->redirectToRoute('postes');
    }

    private function formulaire(Request $request, ?Poste $poste): Response
    {
        $existants = $this->postes->enOrdre();
        $evenements = $this->evenements->enOrdre();
        $saisie = [
            'evenement' => $poste?->getEvenement()->getId() ?? $request->query->getInt('evenement', $evenements[0]?->getId() ?? 0),
            'libelle' => $poste?->getLibelle() ?? '',
            'libelle_sheet' => $poste?->getLibelleSheet() ?? '',
            'places' => $poste?->getPlaces() ?? 1,
            'ordre' => $poste?->getOrdre() ?? ([] === $existants ? 1 : end($existants)->getOrdre() + 1),
            'departement' => $poste?->getDepartement()?->getId() ?? $request->query->getInt('departement'),
        ];
        $erreur = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('poste', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $saisie = [
                'evenement' => (int) $request->request->get('evenement'),
                'libelle' => trim((string) $request->request->get('libelle')),
                'libelle_sheet' => trim((string) $request->request->get('libelle_sheet')),
                'places' => (int) $request->request->get('places'),
                'ordre' => (int) $request->request->get('ordre'),
                'departement' => (int) $request->request->get('departement'),
            ];
            $evenement = $this->evenements->find($saisie['evenement']);
            $erreur = null === $evenement ? 'Choisissez l’événement du poste.' : $this->erreur($poste, $evenement, $saisie, $existants);
            if (null === $erreur) {
                return $this->enregistrer($poste, $evenement, $saisie, $existants);
            }
        }

        return $this->render('postes/formulaire.html.twig', [
            'poste' => $poste,
            'saisie' => $saisie,
            'evenements' => $evenements,
            'erreur' => $erreur,
            'roles' => $this->roles->enOrdre(),
            'departements' => $this->departements->enOrdre(),
            'places_max' => self::PLACES_MAX,
        ], new Response(status: null === $erreur ? 200 : 422));
    }

    /**
     * @param array{evenement: int, libelle: string, libelle_sheet: string, places: int, ordre: int, departement: int} $saisie
     * @param list<Poste>                                                                              $existants
     */
    private function erreur(?Poste $poste, Evenement $evenement, array $saisie, array $existants): string|TranslatableMessage|null
    {
        if ('' === $saisie['libelle'] || '' === rtrim($saisie['libelle_sheet'], '* ')) {
            return 'Indiquez le rôle du poste et le libellé de sa ligne dans le Sheet.';
        }
        if (mb_strlen($saisie['libelle']) > 100 || mb_strlen($saisie['libelle_sheet']) > 100) {
            return 'Un libellé ne peut pas dépasser 100 caractères.';
        }
        if ($saisie['places'] < 1 || $saisie['places'] > self::PLACES_MAX) {
            return t('Le nombre de personnes va de 1 à %n%.', ['%n%' => self::PLACES_MAX]);
        }
        if ($saisie['ordre'] < 0 || $saisie['ordre'] > 1000) {
            return 'L’ordre va de 0 à 1000.';
        }
        // Même libellé : les postes se partagent la case. Des libellés différents qui
        // reconnaissent la même ligne seraient ambigus.
        $candidat = new Poste($evenement, '', $saisie['libelle'], $saisie['libelle_sheet']);
        $norme = fn (Poste $r) => Texte::libelle(rtrim($r->getLibelleSheet(), '* '));
        foreach ($existants as $autre) {
            if ($autre !== $poste && !$autre->partageSaLigneAvec($candidat) && ($autre->correspondA($norme($candidat)) || $candidat->correspondA($norme($autre)))) {
                return t('Cette ligne du Sheet est déjà celle du poste « %poste% ». Pour partager ses cases, écrivez le même libellé : %libelle%', ['%poste%' => $autre->getLibelle(), '%libelle%' => $autre->getLibelleSheet()]);
            }
        }

        return null;
    }

    /**
     * @param array{evenement: int, libelle: string, libelle_sheet: string, places: int, ordre: int, departement: int} $saisie
     * @param list<Poste>                                                                              $existants
     */
    private function enregistrer(?Poste $poste, Evenement $evenement, array $saisie, array $existants): Response
    {
        $relire = null === $poste || $poste->getEvenement() !== $evenement || $poste->getLibelleSheet() !== $saisie['libelle_sheet'] || $poste->getPlaces() !== $saisie['places'] || $poste->getOrdre() !== $saisie['ordre'];
        $role = $this->roles->nomme($saisie['libelle']);
        if (null === $role && null !== $poste && 1 === $this->postes->count(['role' => $poste->getRole()])) {
            // Un nouveau nom pour un rôle que seul ce poste utilise : on le renomme, les personnes le gardent.
            $role = $poste->getRole();
            $role->renommer($saisie['libelle']);
        }
        $role ??= new Role($saisie['libelle']);
        if (null === $poste) {
            $poste = new Poste($evenement, $this->cle($saisie['libelle'], $existants), $role, $saisie['libelle_sheet'], $saisie['places'], $saisie['ordre']);
            $this->em->persist($poste);
        } else {
            if ($relire) {
                $this->relireLaLigne($poste);
            }
            if ($poste->getEvenement() !== $evenement) {
                // Les dates changent avec l'événement : le planning du poste est relu du Sheet.
                $this->em->createQuery('DELETE FROM '.\App\Entity\Affectation::class.' a WHERE a.poste = :poste')->execute(['poste' => $poste]);
                $poste->deplacer($evenement);
            }
            $poste->modifier($role, $saisie['libelle_sheet'], $saisie['places'], $saisie['ordre']);
        }
        // Un département inconnu (supprimé entre-temps) : aucun.
        $poste->setDepartement(0 === $saisie['departement'] ? null : $this->departements->find($saisie['departement']));
        if ($relire) {
            $this->relireLaLigne($poste);
        }
        $this->em->flush();
        $this->oublierLesRolesSansPoste();
        $this->addFlash('succes', new Phrases(t('Le poste « %poste% » est enregistré.', ['%poste%' => $poste->getLibelle()]), $relire ? 'Synchronisez le trimestre pour lire sa ligne dans le Google Sheet.' : null));

        return $this->redirectToRoute('postes');
    }

    /**
     * Sans copie de ses cellules, une ligne est relue en entier à la prochaine
     * synchronisation, pour tous les postes qui se la partagent.
     */
    private function relireLaLigne(Poste $poste): void
    {
        $groupe = array_filter($this->postes->findAll(), fn (Poste $r) => $r->partageSaLigneAvec($poste));
        if ([] !== $groupe) {
            $this->em->createQuery('DELETE FROM '.CelluleSynchronisee::class.' c WHERE c.poste IN (:postes)')->execute(['postes' => array_values($groupe)]);
        }
    }

    /** Un rôle qui ne sert plus à aucun poste disparaît, et des fiches des personnes. */
    private function oublierLesRolesSansPoste(): void
    {
        $this->em->createQuery('DELETE FROM '.Role::class.' r WHERE r NOT IN (SELECT IDENTITY(p.role) FROM '.Poste::class.' p)')->execute();
    }

    /** @param list<Poste> $existants */
    private function cle(string $libelle, array $existants): string
    {
        $base = trim(substr((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(Texte::sansAccents($libelle))), 0, 50), '_') ?: 'poste';
        $prises = array_map(fn (Poste $r) => $r->getCle(), $existants);
        for ($cle = $base, $n = 2; \in_array($cle, $prises, true); ++$n) {
            $cle = $base.'_'.$n;
        }

        return $cle;
    }
}
