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
        private readonly Scope $scope,
        private readonly \App\Repository\DutyRepository $duties,
        private readonly \App\Repository\PersonRepository $people,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/doc', name: 'api_doc')]
    public function doc(): JsonResponse
    {
        $doc = Yaml::parseFile(__DIR__.'/../../config/api/openapi.yaml');
        $address = $this->generateUrl('api_doc', [], \Symfony\Component\Routing\Generator\UrlGeneratorInterface::ABSOLUTE_URL);
        $doc['servers'] = [['url' => substr($address, 0, -\strlen('/doc'))]];

        return new JsonResponse($doc);
    }

    #[Route('/me', name: 'api_me')]
    public function me(): JsonResponse
    {
        $person = $this->owner();

        return self::data([
            'id' => $person->getId(),
            'full_name' => $person->getFullName(),
            'super_admin' => $this->scope->isSuperAdmin(),
            'department' => Output::department($person->getDepartment()),
        ]);
    }

    /** The token holder's upcoming services, except those they withdrew from. */
    #[Route('/me/services', name: 'api_my_services')]
    public function myServices(): JsonResponse
    {
        $assignments = $this->em->createQueryBuilder()
            ->select('a', 'p', 'e', 'l')->from(\App\Entity\Assignment::class, 'a')
            ->join('a.duty', 'p')->join('p.event', 'e')->join('e.venue', 'l')
            ->where('a.person = :personne')->andWhere('a.date >= :aujourdhui')->andWhere('a.status != :refuse')
            ->setParameter('personne', $this->owner())
            ->setParameter('aujourdhui', new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d')), Types::DATE_IMMUTABLE)
            ->setParameter('refuse', Status::Refused)
            ->orderBy('a.date')->addOrderBy('e.rank')->addOrderBy('p.rank')
            ->getQuery()->getResult();

        return self::data(array_map(Output::assignment(...), $assignments));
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
        $quarterId = $this->integer($request, 'quarter');
        $quarter = null === $quarterId
            ? $this->em->getRepository(\App\Entity\Quarter::class)->findOneBy([], ['id' => 'DESC'])
            : $this->find(\App\Entity\Quarter::class, $quarterId);
        if (null === $quarter) {
            return self::data(['quarter' => null, 'assignments' => []]);
        }
        $duties = $this->scope->duties($this->duties->inOrder());
        $dutyId = $this->integer($request, 'duty');
        if (null !== $dutyId) {
            $duties = array_values(array_filter($duties, fn (\App\Entity\Duty $p) => $p->getId() === $dutyId));
        }
        $query = $this->em->createQueryBuilder()
            ->select('a', 'p', 'e', 'l', 'pe')->from(\App\Entity\Assignment::class, 'a')
            ->join('a.duty', 'p')->join('p.event', 'e')->join('e.venue', 'l')->leftJoin('a.person', 'pe')
            ->where('a.quarter = :trimestre')->andWhere('a.duty IN (:postes)')
            ->setParameter('trimestre', $quarter)->setParameter('postes', [] === $duties ? [0] : $duties)
            ->orderBy('a.date')->addOrderBy('e.rank')->addOrderBy('p.rank')->addOrderBy('a.position');
        foreach (['from' => '>=', 'to' => '<='] as $parameter => $comparison) {
            if (null !== $date = $this->date($request, $parameter)) {
                $query->andWhere("a.date $comparison :$parameter")->setParameter($parameter, $date, Types::DATE_IMMUTABLE);
            }
        }

        return self::data([
            'quarter' => Output::quarter($quarter),
            'assignments' => array_map(Output::assignment(...), $query->getQuery()->getResult()),
        ]);
    }

    #[Route('/duties', name: 'api_duties')]
    public function duties(): JsonResponse
    {
        return self::data(array_map(Output::duty(...), $this->scope->duties($this->duties->inOrder())));
    }

    #[Route('/duties/{id}', name: 'api_duty', requirements: ['id' => '\d+'])]
    public function duty(int $id): JsonResponse
    {
        $duty = $this->find(\App\Entity\Duty::class, $id);
        if (!$this->scope->covers($duty)) {
            throw $this->createAccessDeniedException();
        }

        return self::data(Output::duty($duty));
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
        $result = $this->people->search((string) $request->query->get('name', ''), $this->integer($request, 'role'), $page, self::PER_PAGE);
        $fields = $this->fields($request);

        return new JsonResponse([
            'data' => array_map(fn (\App\Entity\Person $p) => Output::person($p, $fields), $result['personnes']),
            'pagination' => ['page' => $page, 'per_page' => self::PER_PAGE, 'total' => $result['total'], 'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE))],
        ]);
    }

    #[Route('/people/{id}', name: 'api_person', requirements: ['id' => '\d+'])]
    public function person(int $id, Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_SUPER_ADMIN');

        return self::data(Output::person($this->find(\App\Entity\Person::class, $id), $this->fields($request)));
    }

    private static function data(mixed $data): JsonResponse
    {
        return new JsonResponse(['data' => $data]);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $className
     *
     * @return T
     */
    private function find(string $className, int $id): object
    {
        return $this->em->find($className, $id) ?? throw new NotFoundHttpException('Not found.');
    }

    private function owner(): \App\Entity\Person
    {
        $user = $this->getUser();

        return $user instanceof AdminUser ? $this->find(\App\Entity\Person::class, $user->getId()) : throw $this->createAccessDeniedException();
    }

    private function integer(Request $request, string $name): ?int
    {
        $value = (string) $request->query->get($name, '');
        if ('' === $value) {
            return null;
        }
        if (!ctype_digit($value)) {
            throw new BadRequestHttpException(sprintf('"%s" must be a whole number.', $name));
        }

        return (int) $value;
    }

    private function date(Request $request, string $name): ?\DateTimeImmutable
    {
        $value = (string) $request->query->get($name, '');
        if ('' === $value) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (false === $date || $date->format('Y-m-d') !== $value) {
            throw new BadRequestHttpException(sprintf('"%s" is a YYYY-MM-DD date.', $name));
        }

        return $date;
    }

    /** @return list<string> */
    private function fields(Request $request): array
    {
        $fields = array_values(array_filter(array_map('trim', explode(',', (string) $request->query->get('fields', '')))));
        if ([] !== $unknown = array_diff($fields, ['contact', 'address'])) {
            throw new BadRequestHttpException(sprintf('Unknown fields: %s. Possible: contact, address.', implode(', ', $unknown)));
        }

        return $fields;
    }
}
