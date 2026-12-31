<?php

namespace App\Controller;

use App\Entity\Trimestre;
use App\Langue\Phrases;
use App\Langue\Traduisible;
use App\Planning\Remplissage\Proposition;
use App\Planning\Synchronisation\Synchroniseur;
use App\Repository\AffectationRepository;
use App\Repository\PersonneRepository;
use App\Repository\PosteRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

/** Aperçu modifiable d'un remplissage, puis écriture dans le Google Sheet. */
final class RemplissageController extends AbstractController
{
    #[Route('/remplissage/{id}', name: 'remplissage', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function remplir(Trimestre $trimestre, Request $request, Proposition $proposition, Synchroniseur $synchroniseur, PosteRepository $postes, PersonneRepository $personnes, AffectationRepository $affectations, ClockInterface $horloge, \App\Security\Perimetre $perimetre): Response
    {
        $aujourdhui = $horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'));
        // Un responsable de département ne propose et n'écrit que ses postes.
        $listePostes = $perimetre->postes($postes->enOrdre());
        $listePersonnes = $personnes->findBy([], ['nom' => 'ASC']);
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
            foreach ($proposition->placesLibres($trimestre, $aujourdhui) as $date => $parPoste) {
                foreach ($listePostes as $poste) {
                    for ($i = 0; $i < ($parPoste[$poste->getId()] ?? 0); ++$i) {
                        $personne = $parId[(int) ($saisie[$date][$poste->getId()][$i] ?? 0)] ?? null;
                        $personne = $personne?->peutTenir($poste) ? $personne : null;
                        $choix[$date][$poste->getId()][] = $personne;
                        if (null !== $personne) {
                            $aEcrire[$date][$poste->getId()][] = $personne;
                        }
                    }
                }
            }
            try {
                $resultat = $synchroniseur->remplir($trimestre, $aEcrire);
                $this->addFlash($resultat['ecrites'] > 0 ? 'succes' : 'erreur', new Phrases(
                    $trimestre->estRelie() ? t('%n% place(s) remplie(s) dans le Google Sheet.', ['%n%' => $resultat['ecrites']]) : t('%n% place(s) remplie(s) dans le planning.', ['%n%' => $resultat['ecrites']]),
                    $resultat['ignorees'] > 0 ? t('%n% laissée(s) de côté : la case a été remplie entre-temps, contient un autre texte, ou n’existe pas dans le Sheet.', ['%n%' => $resultat['ignorees']]) : null,
                ));

                return $this->redirectToRoute('accueil', ['trimestre' => $trimestre->getId()]);
            } catch (\Throwable $e) {
                // On garde les choix à l'écran.
                $erreur = t('Le Google Sheet n’a pas pu être rempli : %erreur%', ['%erreur%' => Traduisible::de($e)]);
            }
        } else {
            $choix = $proposition->proposer($trimestre, $aujourdhui);
        }
        $ids = array_map(static fn ($p) => $p->getId(), $listePostes);
        foreach ($choix as $date => $parPoste) {
            $choix[$date] = array_intersect_key($parPoste, array_flip($ids));
            if ([] === $choix[$date]) {
                unset($choix[$date]);
            }
        }

        $dejaPlaces = $total = [];
        foreach ($affectations->findBy(['trimestre' => $trimestre], ['position' => 'ASC']) as $a) {
            $dejaPlaces[$a->getDate()->format('Y-m-d')][$a->getPoste()->getId()][] = $a->getPersonne()?->getNom() ?? $a->getNomDansLeSheet();
            if (null !== $a->getPersonne()) {
                $total[$a->getPersonne()->getNom()] = ($total[$a->getPersonne()->getNom()] ?? 0) + 1;
            }
        }
        $manque = 0;
        foreach ($choix as $parPoste) {
            foreach (array_merge(...array_values($parPoste)) as $personne) {
                if (null === $personne) {
                    ++$manque;
                } else {
                    $total[$personne->getNom()] = ($total[$personne->getNom()] ?? 0) + 1;
                }
            }
        }
        arsort($total);
        $dates = [];
        foreach (array_keys($choix) as $date) {
            $dates[$date] = Synchroniseur::dateLisible($date, $request->getLocale());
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
