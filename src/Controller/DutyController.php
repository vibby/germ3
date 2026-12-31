<?php

namespace App\Controller;

use Symfony\Component\Translation\TranslatableMessage;
use App\Entity\SyncedCell;
use App\Entity\Event;
use App\Entity\Duty;
use App\Language\Phrases;
use App\Planning\Grid\Text;
use App\Repository\EventRepository;
use App\Entity\Role;
use App\Repository\PersonRepository;
use App\Repository\RoleRepository;
use App\Repository\DutyRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

final class DutyController extends AbstractController
{
    private const MAX_SLOTS = 20;

    public function __construct(
        private readonly \App\Repository\DutyRepository $postes,
        private readonly \App\Repository\EventRepository $evenements,
        private readonly RoleRepository $roles,
        private readonly \App\Repository\DepartmentRepository $departements,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route(['fr' => '/postes', 'en' => '/en/positions', 'de' => '/de/aufgaben', 'es' => '/es/puestos', 'pt' => '/pt/funcoes'], name: 'duties', methods: ['GET'])]
    public function list(\App\Repository\PersonRepository $personnes): Response
    {
        $nombre = [];
        foreach ($personnes->findAll() as $personne) {
            foreach ($personne->getRoles() as $role) {
                $nombre[$role->getId()] = ($nombre[$role->getId()] ?? 0) + 1;
            }
        }

        $responsables = [];
        foreach ($personnes->findBy(['admin' => true]) as $personne) {
            if (null !== $personne->getDepartment()) {
                $responsables[$personne->getDepartment()->getId()][] = $personne;
            }
        }

        return $this->render('postes/liste.html.twig', [
            'postes' => $this->postes->enOrdre(),
            'evenements' => $this->evenements->enOrdre(),
            'nombre' => $nombre,
            'departements' => $this->departements->enOrdre(),
            'responsables' => $responsables,
            'departement_max' => \App\Entity\Department::MAX_LENGTH,
        ]);
    }

