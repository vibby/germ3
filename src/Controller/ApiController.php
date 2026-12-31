<?php

namespace App\Controller;

use App\Api\Sortie;
use App\Entity\Assignment;
use App\Entity\Department;
use App\Entity\Event;
use App\Entity\Venue;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Role;
use App\Entity\Quarter;
use App\Planning\Statut;
use App\Repository\PersonRepository;
use App\Repository\DutyRepository;
use App\Security\Perimetre;
use App\Security\Responsable;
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
    public const PAR_PAGE = 50;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Perimetre $perimetre,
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
    public function moi(): JsonResponse
    {
        $personne = $this->titulaire();

        return self::donnees([
            'id' => $personne->getId(),
            'nom_complet' => $personne->getFullName(),
            'super_admin' => $this->perimetre->estSuperAdmin(),
            'departement' => Sortie::departement($personne->getDepartment()),
        ]);
    }

    /** Les services à venir du titulaire du jeton, sauf ceux dont il s'est désisté. */
    #[Route('/moi/services', name: 'api_mes_services')]
    public function mesServices(): JsonResponse
    {
        $affectations = $this->em->createQueryBuilder()
            ->select('a', 'p', 'e', 'l')->from(\App\Entity\Assignment::class, 'a')
            ->join('a.duty', 'p')->join('p.event', 'e')->join('e.venue', 'l')
            ->where('a.person = :personne')->andWhere('a.date >= :aujourdhui')->andWhere('a.status != :refuse')
            ->setParameter('personne', $this->titulaire())
            ->setParameter('aujourdhui', new \DateTimeImmutable($this->horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d')), Types::DATE_IMMUTABLE)
            ->setParameter('refuse', Statut::Refuse)
            ->orderBy('a.date')->addOrderBy('e.rank')->addOrderBy('p.rank')
            ->getQuery()->getResult();

        return self::donnees(array_map(Sortie::affectation(...), $affectations));
    }

    #[Route('/trimestres', name: 'api_trimestres')]
    public function trimestres(): JsonResponse
    {
        return self::donnees(array_map(Sortie::trimestre(...), $this->em->getRepository(\App\Entity\Quarter::class)->findBy([], ['id' => 'DESC'])));
    }

    #[Route('/trimestres/{id}', name: 'api_trimestre', requirements: ['id' => '\d+'])]
    public function trimestre(int $id): JsonResponse
    {
        return self::donnees(Sortie::trimestre($this->trouver(\App\Entity\Quarter::class, $id)));
    }

    /**
     * Les affectations d'un trimestre (le plus récent par défaut), dans le
     * périmètre du jeton. Filtres : poste, depuis, jusqua (AAAA-MM-JJ).
     */
    #[Route('/planning', name: 'api_planning')]
    public function planning(Request $request): JsonResponse
    {
        $idTrimestre = $this->entier($request, 'trimestre');
        $trimestre = null === $idTrimestre
            ? $this->em->getRepository(\App\Entity\Quarter::class)->findOneBy([], ['id' => 'DESC'])
            : $this->trouver(\App\Entity\Quarter::class, $idTrimestre);
        if (null === $trimestre) {
            return self::donnees(['trimestre' => null, 'affectations' => []]);
        }
        $postes = $this->perimetre->postes($this->postes->enOrdre());
        $idPoste = $this->entier($request, 'poste');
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

        return self::donnees([
            'trimestre' => Sortie::trimestre($trimestre),
            'affectations' => array_map(Sortie::affectation(...), $requete->getQuery()->getResult()),
        ]);
    }

    #[Route('/postes', name: 'api_postes')]
    public function postes(): JsonResponse
    {
        return self::donnees(array_map(Sortie::poste(...), $this->perimetre->postes($this->postes->enOrdre())));
    }

    #[Route('/postes/{id}', name: 'api_poste', requirements: ['id' => '\d+'])]
    public function poste(int $id): JsonResponse
    {
        $poste = $this->trouver(\App\Entity\Duty::class, $id);
        if (!$this->perimetre->couvre($poste)) {
            throw $this->createAccessDeniedException();
        }

        return self::donnees(Sortie::poste($poste));
    }

    #[Route('/roles', name: 'api_roles')]
    public function roles(): JsonResponse
    {
        return self::donnees(array_map(Sortie::role(...), $this->em->getRepository(Role::class)->findBy([], ['label' => 'ASC'])));
    }

    #[Route('/evenements', name: 'api_evenements')]
    public function evenements(): JsonResponse
    {
        return self::donnees(array_map(Sortie::evenement(...), $this->em->getRepository(\App\Entity\Event::class)->findBy([], ['rank' => 'ASC'])));
    }

    #[Route('/lieux', name: 'api_lieux')]
    public function lieux(): JsonResponse
    {
        return self::donnees(array_map(Sortie::lieu(...), $this->em->getRepository(\App\Entity\Venue::class)->findBy([], ['rank' => 'ASC'])));
    }

    #[Route('/departements', name: 'api_departements')]
    public function departements(): JsonResponse
    {
        return self::donnees(array_map(Sortie::departement(...), $this->em->getRepository(\App\Entity\Department::class)->findBy([], ['name' => 'ASC'])));
    }

    /**
     * Super admins seulement. Filtres : nom, role ; page (50 par page).
     * Téléphone, e-mail et adresse seulement si demandés : champs=contact,adresse.
     */
    #[Route('/personnes', name: 'api_personnes')]
    public function personnes(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_SUPER_ADMIN');
        $page = $this->entier($request, 'page') ?? 1;
        if ($page < 1) {
            throw new BadRequestHttpException('« page » commence à 1.');
        }
        $resultat = $this->personnes->rechercher((string) $request->query->get('nom', ''), $this->entier($request, 'role'), $page, self::PAR_PAGE);
        $champs = $this->champs($request);

        return new JsonResponse([
            'donnees' => array_map(fn (\App\Entity\Person $p) => Sortie::personne($p, $champs), $resultat['personnes']),
            'pagination' => ['page' => $page, 'par_page' => self::PAR_PAGE, 'total' => $resultat['total'], 'pages' => max(1, (int) ceil($resultat['total'] / self::PAR_PAGE))],
        ]);
    }

    #[Route('/personnes/{id}', name: 'api_personne', requirements: ['id' => '\d+'])]
    public function personne(int $id, Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_SUPER_ADMIN');

        return self::donnees(Sortie::personne($this->trouver(\App\Entity\Person::class, $id), $this->champs($request)));
    }

    private static function donnees(mixed $donnees): JsonResponse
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
    private function trouver(string $classe, int $id): object
    {
        return $this->em->find($classe, $id) ?? throw new NotFoundHttpException('Introuvable.');
    }

    private function titulaire(): \App\Entity\Person
    {
        $utilisateur = $this->getUser();

        return $utilisateur instanceof Responsable ? $this->trouver(\App\Entity\Person::class, $utilisateur->getId()) : throw $this->createAccessDeniedException();
    }

    private function entier(Request $request, string $nom): ?int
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
    private function champs(Request $request): array
    {
        $champs = array_values(array_filter(array_map('trim', explode(',', (string) $request->query->get('champs', '')))));
        if ([] !== $inconnus = array_diff($champs, ['contact', 'adresse'])) {
            throw new BadRequestHttpException(sprintf('Champs inconnus : %s. Possibles : contact, adresse.', implode(', ', $inconnus)));
        }

        return $champs;
    }
}
