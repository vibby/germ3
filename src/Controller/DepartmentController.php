<?php

namespace App\Controller;

use App\Entity\Department;
use App\Entity\Person;
use App\Entity\Duty;
use App\Repository\DepartmentRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

/**
 * Les départements, sur la page Postes : chacun a ses postes, et des
 * responsables qui ne remplissent que ceux-là. Réservé aux super admins.
 */
final class DepartmentController extends AbstractController
{
    public function __construct(
        private readonly \App\Repository\DepartmentRepository $departements,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route(['fr' => '/postes/departements', 'en' => '/en/positions/departments', 'de' => '/de/aufgaben/abteilungen', 'es' => '/es/puestos/departamentos', 'pt' => '/pt/funcoes/departamentos'], name: 'department_add', methods: ['POST'])]
    public function add(Request $request): Response
    {
        $this->check($request);
        $nom = self::name($request);
        if (null !== ($erreur = $this->error($nom, null))) {
            return $this->back('error', $erreur);
        }
        $this->em->persist(new \App\Entity\Department($nom));
        $this->em->flush();

        return $this->back('success', t('The department “%nom%” is created. Attach positions to it, then coordinators from their record.', ['%nom%' => $nom]));
    }

    #[Route(['fr' => '/postes/departements/{id}', 'en' => '/en/positions/departments/{id}', 'de' => '/de/aufgaben/abteilungen/{id}', 'es' => '/es/puestos/departamentos/{id}', 'pt' => '/pt/funcoes/departamentos/{id}'], name: 'department_rename', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function rename(\App\Entity\Department $departement, Request $request): Response
    {
        $this->check($request);
        $nom = self::name($request);
        if (null !== ($erreur = $this->error($nom, $departement))) {
            return $this->back('error', $erreur);
        }
        $departement->rename($nom);
        $this->em->flush();

        return $this->back('success', t('The department is now called “%nom%”.', ['%nom%' => $nom]));
    }

    #[Route(['fr' => '/postes/departements/{id}/supprimer', 'en' => '/en/positions/departments/{id}/delete', 'de' => '/de/aufgaben/abteilungen/{id}/loeschen', 'es' => '/es/puestos/departamentos/{id}/eliminar', 'pt' => '/pt/funcoes/departamentos/{id}/excluir'], name: 'department_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(\App\Entity\Department $departement, Request $request): Response
    {
        $this->check($request);
        // Sans département, un responsable deviendrait super admin : on ne le fait pas en silence.
        $responsables = $this->em->getRepository(\App\Entity\Person::class)->count(['department' => $departement]);
        if ($responsables > 0) {
            return $this->back('error', t('The department “%nom%” still has %n% coordinator(s). First change their department, or remove them from the admin group, from their record.', ['%nom%' => $departement->getName(), '%n%' => $responsables]));
        }
        $nom = $departement->getName();
        $this->em->createQuery('UPDATE '.\App\Entity\Duty::class.' p SET p.department = NULL WHERE p.department = :d')->execute(['d' => $departement]);
        $this->em->remove($departement);
        $this->em->flush();

        return $this->back('success', t('The department “%nom%” is deleted. Its positions no longer have a department: only super admins fill them.', ['%nom%' => $nom]));
    }

    private function check(Request $request): void
    {
        if (!$this->isCsrfTokenValid('departement', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
    }

    private static function name(Request $request): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $request->request->get('nom')));
    }

    private function error(string $nom, ?\App\Entity\Department $departement): string|TranslatableInterface|null
    {
        return match (true) {
            '' === $nom => 'Enter the department name.',
            mb_strlen($nom) > \App\Entity\Department::MAX_LENGTH => t('A department name is at most %n% characters.', ['%n%' => \App\Entity\Department::MAX_LENGTH]),
            null !== $this->departements->nomme($nom, $departement) => t('The department “%nom%” already exists.', ['%nom%' => $nom]),
            default => null,
        };
    }

    private function back(string $type, string|TranslatableInterface $message): Response
    {
        $this->addFlash($type, $message);

        return $this->redirectToRoute('duties', ['_fragment' => 'departements'], Response::HTTP_SEE_OTHER);
    }
}
