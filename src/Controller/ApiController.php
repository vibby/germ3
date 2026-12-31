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
 * API v1, en lecture seule. Chaque réponse est {"donnees": …}, avec
 * {"pagination": …} pour une liste paginée. Les droits sont ceux du titulaire
 * du jeton : un responsable de département ne lit que les postes de son
 * département et leurs affectations ; les fiches des personnes sont pour les
 * super admins.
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

    #[Route('/moi', name: 'api_moi')]
    public function me(): JsonResponse
    {
        $personne = $this->owner();

        return self::data([
            'id' => $personne->getId(),
            'nom_complet' => $personne->getFullName(),
            'super_admin' => $this->perimetre->isSuperAdmin(),
            'departement' => Output::department($personne->getDepartment()),
        ]);
    }

    /** Les services à venir du titulaire du jeton, sauf ceux dont il s'est désisté. */
    #[Route('/moi/services', name: 'api_mes_services')]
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

    #[Route('/trimestres', name: 'api_trimestres')]
    public function quarters(): JsonResponse
    {
        return self::data(array_map(Output::quarter(...), $this->em->getRepository(\App\Entity\Quarter::class)->findBy([], ['id' => 'DESC'])));
    }

    #[Route('/trimestres/{id}', name: 'api_trimestre', requirements: ['id' => '\d+'])]
    public function quarter(int $id): JsonResponse
    {
        return self::data(Output::quarter($this->find(\App\Entity\Quarter::class, $id)));
    }

    /**
     * Les affectations d'un trimestre (le plus récent par défaut), dans le
     * périmètre du jeton. Filtres : poste, depuis, jusqua (AAAA-MM-JJ).
     */
    #[Route('/planning', name: 'api_planning')]
    public function schedule(Request $request): JsonResponse
    {
        $idTrimestre = $this->integer($request, 'trimestre');
        $trimestre = null === $idTrimestre
            ? $this->em->getRepository(\App\Entity\Quarter::class)->findOneBy([], ['id' => 'DESC'])
            : $this->find(\App\Entity\Quarter::class, $idTrimestre);
        if (null === $trimestre) {
            return self::data(['trimestre' => null, 'affectations' => []]);
        }
        $postes = $this->perimetre->duties($this->postes->enOrdre());
        $idPoste = $this->integer($request, 'poste');
        if (null !== $idPoste) {
            $postes = array_values(array_filter($postes, fn (\App\Entity\Duty $p) => $p->getId() === $idPoste));
        }
        $requete = $this->em->createQueryBuilder()
            ->select('a', 'p', 'e', 'l', 'pe')->from(\App\Entity\Assignment::class, 'a')
            ->join('a.duty', 'p')->join('p.event', 'e')->join('e.venue', 'l')->leftJoin('a.person', 'pe')
            ->where('a.quarter = :trimestre')->andWhere('a.duty IN (:postes)')
            ->setParameter('trimestre', $trimestre)->setParameter('postes', [] === $postes ? [0] : $postes)
            ->orderBy('a.date')->addOrderBy('e.rank')->addOrderBy('p.rank')->addOrderBy('a.position');
        foreach (['depuis' => '>=', 'jusqua' => '<='] as $parametre => $comparaison) {
            if (null !== $date = $this->date($request, $parametre)) {
                $requete->andWhere("a.date $comparaison :$parametre")->setParameter($parametre, $date, Types::DATE_IMMUTABLE);
            }
        }

        return self::data([
            'trimestre' => Output::quarter($trimestre),
            'affectations' => array_map(Output::assignment(...), $requete->getQuery()->getResult()),
        ]);
    }

    #[Route('/postes', name: 'api_postes')]
    public function duties(): JsonResponse
    {
        return self::data(array_map(Output::duty(...), $this->perimetre->duties($this->postes->enOrdre())));
    }

    #[Route('/postes/{id}', name: 'api_poste', requirements: ['id' => '\d+'])]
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

    #[Route('/evenements', name: 'api_evenements')]
    public function events(): JsonResponse
    {
        return self::data(array_map(Output::event(...), $this->em->getRepository(\App\Entity\Event::class)->findBy([], ['rank' => 'ASC'])));
    }

    #[Route('/lieux', name: 'api_lieux')]
    public function venues(): JsonResponse
    {
        return self::data(array_map(Output::venue(...), $this->em->getRepository(\App\Entity\Venue::class)->findBy([], ['rank' => 'ASC'])));
    }

    #[Route('/departements', name: 'api_departements')]
    public function departments(): JsonResponse
    {
        return self::data(array_map(Output::department(...), $this->em->getRepository(\App\Entity\Department::class)->findBy([], ['name' => 'ASC'])));
    }

    /**
     * Super admins seulement. Filtres : nom, role ; page (50 par page).
     * Téléphone, e-mail et adresse seulement si demandés : champs=contact,adresse.
     */
    #[Route('/personnes', name: 'api_personnes')]
    public function people(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_SUPER_ADMIN');
        $page = $this->integer($request, 'page') ?? 1;
        if ($page < 1) {
            throw new BadRequestHttpException('« page » commence à 1.');
        }
        $resultat = $this->personnes->rechercher((string) $request->query->get('nom', ''), $this->integer($request, 'role'), $page, self::PER_PAGE);
        $champs = $this->fields($request);

        return new JsonResponse([
            'donnees' => array_map(fn (\App\Entity\Person $p) => Output::person($p, $champs), $resultat['personnes']),
            'pagination' => ['page' => $page, 'par_page' => self::PER_PAGE, 'total' => $resultat['total'], 'pages' => max(1, (int) ceil($resultat['total'] / self::PER_PAGE))],
        ]);
    }

    #[Route('/personnes/{id}', name: 'api_personne', requirements: ['id' => '\d+'])]
    public function person(int $id, Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_SUPER_ADMIN');

        return self::data(Output::person($this->find(\App\Entity\Person::class, $id), $this->fields($request)));
    }

    private static function data(mixed $donnees): JsonResponse
    {
        return new JsonResponse(['donnees' => $donnees]);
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
        return $this->em->find($classe, $id) ?? throw new NotFoundHttpException('Introuvable.');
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
            throw new BadRequestHttpException(sprintf('« %s » doit être un nombre entier.', $nom));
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
            throw new BadRequestHttpException(sprintf('« %s » est une date AAAA-MM-JJ.', $nom));
        }

        return $date;
    }

    /** @return list<string> */
    private function fields(Request $request): array
    {
        $champs = array_values(array_filter(array_map('trim', explode(',', (string) $request->query->get('champs', '')))));
        if ([] !== $inconnus = array_diff($champs, ['contact', 'adresse'])) {
            throw new BadRequestHttpException(sprintf('Champs inconnus : %s. Possibles : contact, adresse.', implode(', ', $inconnus)));
        }

        return $champs;
    }
}
