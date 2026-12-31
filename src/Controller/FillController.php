<?php

namespace App\Controller;

use App\Entity\Quarter;
use App\Language\Phrases;
use App\Language\Translatable;
use App\Planning\Filling\Proposal;
use App\Planning\Sync\Synchronizer;
use App\Repository\AssignmentRepository;
use App\Repository\PersonRepository;
use App\Repository\DutyRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

/** Aperçu modifiable d'un remplissage, puis écriture dans le Google Sheet. */
final class FillController extends AbstractController
{
    #[Route(['fr' => '/remplissage/{id}', 'en' => '/en/fill/{id}', 'de' => '/de/ausfuellen/{id}', 'es' => '/es/rellenar/{id}', 'pt' => '/pt/preencher/{id}'], name: 'fill', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function fill(\App\Entity\Quarter $trimestre, Request $request, Proposal $proposition, Synchronizer $synchroniseur, \App\Repository\DutyRepository $postes, \App\Repository\PersonRepository $personnes, \App\Repository\AssignmentRepository $affectations, ClockInterface $horloge, \App\Security\Scope $perimetre): Response
    {
        $aujourdhui = $horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'));
        // Un responsable de département ne propose et n'écrit que ses postes.
        $listePostes = $perimetre->duties($postes->enOrdre());
        $listePersonnes = $personnes->findBy([], ['name' => 'ASC']);
        $erreur = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('remplissage', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $parId = [];
            foreach ($listePersonnes as $p) {
                $parId[$p->getId()] = $p;
            }
            $saisie = $request->request->all('choix');
            $choix = $aEcrire = [];
            foreach ($proposition->freeSlots($trimestre, $aujourdhui) as $date => $parPoste) {
                foreach ($listePostes as $poste) {
                    for ($i = 0; $i < ($parPoste[$poste->getId()] ?? 0); ++$i) {
                        $personne = $parId[(int) ($saisie[$date][$poste->getId()][$i] ?? 0)] ?? null;
                        $personne = $personne?->canHold($poste) ? $personne : null;
                        $choix[$date][$poste->getId()][] = $personne;
                        if (null !== $personne) {
                            $aEcrire[$date][$poste->getId()][] = $personne;
                        }
                    }
                }
            }
            try {
                $resultat = $synchroniseur->fill($trimestre, $aEcrire);
                $this->addFlash($resultat['ecrites'] > 0 ? 'succes' : 'erreur', new Phrases(
                    $trimestre->isLinked() ? t('%n% place(s) filled in the Google Sheet.', ['%n%' => $resultat['ecrites']]) : t('%n% place(s) filled in the schedule.', ['%n%' => $resultat['ecrites']]),
                    $resultat['ignorees'] > 0 ? t('%n% left aside: the cell was filled in the meantime, contains other text, or does not exist in the Sheet.', ['%n%' => $resultat['ignorees']]) : null,
                ));

                return $this->redirectToRoute('schedule', ['trimestre' => $trimestre->getId()]);
            } catch (\Throwable $e) {
                // On garde les choix à l'écran.
                $erreur = t('The Google Sheet could not be filled: %erreur%', ['%erreur%' => Translatable::of($e)]);
            }
        } else {
            $choix = $proposition->propose($trimestre, $aujourdhui);
        }
        $ids = array_map(static fn ($p) => $p->getId(), $listePostes);
        foreach ($choix as $date => $parPoste) {
            $choix[$date] = array_intersect_key($parPoste, array_flip($ids));
            if ([] === $choix[$date]) {
                unset($choix[$date]);
            }
        }

        $dejaPlaces = $total = [];
        foreach ($affectations->findBy(['quarter' => $trimestre], ['position' => 'ASC']) as $a) {
            $dejaPlaces[$a->getDate()->format('Y-m-d')][$a->getDuty()->getId()][] = $a->getPerson()?->getName() ?? $a->getNameInSheet();
            if (null !== $a->getPerson()) {
                $total[$a->getPerson()->getName()] = ($total[$a->getPerson()->getName()] ?? 0) + 1;
            }
        }
        $manque = 0;
        foreach ($choix as $parPoste) {
            foreach (array_merge(...array_values($parPoste)) as $personne) {
                if (null === $personne) {
                    ++$manque;
                } else {
                    $total[$personne->getName()] = ($total[$personne->getName()] ?? 0) + 1;
                }
            }
        }
        arsort($total);
        $dates = [];
        foreach (array_keys($choix) as $date) {
            $dates[$date] = Synchronizer::readableDate($date, $request->getLocale());
        }

        return $this->render('remplissage/apercu.html.twig', [
            'trimestre' => $trimestre,
            'postes' => $listePostes,
            'personnes' => $listePersonnes,
            'choix' => $choix,
            'dates' => $dates,
            'deja' => $dejaPlaces,
            'total' => $total,
            'manque' => $manque,
            'erreur' => $erreur,
        ], new Response(status: null === $erreur ? 200 : 502));
    }
}
