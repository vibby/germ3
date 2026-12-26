<?php

namespace App\Controller;

use App\Entity\Alerte;
use App\Entity\Trimestre;
use App\Planning\Remplissage\Proposition;
use App\Planning\Synchronisation\NomsInconnus;
use App\Planning\Synchronisation\RolesManquants;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Trimestre\GenerateurTrimestre;
use App\Repository\AffectationRepository;
use App\Repository\AlerteRepository;
use App\Repository\PersonneRepository;
use App\Repository\RoleRepository;
use App\Repository\TrimestreRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class PlanningController extends AbstractController
{
    #[Route('/planning', name: 'accueil', methods: ['GET'])]
    public function accueil(Request $request, TrimestreRepository $trimestres, AffectationRepository $affectations, AlerteRepository $alertes, RoleRepository $roles, GenerateurTrimestre $generateur, ClockInterface $horloge, NomsInconnus $inconnus, RolesManquants $manquants, Proposition $proposition, PersonneRepository $personnes): Response
    {
        $trimestre = $request->query->has('trimestre')
            ? $trimestres->find($request->query->getInt('trimestre'))
            : $trimestres->findOneBy([], ['id' => 'DESC']);

        $aujourdhui = $horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'));
        $lignes = [];
        $listeRoles = [];
        if (null !== $trimestre) {
            $places = [];
            $listeRoles = $roles->enOrdre();
            foreach ($affectations->findBy(['trimestre' => $trimestre]) as $a) {
                $places[$a->getDate()->format('Y-m-d')][$a->getRole()->getCle()][$a->getPosition()] = $a;
            }
            foreach ($trimestre->getSamedis() as $date) {
                $cellules = [];
                foreach ($listeRoles as $role) {
                    for ($p = 0; $p < $role->getPlaces(); ++$p) {
                        $cellules[] = $places[$date][$role->getCle()][$p] ?? null;
                    }
                }
                $lignes[] = [
                    'date' => Synchroniseur::dateLisible($date),
                    'jour' => $date,
                    'a_venir' => $date >= $aujourdhui->format('Y-m-d'),
                    'cellules' => $cellules,
                ];
            }
        }

        $suivant = null === $trimestre ? null : $generateur->periodeSuivante($trimestre);

        return $this->render('planning/accueil.html.twig', [
            'trimestre' => $trimestre,
            'roles' => $listeRoles,
            'suivant' => $suivant,
            'suivant_proche' => $suivant?->estProche($aujourdhui) ?? false,
            'suivant_existe' => null === $trimestre ? null : $generateur->dejaGenere($trimestre),
            'lignes' => $lignes,
            'inconnus' => null === $trimestre ? [] : $inconnus->du($trimestre),
            'manquants' => null === $trimestre ? [] : $manquants->du($trimestre),
            'a_remplir' => null !== $trimestre && [] !== $proposition->placesLibres($trimestre, $aujourdhui),
            'personnes' => $personnes->findBy([], ['nom' => 'ASC']),
            'alertes' => null === $trimestre ? [] : $alertes->findBy(['trimestre' => $trimestre, 'traiteeLe' => null], ['id' => 'DESC']),
        ]);
    }

    #[Route('/alertes/{id}/traiter', name: 'alerte_traiter', methods: ['POST'])]
    public function traiterAlerte(Alerte $alerte, Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('alerte', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $alerte->traiter();
        $em->flush();

        return $this->redirectToRoute('accueil', ['trimestre' => $alerte->getTrimestre()?->getId()]);
    }
}
