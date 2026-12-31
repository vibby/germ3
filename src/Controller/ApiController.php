<?php

namespace App\Controller;

use App\Api\Output;
use App\Entity\Assignment;
use App\Entity\Department;
use App\Entity\Event;
use App\Entity\Venue;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Role;
use App\Entity\Quarter;
use App\Planning\Status;
use App\Repository\PersonRepository;
use App\Repository\DutyRepository;
use App\Security\Scope;
use App\Security\AdminUser;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Yaml\Yaml;

/**
 * API v1, read only. Each response is {"data": …}, with {"pagination": …}
 * for a paged list. The rights are those of the token's holder: a department
 * coordinator reads only their department's duties and their assignments;
 * people's records are for super admins.
 */
#[Route('/api/v1', methods: ['GET'])]
final class ApiController extends AbstractController
{
    public const PER_PAGE = 50;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Scope $perimetre,
        private readonly \App\Repository\DutyRepository $postes,
        private readonly \App\Repository\PersonRepository $personnes,
        private readonly ClockInterface $horloge,
    ) {
    }

    #[Route('/doc', name: 'api_doc')]
    public function doc(): JsonResponse
    {
        $doc = Yaml::parseFile(__DIR__.'/../../config/api/openapi.yaml');
        $adresse = $this->generateUrl('api_doc', [], \Symfony\Component\Routing\Generator\UrlGeneratorInterface::ABSOLUTE_URL);
        $doc['servers'] = [['url' => substr($adresse, 0, -\strlen('/doc'))]];

        return new JsonResponse($doc);
    }

    #[Route('/me', name: 'api_me')]
    public function me(): JsonResponse
    {
        $personne = $this->owner();

        return self::data([
            'id' => $personne->getId(),
            'full_name' => $personne->getFullName(),
            'super_admin' => $this->perimetre->isSuperAdmin(),
            'department' => Output::department($personne->getDepartment()),
        ]);
    }

    /** The token holder's upcoming services, except those they withdrew from. */
    #[Route('/me/services', name: 'api_my_services')]
    public function myServices(): JsonResponse
    {
        $affectations = $this->em->createQueryBuilder()
            ->select('a', 'p', 'e', 'l')->from(\App\Entity\Assignment::class, 'a')
            ->join('a.duty', 'p')->join('p.event', 'e')->join('e.venue', 'l')
            ->where('a.person = :personne')->andWhere('a.date >= :aujourdhui')->andWhere('a.status != :refuse')
            ->setParameter('personne', $this->owner())
            ->setParameter('aujourdhui', new \DateTimeImmutable($this->horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d')), Types::DATE_IMMUTABLE)
            ->setParameter('refuse', Status::Refused)
            ->orderBy('a.date')->addOrderBy('e.rank')->addOrderBy('p.rank')
            ->getQuery()->getResult();

        return self::data(array_map(Output::assignment(...), $affectations));
    }

    #[Route('/quarters', name: 'api_quarters')]
    public function quarters(): JsonResponse
    {
        return self::data(array_map(Output::quarter(...), $this->em->getRepository(\App\Entity\Quarter::class)->findBy([], ['id' => 'DESC'])));
    }

    #[Route('/quarters/{id}', name: 'api_quarter', requirements: ['id' => '\d+'])]
    public function quarter(int $id): JsonResponse
    {
        return self::data(Output::quarter($this->find(\App\Entity\Quarter::class, $id)));
    }

    /**
     * A quarter's assignments (the latest by default), within the token's
     * scope. Filters: quarter, duty, from, to (YYYY-MM-DD).
     */
    #[Route('/schedule', name: 'api_schedule')]
    public function schedule(Request $request): JsonResponse
    {
        $idTrimestre = $this->integer($request, 'quarter');
        $trimestre = null === $idTrimestre
            ? $this->em->getRepository(\App\Entity\Quarter::class)->findOneBy([], ['id' => 'DESC'])
            : $this->find(\App\Entity\Quarter::class, $idTrimestre);
        if (null === $trimestre) {
            return self::data(['quarter' => null, 'assignments' => []]);
        }
        $postes = $this->perimetre->duties($this->postes->enOrdre());
        $idPoste = $this->integer($request, 'duty');
        if (null !== $idPoste) {
            $postes = array_values(array_filter($postes, fn (\App\Entity\Duty $p) => $p->getId() === $idPoste));
        }
        $requete = $this->em->createQueryBuilder()
            ->select('a', 'p', 'e', 'l', 'pe')->from(\App\Entity\Assignment::class, 'a')
            ->join('a.duty', 'p')->join('p.event', 'e')->join('e.venue', 'l')->leftJoin('a.person', 'pe')
            ->where('a.quarter = :trimestre')->andWhere('a.duty IN (:postes)')
            ->setParameter('trimestre', $trimestre)->setParameter('postes', [] === $postes ? [0] : $postes)
            ->orderBy('a.date')->addOrderBy('e.rank')->addOrderBy('p.rank')->addOrderBy('a.position');
        foreach (['from' => '>=', 'to' => '<='] as $parametre => $comparaison) {
            if (null !== $date = $this->date($request, $parametre)) {
                $requete->andWhere("a.date $comparaison :$parametre")->setParameter($parametre, $date, Types::DATE_IMMUTABLE);
            }
        }

        return self::data([
            'quarter' => Output::quarter($trimestre),
            'assignments' => array_map(Output::assignment(...), $requete->getQuery()->getResult()),
        ]);
    }

    #[Route('/duties', name: 'api_duties')]
    public function duties(): JsonResponse
    {
        return self::data(array_map(Output::duty(...), $this->perimetre->duties($this->postes->enOrdre())));
    }

    #[Route('/duties/{id}', name: 'api_duty', requirements: ['id' => '\d+'])]
    public function duty(int $id): JsonResponse
    {
        $poste = $this->find(\App\Entity\Duty::class, $id);
        if (!$this->perimetre->covers($poste)) {
            throw $this->createAccessDeniedException();
        }

        return self::data(Output::duty($poste));
    }

    #[Route('/roles', name: 'api_roles')]
    public function roles(): JsonResponse
    {
        return self::data(array_map(Output::role(...), $this->em->getRepository(Role::class)->findBy([], ['label' => 'ASC'])));
    }

    #[Route('/events', name: 'api_events')]
    public function events(): JsonResponse
    {
        return self::data(array_map(Output::event(...), $this->em->getRepository(\App\Entity\Event::class)->findBy([], ['rank' => 'ASC'])));
    }

    #[Route('/venues', name: 'api_venues')]
    public function venues(): JsonResponse
    {
        return self::data(array_map(Output::venue(...), $this->em->getRepository(\App\Entity\Venue::class)->findBy([], ['rank' => 'ASC'])));
    }

    #[Route('/departments', name: 'api_departments')]
    public function departments(): JsonResponse
    {
        return self::data(array_map(Output::department(...), $this->em->getRepository(\App\Entity\Department::class)->findBy([], ['name' => 'ASC'])));
    }

    /**
     * Super admins only. Filters: name, role; page (50 per page).
     * Phone, e-mail and address only on request: fields=contact,address.
     */
    #[Route('/people', name: 'api_people')]
    public function people(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_SUPER_ADMIN');
        $page = $this->integer($request, 'page') ?? 1;
        if ($page < 1) {
            throw new BadRequestHttpException('"page" starts at 1.');
        }
        $resultat = $this->personnes->rechercher((string) $request->query->get('name', ''), $this->integer($request, 'role'), $page, self::PER_PAGE);
        $champs = $this->fields($request);

        return new JsonResponse([
            'data' => array_map(fn (\App\Entity\Person $p) => Output::person($p, $champs), $resultat['personnes']),
            'pagination' => ['page' => $page, 'per_page' => self::PER_PAGE, 'total' => $resultat['total'], 'pages' => max(1, (int) ceil($resultat['total'] / self::PER_PAGE))],
        ]);
    }

    #[Route('/people/{id}', name: 'api_person', requirements: ['id' => '\d+'])]
    public function person(int $id, Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_SUPER_ADMIN');

        return self::data(Output::person($this->find(\App\Entity\Person::class, $id), $this->fields($request)));
    }

    private static function data(mixed $donnees): JsonResponse
    {
        return new JsonResponse(['data' => $donnees]);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $classe
     *
     * @return T
     */
    private function find(string $classe, int $id): object
    {
        return $this->em->find($classe, $id) ?? throw new NotFoundHttpException('Not found.');
    }

    private function owner(): \App\Entity\Person
    {
        $utilisateur = $this->getUser();

        return $utilisateur instanceof AdminUser ? $this->find(\App\Entity\Person::class, $utilisateur->getId()) : throw $this->createAccessDeniedException();
    }

    private function integer(Request $request, string $nom): ?int
    {
        $valeur = (string) $request->query->get($nom, '');
        if ('' === $valeur) {
            return null;
        }
        if (!ctype_digit($valeur)) {
            throw new BadRequestHttpException(sprintf('"%s" must be a whole number.', $nom));
        }

        return (int) $valeur;
    }

    private function date(Request $request, string $nom): ?\DateTimeImmutable
    {
        $valeur = (string) $request->query->get($nom, '');
        if ('' === $valeur) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $valeur);
        if (false === $date || $date->format('Y-m-d') !== $valeur) {
            throw new BadRequestHttpException(sprintf('"%s" is a YYYY-MM-DD date.', $nom));
        }

        return $date;
    }

    /** @return list<string> */
    private function fields(Request $request): array
    {
        $champs = array_values(array_filter(array_map('trim', explode(',', (string) $request->query->get('fields', '')))));
        if ([] !== $inconnus = array_diff($champs, ['contact', 'address'])) {
            throw new BadRequestHttpException(sprintf('Unknown fields: %s. Possible: contact, address.', implode(', ', $inconnus)));
        }

        return $champs;
    }
}
