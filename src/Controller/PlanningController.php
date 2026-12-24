<?php

namespace App\Controller;

use App\Entity\Alerte;
use App\Entity\Trimestre;
use App\Planning\Role;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Trimestre\GenerateurTrimestre;
use App\Repository\AffectationRepository;
use App\Repository\AlerteRepository;
use App\Repository\TrimestreRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class PlanningController extends AbstractController
{
    #[Route('/', name: 'accueil', methods: ['GET'])]
    public function accueil(Request $request, TrimestreRepository $trimestres, AffectationRepository $affectations, AlerteRepository $alertes, GenerateurTrimestre $generateur): Response
    {
        $trimestre = $request->query->has('trimestre')
            ? $trimestres->find($request->query->getInt('trimestre'))
            : $trimestres->findOneBy([], ['id' => 'DESC']);

        $lignes = [];
        if (null !== $trimestre) {
            $places = [];
            foreach ($affectations->findBy(['trimestre' => $trimestre]) as $a) {
                $places[$a->getDate()->format('Y-m-d')][$a->getRole()->value][$a->getPosition()] = $a;
            }
            foreach ($trimestre->getSamedis() as $date) {
                $cellules = [];
                foreach (Role::cases() as $role) {
                    for ($p = 0; $p < $role->places(); ++$p) {
                        $cellules[] = $places[$date][$role->value][$p] ?? null;
                    }
                }
                $lignes[] = [
                    'date' => Synchroniseur::dateLisible($date),
                    'programmes' => $trimestre->getProgrammes()[$date] ?? [],
                    'cellules' => $cellules,
                ];
            }
        }

        return $this->render('planning/accueil.html.twig', [
            'trimestre' => $trimestre,
            'roles' => Role::cases(),
            'suivant' => null === $trimestre ? null : $generateur->periodeSuivante($trimestre),
            'suivant_existe' => null === $trimestre ? null : $generateur->dejaGenere($trimestre),
            'lignes' => $lignes,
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
