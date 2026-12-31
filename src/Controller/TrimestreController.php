<?php

namespace App\Controller;

use App\Entity\Quarter;
use App\Google\AutorisationGoogle;
use App\Langue\Phrases;
use App\Langue\Traduisible;
use App\Planning\Cycle\CycleTrimestre;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Planning\Synchronisation\Rapport;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Trimestre\GenerateurTrimestre;
use App\Repository\QuarterRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

final class TrimestreController extends AbstractController
{
    public function __construct(
        private readonly \App\Repository\QuarterRepository $trimestres,
        private readonly Synchroniseur $synchroniseur,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('/trimestres', name: 'trimestres', methods: ['GET'])]
    public function liste(AutorisationGoogle $google, #[Autowire('%env(bool:GERM_OUTILS_DEV)%')] bool $outilsDev, GenerateurTrimestre $generateur, CycleTrimestre $cycle): Response
    {
        $periodeDuCycle = PeriodeTrimestre::prochainApres($cycle->aujourdhui());
        $prochain = $generateur->prochainePeriode();
        // Le trimestre juste avant, s'il est relié : le nouveau Sheet peut reprendre sa mise en page et ses responsables.
        $precedent = $generateur->trimestreDe($prochain->precedent());

        return $this->render('trimestres/liste.html.twig', [
            'outils_dev' => $outilsDev,
            'trimestres' => $this->trimestres->findBy([], ['id' => 'DESC']),
            'prochain' => $prochain,
            'modele' => null !== $precedent && $precedent->isLinked() ? $precedent : null,
            'google_configure' => $google->estConfiguree(),
            'google_connecte' => $google->estConnectee(),
            'selecteur_pret' => $google->selecteurPret(),
            'cycle' => [
                'periode' => $periodeDuCycle,
                'actif' => $cycle->estActif(),
                'etapes' => $cycle->calendrier($periodeDuCycle),
                'rattrapage' => CycleTrimestre::RATTRAPAGE_JOURS,
            ],
        ]);
    }

    #[Route('/trimestres', name: 'trimestre_ajouter', methods: ['POST'])]
    public function ajouter(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('trimestre', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $libelle = trim((string) $request->request->get('libelle'));
        $id = \App\Entity\Quarter::idFromUrl((string) $request->request->get('adresse'));
        if ('' === $libelle || null === $id) {
            $this->addFlash('erreur', 'Enter a name and choose the Google Sheet in Google Drive.');

            return $this->redirectToRoute('trimestres');
        }
        if (null !== $this->trimestres->findOneBy(['spreadsheetId' => $id])) {
            $this->addFlash('erreur', 'This Google Sheet is already linked to a quarter.');

            return $this->redirectToRoute('trimestres');
        }

        $trimestre = new \App\Entity\Quarter($libelle, $id);
        $this->em->persist($trimestre);
        $this->em->flush();
        try {
            $this->addFlash('succes', self::resume($this->synchroniseur->tirer($trimestre)));
        } catch (\DomainException $e) {
            // Ses dates sont déjà celles d'un autre trimestre : il n'est pas gardé.
            $this->em->clear();
            $this->em->remove($this->trimestres->find($trimestre->getId()));
            $this->em->flush();
            $this->addFlash('erreur', t('This Google Sheet is not linked: %erreur%', ['%erreur%' => Traduisible::de($e)]));

            return $this->redirectToRoute('trimestres');
        } catch (\Throwable $e) {
            $this->addFlash('erreur', t('Reading the Google Sheet failed: %erreur%', ['%erreur%' => Traduisible::de($e)]));
        }

        return $this->redirectToRoute('accueil', ['trimestre' => $trimestre->getId()]);
    }

    #[Route('/trimestres/vierge', name: 'trimestre_vierge', methods: ['POST'])]
    public function creerVierge(Request $request, GenerateurTrimestre $generateur): Response
    {
        if (!$this->isCsrfTokenValid('vierge', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $periode = $generateur->prochainePeriode();
        // Un double envoi du formulaire ne doit pas créer aussi le trimestre d'après.
        if ($periode->code() !== $request->request->get('periode')) {
            $this->addFlash('erreur', 'This quarter already has a Google Sheet, or the page was out of date. Check the list before trying again.');

            return $this->redirectToRoute('trimestres');
        }
        try {
            $nouveau = $generateur->genererVierge($periode);
        } catch (\Throwable $e) {
            $this->addFlash('erreur', t('The blank Google Sheet could not be created: %erreur%', ['%erreur%' => Traduisible::de($e)]));

            return $this->redirectToRoute('trimestres');
        }

        return $this->annoncerLeNouveau($nouveau);
    }

    #[Route('/trimestres/cycle/automatisme', name: 'cycle_automatisme', methods: ['POST'])]
    public function automatisme(Request $request, CycleTrimestre $cycle): Response
    {
        if (!$this->isCsrfTokenValid('cycle', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $actif = '1' === $request->request->get('actif');
        $cycle->activer($actif);
        $this->addFlash('succes', $actif
            ? 'Automation on: the hourly task will run the steps on their date.'
            : 'Automation suspended: the steps now only run by hand.');

        return $this->redirect($this->generateUrl('trimestres').'#cycle');
    }

    #[Route('/trimestres/cycle/{periode}/{etape}', name: 'cycle_lancer', methods: ['POST'], requirements: ['periode' => '\\d{4}-T[1-4]', 'etape' => '[a-z]+'])]
    public function lancerEtape(string $periode, string $etape, Request $request, CycleTrimestre $cycle): Response
    {
        if (!$this->isCsrfTokenValid('cycle', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        [$annee, $numero] = explode('-T', $periode);
        try {
            $this->addFlash('succes', $cycle->lancer($etape, new PeriodeTrimestre((int) $annee, (int) $numero)));
        } catch (\Throwable $e) {
            $this->addFlash('erreur', t('The step did not succeed: %erreur%', ['%erreur%' => Traduisible::de($e)]));
        }

        return $this->redirect($this->generateUrl('trimestres').'#cycle');
    }

    #[Route('/trimestres/{id}/delier', name: 'trimestre_delier', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delier(\App\Entity\Quarter $trimestre, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('delier_'.$trimestre->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if ($trimestre->isLinked()) {
            $trimestre->unlink();
            // Les copies des cellules ne servaient qu'à comparer avec le Sheet.
            $this->em->createQuery('DELETE FROM App\Entity\SyncedCell c WHERE c.quarter = :t')->setParameter('t', $trimestre)->execute();
            $this->em->flush();
            $this->addFlash('succes', t('%trimestre% is unlinked from its Google Sheet: the schedule stays in germ, and nothing more is read from or written to the file, which is not deleted.', ['%trimestre%' => $trimestre->getLabel()]));
        }

        return $this->redirectToRoute('accueil', ['trimestre' => $trimestre->getId()]);
    }

    /**
     * Un trimestre délié reprend ses dates dans un autre Google Sheet : le fichier
     * est lu entièrement et devient la source du planning.
     */
    #[Route('/trimestres/{id}/relier', name: 'trimestre_relier', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function relier(\App\Entity\Quarter $trimestre, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('relier_'.$trimestre->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $id = \App\Entity\Quarter::idFromUrl((string) $request->request->get('adresse'));
        $retour = $this->redirectToRoute('accueil', ['trimestre' => $trimestre->getId()]);
        if ($trimestre->isLinked() || null === $id) {
            $this->addFlash('erreur', $trimestre->isLinked() ? 'This quarter is already linked: unlink it first.' : 'Choose the Google Sheet in Google Drive.');

            return $retour;
        }
        if (null !== $this->trimestres->findOneBy(['spreadsheetId' => $id])) {
            $this->addFlash('erreur', 'This Google Sheet is already linked to a quarter.');

            return $retour;
        }

        $trimestre->link($id);
        $this->em->flush();
        try {
            $rapport = $this->synchroniseur->tirer($trimestre);
        } catch (\Throwable $e) {
            // Rien n'a été repris du fichier : le trimestre reste délié.
            $this->em->clear();
            $this->trimestres->find($trimestre->getId())->unlink();
            $this->em->flush();
            $this->addFlash('erreur', $e instanceof \DomainException ? t('This Google Sheet is not linked: %erreur%', ['%erreur%' => Traduisible::de($e)]) : t('This Google Sheet is not linked: reading it failed, %erreur%', ['%erreur%' => Traduisible::de($e)]));

            return $retour;
        }
        // Les places de samedis que le nouveau fichier n'a pas disparaissent : pas de rappel pour elles.
        $samedis = $trimestre->getSaturdays();
        foreach ($this->em->getRepository(\App\Entity\Assignment::class)->findBy(['quarter' => $trimestre]) as $place) {
            if (!\in_array($place->getDuty()->saturdayOf($place->getDate()->format('Y-m-d')), $samedis, true)) {
                $this->em->remove($place);
            }
        }
        $this->em->flush();
        $this->addFlash('succes', new Phrases(t('%trimestre% is linked to the new Google Sheet.', ['%trimestre%' => $trimestre->getLabel()]), self::resume($rapport)));

        return $retour;
    }

    #[Route('/trimestres/{id}/synchroniser', name: 'trimestre_synchroniser', methods: ['POST'])]
    public function synchroniser(\App\Entity\Quarter $trimestre, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('synchroniser', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        return $this->synchroniserEtRevenir($trimestre);
    }

    #[Route('/trimestres/{id}/suivant', name: 'trimestre_suivant', methods: ['POST'])]
    public function genererLeSuivant(\App\Entity\Quarter $trimestre, Request $request, GenerateurTrimestre $generateur): Response
    {
        if (!$this->isCsrfTokenValid('suivant', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        try {
            $nouveau = $generateur->generer($trimestre);
        } catch (\Throwable $e) {
            $this->addFlash('erreur', t('The next quarter’s Google Sheet could not be prepared: %erreur%', ['%erreur%' => Traduisible::de($e)]));

            return $this->redirectToRoute('accueil', ['trimestre' => $trimestre->getId()]);
        }

        return $this->annoncerLeNouveau($nouveau);
    }

    private function annoncerLeNouveau(\App\Entity\Quarter $nouveau): Response
    {
        $this->addFlash('succes', t(
            'The Google Sheet “%trimestre%” is ready, at the root of your Google Drive. File it with the others and share it with the coordinators.',
            ['%trimestre%' => $nouveau->getLabel()],
        ));

        return $this->redirectToRoute('accueil', ['trimestre' => $nouveau->getId()]);
    }

    private function synchroniserEtRevenir(\App\Entity\Quarter $trimestre): Response
    {
        try {
            $this->addFlash('succes', self::resume($this->synchroniseur->tirer($trimestre)));
        } catch (\Throwable $e) {
            $this->addFlash('erreur', t('Reading the Google Sheet failed: %erreur%', ['%erreur%' => Traduisible::de($e)]));
        }

        return $this->redirectToRoute('accueil', ['trimestre' => $trimestre->getId()]);
    }

    public static function resume(Rapport $rapport): Phrases
    {
        return new Phrases(
            match (true) {
                $rapport->premiereSynchro => 'Schedule imported from the Google Sheet.',
                [] === $rapport->changements => 'Synchronised: no change in the Google Sheet.',
                default => t('Synchronised: %n% change(s) taken from the Google Sheet.', ['%n%' => \count($rapport->changements)]),
            },
            [] === $rapport->alertes ? null : t('%n% point(s) to check.', ['%n%' => \count($rapport->alertes)]),
        );
    }
}
