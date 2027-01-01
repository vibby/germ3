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
        private readonly \App\Repository\DutyRepository $duties,
        private readonly \App\Repository\EventRepository $events,
        private readonly RoleRepository $roles,
        private readonly \App\Repository\DepartmentRepository $departments,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route(['fr' => '/postes', 'en' => '/en/positions', 'de' => '/de/aufgaben', 'es' => '/es/puestos', 'pt' => '/pt/funcoes'], name: 'duties', methods: ['GET'])]
    public function list(\App\Repository\PersonRepository $people): Response
    {
        $count = [];
        foreach ($people->findAll() as $person) {
            foreach ($person->getRoles() as $role) {
                $count[$role->getId()] = ($count[$role->getId()] ?? 0) + 1;
            }
        }

        $coordinators = [];
        foreach ($people->findBy(['admin' => true]) as $person) {
            if (null !== $person->getDepartment()) {
                $coordinators[$person->getDepartment()->getId()][] = $person;
            }
        }

        return $this->render('duties/list.html.twig', [
            'postes' => $this->duties->inOrder(),
            'evenements' => $this->events->inOrder(),
            'nombre' => $count,
            'departements' => $this->departments->inOrder(),
            'responsables' => $coordinators,
            'departement_max' => \App\Entity\Department::MAX_LENGTH,
        ]);
    }

    #[Route(['fr' => '/postes/nouveau', 'en' => '/en/positions/new', 'de' => '/de/aufgaben/neu', 'es' => '/es/puestos/nuevo', 'pt' => '/pt/funcoes/novo'], name: 'duty_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        return $this->form($request, null);
    }

    #[Route(['fr' => '/postes/{id}', 'en' => '/en/positions/{id}', 'de' => '/de/aufgaben/{id}', 'es' => '/es/puestos/{id}', 'pt' => '/pt/funcoes/{id}'], name: 'duty_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(\App\Entity\Duty $duty, Request $request): Response
    {
        return $this->form($request, $duty);
    }

    #[Route(['fr' => '/postes/{id}/supprimer', 'en' => '/en/positions/{id}/delete', 'de' => '/de/aufgaben/{id}/loeschen', 'es' => '/es/puestos/{id}/eliminar', 'pt' => '/pt/funcoes/{id}/excluir'], name: 'duty_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(\App\Entity\Duty $duty, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('poste_supprimer', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $label = $duty->getLabel();
        $this->rereadRow($duty);
        $this->em->remove($duty);
        $this->em->flush();
        $this->forgetRolesWithoutDuty();
        $this->addFlash('success', t('The position “%poste%” has been deleted. The Google Sheet was not touched.', ['%poste%' => $label]));

        return $this->redirectToRoute('duties');
    }

    private function form(Request $request, ?\App\Entity\Duty $duty): Response
    {
        $existing = $this->duties->inOrder();
        $events = $this->events->inOrder();
        $input = [
            'evenement' => $duty?->getEvent()->getId() ?? $request->query->getInt('evenement', $events[0]?->getId() ?? 0),
            'libelle' => $duty?->getLabel() ?? '',
            'libelle_sheet' => $duty?->getSheetLabel() ?? '',
            'places' => $duty?->getPlaces() ?? 1,
            'ordre' => $duty?->getRank() ?? ([] === $existing ? 1 : end($existing)->getRank() + 1),
            'departement' => $duty?->getDepartment()?->getId() ?? $request->query->getInt('departement'),
        ];
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('poste', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $input = [
                'evenement' => (int) $request->request->get('evenement'),
                'libelle' => trim((string) $request->request->get('libelle')),
                'libelle_sheet' => trim((string) $request->request->get('libelle_sheet')),
                'places' => (int) $request->request->get('places'),
                'ordre' => (int) $request->request->get('ordre'),
                'departement' => (int) $request->request->get('departement'),
            ];
            $event = $this->events->find($input['evenement']);
            $error = null === $event ? 'Choose the position’s event.' : $this->error($duty, $event, $input, $existing);
            if (null === $error) {
                return $this->save($duty, $event, $input, $existing);
            }
        }

        return $this->render('duties/form.html.twig', [
            'poste' => $duty,
            'saisie' => $input,
            'evenements' => $events,
            'erreur' => $error,
            'roles' => $this->roles->inOrder(),
            'departements' => $this->departments->inOrder(),
            'places_max' => self::MAX_SLOTS,
        ], new Response(status: null === $error ? 200 : 422));
    }

    /**
     * @param array{evenement: int, libelle: string, libelle_sheet: string, places: int, ordre: int, departement: int} $input
     * @param list<\App\Entity\Duty>                                                                              $existing
     */
    private function error(?\App\Entity\Duty $duty, \App\Entity\Event $event, array $input, array $existing): string|TranslatableMessage|null
    {
        if ('' === $input['libelle'] || '' === rtrim($input['libelle_sheet'], '* ')) {
            return 'Enter the position’s role and the label of its row in the Sheet.';
        }
        if (mb_strlen($input['libelle']) > 100 || mb_strlen($input['libelle_sheet']) > 100) {
            return 'A label cannot exceed 100 characters.';
        }
        if ($input['places'] < 1 || $input['places'] > self::MAX_SLOTS) {
            return t('The number of people goes from 1 to %n%.', ['%n%' => self::MAX_SLOTS]);
        }
        if ($input['ordre'] < 0 || $input['ordre'] > 1000) {
            return 'The order goes from 0 to 1000.';
        }
        // Même libellé : les postes se partagent la case. Des libellés différents qui
        // reconnaissent la même ligne seraient ambigus.
        $candidate = new \App\Entity\Duty($event, '', $input['libelle'], $input['libelle_sheet']);
        $normalized = fn (\App\Entity\Duty $r) => Text::label(rtrim($r->getSheetLabel(), '* '));
        foreach ($existing as $other) {
            if ($other !== $duty && !$other->sharesItsRowWith($candidate) && ($other->matches($normalized($candidate)) || $candidate->matches($normalized($other)))) {
                return t('This Sheet row already belongs to the position “%poste%”. To share its cells, write the same label: %libelle%', ['%poste%' => $other->getLabel(), '%libelle%' => $other->getSheetLabel()]);
            }
        }

        return null;
    }

    /**
     * @param array{evenement: int, libelle: string, libelle_sheet: string, places: int, ordre: int, departement: int} $input
     * @param list<\App\Entity\Duty>                                                                              $existing
     */
    private function save(?\App\Entity\Duty $duty, \App\Entity\Event $event, array $input, array $existing): Response
    {
        $reread = null === $duty || $duty->getEvent() !== $event || $duty->getSheetLabel() !== $input['libelle_sheet'] || $duty->getPlaces() !== $input['places'] || $duty->getRank() !== $input['ordre'];
        $role = $this->roles->named($input['libelle']);
        if (null === $role && null !== $duty && 1 === $this->duties->count(['role' => $duty->getRole()])) {
            // Un nouveau nom pour un rôle que seul ce poste utilise : on le renomme, les personnes le gardent.
            $role = $duty->getRole();
            $role->rename($input['libelle']);
        }
        $role ??= new Role($input['libelle']);
        if (null === $duty) {
            $duty = new \App\Entity\Duty($event, $this->key($input['libelle'], $existing), $role, $input['libelle_sheet'], $input['places'], $input['ordre']);
            $this->em->persist($duty);
        } else {
            if ($reread) {
                $this->rereadRow($duty);
            }
            if ($duty->getEvent() !== $event) {
                // Les dates changent avec l'événement : le planning du poste est relu du Sheet.
                $this->em->createQuery('DELETE FROM '.\App\Entity\Assignment::class.' a WHERE a.duty = :poste')->execute(['poste' => $duty]);
                $duty->move($event);
            }
            $duty->update($role, $input['libelle_sheet'], $input['places'], $input['ordre']);
        }
        // Un département inconnu (supprimé entre-temps) : aucun.
        $duty->setDepartment(0 === $input['departement'] ? null : $this->departments->find($input['departement']));
        if ($reread) {
            $this->rereadRow($duty);
        }
        $this->em->flush();
        $this->forgetRolesWithoutDuty();
        $this->addFlash('success', new Phrases(t('The position “%poste%” is saved.', ['%poste%' => $duty->getLabel()]), $reread ? 'Synchronise the quarter to read its row in the Google Sheet.' : null));

        return $this->redirectToRoute('duties');
    }

    /**
     * Sans copie de ses cellules, une ligne est relue en entier à la prochaine
     * synchronisation, pour tous les postes qui se la partagent.
     */
    private function rereadRow(\App\Entity\Duty $duty): void
    {
        $group = array_filter($this->duties->findAll(), fn (\App\Entity\Duty $r) => $r->sharesItsRowWith($duty));
        if ([] !== $group) {
            $this->em->createQuery('DELETE FROM '.\App\Entity\SyncedCell::class.' c WHERE c.duty IN (:postes)')->execute(['postes' => array_values($group)]);
        }
    }

    /** Un rôle qui ne sert plus à aucun poste disparaît, et des fiches des personnes. */
    private function forgetRolesWithoutDuty(): void
    {
        $this->em->createQuery('DELETE FROM '.Role::class.' r WHERE r NOT IN (SELECT IDENTITY(p.role) FROM '.\App\Entity\Duty::class.' p)')->execute();
    }

    /** @param list<\App\Entity\Duty> $existing */
    private function key(string $label, array $existing): string
    {
        $base = trim(substr((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(Text::withoutAccents($label))), 0, 50), '_') ?: 'poste';
        $taken = array_map(fn (\App\Entity\Duty $r) => $r->getKey(), $existing);
        for ($key = $base, $n = 2; \in_array($key, $taken, true); ++$n) {
            $key = $base.'_'.$n;
        }

        return $key;
    }
}
