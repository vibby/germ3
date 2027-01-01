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
        private readonly \App\Repository\DepartmentRepository $departments,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route(['fr' => '/postes/departements', 'en' => '/en/positions/departments', 'de' => '/de/aufgaben/abteilungen', 'es' => '/es/puestos/departamentos', 'pt' => '/pt/funcoes/departamentos'], name: 'department_add', methods: ['POST'])]
    public function add(Request $request): Response
    {
        $this->check($request);
        $name = self::name($request);
        if (null !== ($error = $this->error($name, null))) {
            return $this->back('error', $error);
        }
        $this->em->persist(new \App\Entity\Department($name));
        $this->em->flush();

        return $this->back('success', t('The department “%name%” is created. Attach positions to it, then coordinators from their record.', ['%name%' => $name]));
    }

    #[Route(['fr' => '/postes/departements/{id}', 'en' => '/en/positions/departments/{id}', 'de' => '/de/aufgaben/abteilungen/{id}', 'es' => '/es/puestos/departamentos/{id}', 'pt' => '/pt/funcoes/departamentos/{id}'], name: 'department_rename', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function rename(\App\Entity\Department $department, Request $request): Response
    {
        $this->check($request);
        $name = self::name($request);
        if (null !== ($error = $this->error($name, $department))) {
            return $this->back('error', $error);
        }
        $department->rename($name);
        $this->em->flush();

        return $this->back('success', t('The department is now called “%name%”.', ['%name%' => $name]));
    }

    #[Route(['fr' => '/postes/departements/{id}/supprimer', 'en' => '/en/positions/departments/{id}/delete', 'de' => '/de/aufgaben/abteilungen/{id}/loeschen', 'es' => '/es/puestos/departamentos/{id}/eliminar', 'pt' => '/pt/funcoes/departamentos/{id}/excluir'], name: 'department_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(\App\Entity\Department $department, Request $request): Response
    {
        $this->check($request);
        // Sans département, un responsable deviendrait super admin : on ne le fait pas en silence.
        $coordinators = $this->em->getRepository(\App\Entity\Person::class)->count(['department' => $department]);
        if ($coordinators > 0) {
            return $this->back('error', t('The department “%name%” still has %n% coordinator(s). First change their department, or remove them from the admin group, from their record.', ['%name%' => $department->getName(), '%n%' => $coordinators]));
        }
        $name = $department->getName();
        $this->em->createQuery('UPDATE '.\App\Entity\Duty::class.' p SET p.department = NULL WHERE p.department = :d')->execute(['d' => $department]);
        $this->em->remove($department);
        $this->em->flush();

        return $this->back('success', t('The department “%name%” is deleted. Its positions no longer have a department: only super admins fill them.', ['%name%' => $name]));
    }

    private function check(Request $request): void
    {
        if (!$this->isCsrfTokenValid('departement', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
    }

    private static function name(Request $request): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $request->request->get('name')));
    }

    private function error(string $name, ?\App\Entity\Department $department): string|TranslatableInterface|null
    {
        return match (true) {
            '' === $name => 'Enter the department name.',
            mb_strlen($name) > \App\Entity\Department::MAX_LENGTH => t('A department name is at most %n% characters.', ['%n%' => \App\Entity\Department::MAX_LENGTH]),
            null !== $this->departments->named($name, $department) => t('The department “%name%” already exists.', ['%name%' => $name]),
            default => null,
        };
    }

    private function back(string $type, string|TranslatableInterface $message): Response
    {
        $this->addFlash($type, $message);

        return $this->redirectToRoute('duties', ['_fragment' => 'departements'], Response::HTTP_SEE_OTHER);
    }
}