    #[Route(['fr' => '/postes/nouveau', 'en' => '/en/positions/new', 'de' => '/de/aufgaben/neu', 'es' => '/es/puestos/nuevo', 'pt' => '/pt/funcoes/novo'], name: 'duty_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        return $this->form($request, null);
    }

    #[Route(['fr' => '/postes/{id}', 'en' => '/en/positions/{id}', 'de' => '/de/aufgaben/{id}', 'es' => '/es/puestos/{id}', 'pt' => '/pt/funcoes/{id}'], name: 'duty_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(\App\Entity\Duty $poste, Request $request): Response
    {
        return $this->form($request, $poste);
    }

    #[Route(['fr' => '/postes/{id}/supprimer', 'en' => '/en/positions/{id}/delete', 'de' => '/de/aufgaben/{id}/loeschen', 'es' => '/es/puestos/{id}/eliminar', 'pt' => '/pt/funcoes/{id}/excluir'], name: 'duty_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(\App\Entity\Duty $poste, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('poste_supprimer', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $libelle = $poste->getLabel();
        $this->rereadRow($poste);
        $this->em->remove($poste);
        $this->em->flush();
        $this->forgetRolesWithoutDuty();
        $this->addFlash('succes', t('The position “%poste%” has been deleted. The Google Sheet was not touched.', ['%poste%' => $libelle]));

        return $this->redirectToRoute('duties');
    }

    private function form(Request $request, ?\App\Entity\Duty $poste): Response
    {
        $existants = $this->postes->enOrdre();
        $evenements = $this->evenements->enOrdre();
        $saisie = [
            'evenement' => $poste?->getEvent()->getId() ?? $request->query->getInt('evenement', $evenements[0]?->getId() ?? 0),
            'libelle' => $poste?->getLabel() ?? '',
            'libelle_sheet' => $poste?->getSheetLabel() ?? '',
            'places' => $poste?->getPlaces() ?? 1,
            'ordre' => $poste?->getRank() ?? ([] === $existants ? 1 : end($existants)->getRank() + 1),
            'departement' => $poste?->getDepartment()?->getId() ?? $request->query->getInt('departement'),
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
            $erreur = null === $evenement ? 'Choose the position’s event.' : $this->error($poste, $evenement, $saisie, $existants);
            if (null === $erreur) {
                return $this->save($poste, $evenement, $saisie, $existants);
            }
        }

        return $this->render('postes/formulaire.html.twig', [
            'poste' => $poste,
            'saisie' => $saisie,
            'evenements' => $evenements,
            'erreur' => $erreur,
            'roles' => $this->roles->enOrdre(),
            'departements' => $this->departements->enOrdre(),
            'places_max' => self::MAX_SLOTS,
        ], new Response(status: null === $erreur ? 200 : 422));
    }

    /**
     * @param array{evenement: int, libelle: string, libelle_sheet: string, places: int, ordre: int, departement: int} $saisie
     * @param list<\App\Entity\Duty>                                                                              $existants
     */
    private function error(?\App\Entity\Duty $poste, \App\Entity\Event $evenement, array $saisie, array $existants): string|TranslatableMessage|null
    {
        if ('' === $saisie['libelle'] || '' === rtrim($saisie['libelle_sheet'], '* ')) {
            return 'Enter the position’s role and the label of its row in the Sheet.';
        }
        if (mb_strlen($saisie['libelle']) > 100 || mb_strlen($saisie['libelle_sheet']) > 100) {
            return 'A label cannot exceed 100 characters.';
        }
        if ($saisie['places'] < 1 || $saisie['places'] > self::MAX_SLOTS) {
            return t('The number of people goes from 1 to %n%.', ['%n%' => self::MAX_SLOTS]);
        }
        if ($saisie['ordre'] < 0 || $saisie['ordre'] > 1000) {
            return 'The order goes from 0 to 1000.';
        }
        // Même libellé : les postes se partagent la case. Des libellés différents qui
        // reconnaissent la même ligne seraient ambigus.
        $candidat = new \App\Entity\Duty($evenement, '', $saisie['libelle'], $saisie['libelle_sheet']);
        $norme = fn (\App\Entity\Duty $r) => Text::label(rtrim($r->getSheetLabel(), '* '));
        foreach ($existants as $autre) {
            if ($autre !== $poste && !$autre->sharesItsRowWith($candidat) && ($autre->matches($norme($candidat)) || $candidat->matches($norme($autre)))) {
                return t('This Sheet row already belongs to the position “%poste%”. To share its cells, write the same label: %libelle%', ['%poste%' => $autre->getLabel(), '%libelle%' => $autre->getSheetLabel()]);
            }
        }

        return null;
    }

    /**
     * @param array{evenement: int, libelle: string, libelle_sheet: string, places: int, ordre: int, departement: int} $saisie
     * @param list<\App\Entity\Duty>                                                                              $existants
     */
    private function save(?\App\Entity\Duty $poste, \App\Entity\Event $evenement, array $saisie, array $existants): Response
    {
        $relire = null === $poste || $poste->getEvent() !== $evenement || $poste->getSheetLabel() !== $saisie['libelle_sheet'] || $poste->getPlaces() !== $saisie['places'] || $poste->getRank() !== $saisie['ordre'];
        $role = $this->roles->nomme($saisie['libelle']);
        if (null === $role && null !== $poste && 1 === $this->postes->count(['role' => $poste->getRole()])) {
            // Un nouveau nom pour un rôle que seul ce poste utilise : on le renomme, les personnes le gardent.
            $role = $poste->getRole();
            $role->rename($saisie['libelle']);
        }
        $role ??= new Role($saisie['libelle']);
        if (null === $poste) {
            $poste = new \App\Entity\Duty($evenement, $this->key($saisie['libelle'], $existants), $role, $saisie['libelle_sheet'], $saisie['places'], $saisie['ordre']);
            $this->em->persist($poste);
        } else {
            if ($relire) {
                $this->rereadRow($poste);
            }
            if ($poste->getEvent() !== $evenement) {
                // Les dates changent avec l'événement : le planning du poste est relu du Sheet.
                $this->em->createQuery('DELETE FROM '.\App\Entity\Assignment::class.' a WHERE a.duty = :poste')->execute(['poste' => $poste]);
                $poste->move($evenement);
            }
            $poste->update($role, $saisie['libelle_sheet'], $saisie['places'], $saisie['ordre']);
        }
        // Un département inconnu (supprimé entre-temps) : aucun.
        $poste->setDepartment(0 === $saisie['departement'] ? null : $this->departements->find($saisie['departement']));
        if ($relire) {
            $this->rereadRow($poste);
        }
        $this->em->flush();
        $this->forgetRolesWithoutDuty();
        $this->addFlash('succes', new Phrases(t('The position “%poste%” is saved.', ['%poste%' => $poste->getLabel()]), $relire ? 'Synchronise the quarter to read its row in the Google Sheet.' : null));

        return $this->redirectToRoute('duties');
    }

    /**
     * Sans copie de ses cellules, une ligne est relue en entier à la prochaine
     * synchronisation, pour tous les postes qui se la partagent.
     */
    private function rereadRow(\App\Entity\Duty $poste): void
    {
        $groupe = array_filter($this->postes->findAll(), fn (\App\Entity\Duty $r) => $r->sharesItsRowWith($poste));
        if ([] !== $groupe) {
            $this->em->createQuery('DELETE FROM '.\App\Entity\SyncedCell::class.' c WHERE c.duty IN (:postes)')->execute(['postes' => array_values($groupe)]);
        }
    }

    /** Un rôle qui ne sert plus à aucun poste disparaît, et des fiches des personnes. */
    private function forgetRolesWithoutDuty(): void
    {
        $this->em->createQuery('DELETE FROM '.Role::class.' r WHERE r NOT IN (SELECT IDENTITY(p.role) FROM '.\App\Entity\Duty::class.' p)')->execute();
    }

    /** @param list<\App\Entity\Duty> $existants */
    private function key(string $libelle, array $existants): string
    {
        $base = trim(substr((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(Text::withoutAccents($libelle))), 0, 50), '_') ?: 'poste';
        $prises = array_map(fn (\App\Entity\Duty $r) => $r->getKey(), $existants);
        for ($cle = $base, $n = 2; \in_array($cle, $prises, true); ++$n) {
            $cle = $base.'_'.$n;
        }

        return $cle;
    }
}
