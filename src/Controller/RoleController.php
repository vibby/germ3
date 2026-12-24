<?php

namespace App\Controller;

use App\Entity\CelluleSynchronisee;
use App\Entity\Role;
use App\Planning\Grille\Texte;
use App\Repository\PersonneRepository;
use App\Repository\RoleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/roles')]
final class RoleController extends AbstractController
{
    private const PLACES_MAX = 20;

    public function __construct(
        private readonly RoleRepository $roles,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('', name: 'roles', methods: ['GET'])]
    public function liste(PersonneRepository $personnes): Response
    {
        $nombre = [];
        foreach ($personnes->findAll() as $personne) {
            foreach ($personne->getRoles() as $role) {
                $nombre[$role->getId()] = ($nombre[$role->getId()] ?? 0) + 1;
            }
        }

        return $this->render('roles/liste.html.twig', ['roles' => $this->roles->enOrdre(), 'nombre' => $nombre]);
    }

    #[Route('/nouveau', name: 'role_nouveau', methods: ['GET', 'POST'])]
    public function nouveau(Request $request): Response
    {
        return $this->formulaire($request, null);
    }

    #[Route('/{id}', name: 'role_modifier', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function modifier(Role $role, Request $request): Response
    {
        return $this->formulaire($request, $role);
    }

    #[Route('/{id}/supprimer', name: 'role_supprimer', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function supprimer(Role $role, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('role_supprimer', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $this->relireLaLigne($role);
        $this->em->remove($role);
        $this->em->flush();
        $this->addFlash('succes', sprintf('Le rôle « %s » a été supprimé. Le Google Sheet n’a pas été touché.', $role->getLibelle()));

        return $this->redirectToRoute('roles');
    }

    private function formulaire(Request $request, ?Role $role): Response
    {
        $existants = $this->roles->enOrdre();
        $saisie = [
            'libelle' => $role?->getLibelle() ?? '',
            'libelle_sheet' => $role?->getLibelleSheet() ?? '',
            'places' => $role?->getPlaces() ?? 1,
            'ordre' => $role?->getOrdre() ?? ([] === $existants ? 1 : end($existants)->getOrdre() + 1),
        ];
        $erreur = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('role', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $saisie = [
                'libelle' => trim((string) $request->request->get('libelle')),
                'libelle_sheet' => trim((string) $request->request->get('libelle_sheet')),
                'places' => (int) $request->request->get('places'),
                'ordre' => (int) $request->request->get('ordre'),
            ];
            $erreur = $this->erreur($role, $saisie, $existants);
            if (null === $erreur) {
                return $this->enregistrer($role, $saisie, $existants);
            }
        }

        return $this->render('roles/formulaire.html.twig', [
            'role' => $role,
            'saisie' => $saisie,
            'erreur' => $erreur,
            'places_max' => self::PLACES_MAX,
        ], new Response(status: null === $erreur ? 200 : 422));
    }

    /**
     * @param array{libelle: string, libelle_sheet: string, places: int, ordre: int} $saisie
     * @param list<Role>                                                              $existants
     */
    private function erreur(?Role $role, array $saisie, array $existants): ?string
    {
        if ('' === $saisie['libelle'] || '' === rtrim($saisie['libelle_sheet'], '* ')) {
            return 'Indiquez le nom du rôle et le libellé de sa ligne dans le Sheet.';
        }
        if (mb_strlen($saisie['libelle']) > 100 || mb_strlen($saisie['libelle_sheet']) > 100) {
            return 'Un libellé ne peut pas dépasser 100 caractères.';
        }
        if ($saisie['places'] < 1 || $saisie['places'] > self::PLACES_MAX) {
            return sprintf('Le nombre de personnes va de 1 à %d.', self::PLACES_MAX);
        }
        if ($saisie['ordre'] < 0 || $saisie['ordre'] > 1000) {
            return 'L’ordre va de 0 à 1000.';
        }
        // Même libellé : les rôles se partagent la case. Des libellés différents qui
        // reconnaissent la même ligne seraient ambigus.
        $candidat = new Role('', $saisie['libelle'], $saisie['libelle_sheet']);
        $norme = fn (Role $r) => Texte::libelle(rtrim($r->getLibelleSheet(), '* '));
        foreach ($existants as $autre) {
            if ($autre !== $role && !$autre->partageSaLigneAvec($candidat) && ($autre->correspondA($norme($candidat)) || $candidat->correspondA($norme($autre)))) {
                return sprintf('Cette ligne du Sheet est déjà celle du rôle « %s ». Pour partager ses cases, écrivez le même libellé : %s', $autre->getLibelle(), $autre->getLibelleSheet());
            }
        }

        return null;
    }

    /**
     * @param array{libelle: string, libelle_sheet: string, places: int, ordre: int} $saisie
     * @param list<Role>                                                              $existants
     */
    private function enregistrer(?Role $role, array $saisie, array $existants): Response
    {
        $relire = null === $role || $role->getLibelleSheet() !== $saisie['libelle_sheet'] || $role->getPlaces() !== $saisie['places'] || $role->getOrdre() !== $saisie['ordre'];
        if (null === $role) {
            $role = new Role($this->cle($saisie['libelle'], $existants), $saisie['libelle'], $saisie['libelle_sheet'], $saisie['places'], $saisie['ordre']);
            $this->em->persist($role);
        } else {
            if ($relire) {
                $this->relireLaLigne($role);
            }
            $role->modifier($saisie['libelle'], $saisie['libelle_sheet'], $saisie['places'], $saisie['ordre']);
        }
        if ($relire) {
            $this->relireLaLigne($role);
        }
        $this->em->flush();
        $this->addFlash('succes', sprintf('Le rôle « %s » est enregistré.%s', $role->getLibelle(), $relire ? ' Synchronisez le trimestre pour lire sa ligne dans le Google Sheet.' : ''));

        return $this->redirectToRoute('roles');
    }

    /**
     * Sans copie de ses cellules, une ligne est relue en entier à la prochaine
     * synchronisation, pour tous les rôles qui se la partagent.
     */
    private function relireLaLigne(Role $role): void
    {
        $groupe = array_filter($this->roles->findAll(), fn (Role $r) => $r->partageSaLigneAvec($role));
        if ([] !== $groupe) {
            $this->em->createQuery('DELETE FROM '.CelluleSynchronisee::class.' c WHERE c.role IN (:roles)')->execute(['roles' => array_values($groupe)]);
        }
    }

    /** @param list<Role> $existants */
    private function cle(string $libelle, array $existants): string
    {
        $base = trim(substr((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(Texte::sansAccents($libelle))), 0, 50), '_') ?: 'role';
        $prises = array_map(fn (Role $r) => $r->getCle(), $existants);
        for ($cle = $base, $n = 2; \in_array($cle, $prises, true); ++$n) {
            $cle = $base.'_'.$n;
        }

        return $cle;
    }
}
