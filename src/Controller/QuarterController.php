<?php

namespace App\Controller;

use App\Entity\Quarter;
use App\Google\GoogleAuthorization;
use App\Language\Phrases;
use App\Language\Translatable;
use App\Planning\Cycle\QuarterCycle;
use App\Planning\Quarter\QuarterPeriod;
use App\Planning\Sync\Report;
use App\Planning\Sync\Synchronizer;
use App\Planning\Quarter\QuarterGenerator;
use App\Repository\QuarterRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

final class QuarterController extends AbstractController
{
    public function __construct(
        private readonly \App\Repository\QuarterRepository $trimestres,
        private readonly Synchronizer $synchroniseur,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route(['fr' => '/trimestres', 'en' => '/en/quarters', 'de' => '/de/quartale', 'es' => '/es/trimestres', 'pt' => '/pt/trimestres'], name: 'quarters', methods: ['GET'])]
    public function list(GoogleAuthorization $google, #[Autowire('%env(bool:GERM_OUTILS_DEV)%')] bool $outilsDev, QuarterGenerator $generateur, QuarterCycle $cycle): Response
    {
        $periodeDuCycle = QuarterPeriod::nextAfter($cycle->today());
        $prochain = $generateur->upcomingPeriod();
        // Le trimestre juste avant, s'il est relié : le nouveau Sheet peut reprendre sa mise en page et ses responsables.
        $precedent = $generateur->quarterOf($prochain->previous());

        return $this->render('trimestres/liste.html.twig', [
            'outils_dev' => $outilsDev,
            'trimestres' => $this->trimestres->findBy([], ['id' => 'DESC']),
            'prochain' => $prochain,
            'modele' => null !== $precedent && $precedent->isLinked() ? $precedent : null,
            'google_configure' => $google->isConfigured(),
            'google_connecte' => $google->isConnected(),
            'selecteur_pret' => $google->pickerReady(),
            'cycle' => [
                'periode' => $periodeDuCycle,
                'actif' => $cycle->isActive(),
                'etapes' => $cycle->schedule($periodeDuCycle),
                'rattrapage' => QuarterCycle::CATCH_UP_DAYS,
            ],
        ]);
    }

    #[Route(['fr' => '/trimestres', 'en' => '/en/quarters', 'de' => '/de/quartale', 'es' => '/es/trimestres', 'pt' => '/pt/trimestres'], name: 'quarter_add', methods: ['POST'])]
    public function add(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('trimestre', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $libelle = trim((string) $request->request->get('libelle'));
        $id = \App\Entity\Quarter::idFromUrl((string) $request->request->get('adresse'));
        if ('' === $libelle || null === $id) {
            $this->addFlash('erreur', 'Enter a name and choose the Google Sheet in Google Drive.');

            return $this->redirectToRoute('quarters');
        }
        if (null !== $this->trimestres->findOneBy(['spreadsheetId' => $id])) {
            $this->addFlash('erreur', 'This Google Sheet is already linked to a quarter.');

            return $this->redirectToRoute('quarters');
        }

        $trimestre = new \App\Entity\Quarter($libelle, $id);
        $this->em->persist($trimestre);
        $this->em->flush();
        try {
            $this->addFlash('succes', self::summary($this->synchroniseur->pull($trimestre)));
        } catch (\DomainException $e) {
            // Ses dates sont déjà celles d'un autre trimestre : il n'est pas gardé.
            $this->em->clear();
            $this->em->remove($this->trimestres->find($trimestre->getId()));
            $this->em->flush();
            $this->addFlash('erreur', t('This Google Sheet is not linked: %erreur%', ['%erreur%' => Translatable::of($e)]));

            return $this->redirectToRoute('quarters');
        } catch (\Throwable $e) {
            $this->addFlash('erreur', t('Reading the Google Sheet failed: %erreur%', ['%erreur%' => Translatable::of($e)]));
        }

        return $this->redirectToRoute('schedule', ['trimestre' => $trimestre->getId()]);
    }

    #[Route(['fr' => '/trimestres/vierge', 'en' => '/en/quarters/blank', 'de' => '/de/quartale/leer', 'es' => '/es/trimestres/en-blanco', 'pt' => '/pt/trimestres/em-branco'], name: 'quarter_blank', methods: ['POST'])]
    public function createBlank(Request $request, QuarterGenerator $generateur): Response
    {
        if (!$this->isCsrfTokenValid('vierge', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $periode = $generateur->upcomingPeriod();
        // Un double envoi du formulaire ne doit pas créer aussi le trimestre d'après.
        if ($periode->code() !== $request->request->get('periode')) {
            $this->addFlash('erreur', 'This quarter already has a Google Sheet, or the page was out of date. Check the list before trying again.');

            return $this->redirectToRoute('quarters');
        }
        try {
            $nouveau = $generateur->generateBlank($periode);
        } catch (\Throwable $e) {
            $this->addFlash('erreur', t('The blank Google Sheet could not be created: %erreur%', ['%erreur%' => Translatable::of($e)]));

            return $this->redirectToRoute('quarters');
        }

        return $this->announceNew($nouveau);
    }

    #[Route(['fr' => '/trimestres/cycle/automatisme', 'en' => '/en/quarters/cycle/automation', 'de' => '/de/quartale/zyklus/automatik', 'es' => '/es/trimestres/ciclo/automatizacion', 'pt' => '/pt/trimestres/ciclo/automacao'], name: 'cycle_automation', methods: ['POST'])]
    public function automation(Request $request, QuarterCycle $cycle): Response
    {
        if (!$this->isCsrfTokenValid('cycle', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $actif = '1' === $request->request->get('actif');
        $cycle->activate($actif);
        $this->addFlash('succes', $actif
            ? 'Automation on: the hourly task will run the steps on their date.'
            : 'Automation suspended: the steps now only run by hand.');

        return $this->redirect($this->generateUrl('quarters').'#cycle');
    }

    #[Route(['fr' => '/trimestres/cycle/{periode}/{etape}', 'en' => '/en/quarters/cycle/{periode}/{etape}', 'de' => '/de/quartale/zyklus/{periode}/{etape}', 'es' => '/es/trimestres/ciclo/{periode}/{etape}', 'pt' => '/pt/trimestres/ciclo/{periode}/{etape}'], name: 'cycle_launch', methods: ['POST'], requirements: ['periode' => '\\d{4}-T[1-4]', 'etape' => '[a-z]+'])]
    public function launchStep(string $periode, string $etape, Request $request, QuarterCycle $cycle): Response
    {
        if (!$this->isCsrfTokenValid('cycle', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        [$annee, $numero] = explode('-T', $periode);
        try {
            $this->addFlash('succes', $cycle->launch($etape, new QuarterPeriod((int) $annee, (int) $numero)));
        } catch (\Throwable $e) {
            $this->addFlash('erreur', t('The step did not succeed: %erreur%', ['%erreur%' => Translatable::of($e)]));
        }

        return $this->redirect($this->generateUrl('quarters').'#cycle');
    }

    #[Route(['fr' => '/trimestres/{id}/delier', 'en' => '/en/quarters/{id}/unlink', 'de' => '/de/quartale/{id}/trennen', 'es' => '/es/trimestres/{id}/desvincular', 'pt' => '/pt/trimestres/{id}/desvincular'], name: 'quarter_unlink', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function unlink(\App\Entity\Quarter $trimestre, Request $request): Response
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

        return $this->redirectToRoute('schedule', ['trimestre' => $trimestre->getId()]);
    }

    /**
     * Un trimestre délié reprend ses dates dans un autre Google Sheet : le fichier
     * est lu entièrement et devient la source du planning.
     */
    #[Route(['fr' => '/trimestres/{id}/relier', 'en' => '/en/quarters/{id}/link', 'de' => '/de/quartale/{id}/verbinden', 'es' => '/es/trimestres/{id}/vincular', 'pt' => '/pt/trimestres/{id}/vincular'], name: 'quarter_link', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function link(\App\Entity\Quarter $trimestre, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('relier_'.$trimestre->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $id = \App\Entity\Quarter::idFromUrl((string) $request->request->get('adresse'));
        $retour = $this->redirectToRoute('schedule', ['trimestre' => $trimestre->getId()]);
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
            $rapport = $this->synchroniseur->pull($trimestre);
        } catch (\Throwable $e) {
            // Rien n'a été repris du fichier : le trimestre reste délié.
            $this->em->clear();
            $this->trimestres->find($trimestre->getId())->unlink();
            $this->em->flush();
            $this->addFlash('erreur', $e instanceof \DomainException ? t('This Google Sheet is not linked: %erreur%', ['%erreur%' => Translatable::of($e)]) : t('This Google Sheet is not linked: reading it failed, %erreur%', ['%erreur%' => Translatable::of($e)]));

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
        $this->addFlash('succes', new Phrases(t('%trimestre% is linked to the new Google Sheet.', ['%trimestre%' => $trimestre->getLabel()]), self::summary($rapport)));

        return $retour;
    }

    #[Route(['fr' => '/trimestres/{id}/synchroniser', 'en' => '/en/quarters/{id}/sync', 'de' => '/de/quartale/{id}/synchronisieren', 'es' => '/es/trimestres/{id}/sincronizar', 'pt' => '/pt/trimestres/{id}/sincronizar'], name: 'quarter_sync', methods: ['POST'])]
    public function sync(\App\Entity\Quarter $trimestre, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('synchroniser', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        return $this->syncAndReturn($trimestre);
    }

    #[Route(['fr' => '/trimestres/{id}/suivant', 'en' => '/en/quarters/{id}/next', 'de' => '/de/quartale/{id}/naechstes', 'es' => '/es/trimestres/{id}/siguiente', 'pt' => '/pt/trimestres/{id}/seguinte'], name: 'quarter_next', methods: ['POST'])]
    public function generateNext(\App\Entity\Quarter $trimestre, Request $request, QuarterGenerator $generateur): Response
    {
        if (!$this->isCsrfTokenValid('suivant', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        try {
            $nouveau = $generateur->generate($trimestre);
        } catch (\Throwable $e) {
            $this->addFlash('erreur', t('The next quarter’s Google Sheet could not be prepared: %erreur%', ['%erreur%' => Translatable::of($e)]));

            return $this->redirectToRoute('schedule', ['trimestre' => $trimestre->getId()]);
        }

        return $this->announceNew($nouveau);
    }

    private function announceNew(\App\Entity\Quarter $nouveau): Response
    {
        $this->addFlash('succes', t(
            'The Google Sheet “%trimestre%” is ready, at the root of your Google Drive. File it with the others and share it with the coordinators.',
            ['%trimestre%' => $nouveau->getLabel()],
        ));

        return $this->redirectToRoute('schedule', ['trimestre' => $nouveau->getId()]);
    }

    private function syncAndReturn(\App\Entity\Quarter $trimestre): Response
    {
        try {
            $this->addFlash('succes', self::summary($this->synchroniseur->pull($trimestre)));
        } catch (\Throwable $e) {
            $this->addFlash('erreur', t('Reading the Google Sheet failed: %erreur%', ['%erreur%' => Translatable::of($e)]));
        }

        return $this->redirectToRoute('schedule', ['trimestre' => $trimestre->getId()]);
    }

    public static function summary(Report $rapport): Phrases
    {
        return new Phrases(
            match (true) {
                $rapport->firstSync => 'Schedule imported from the Google Sheet.',
                [] === $rapport->changes => 'Synchronised: no change in the Google Sheet.',
                default => t('Synchronised: %n% change(s) taken from the Google Sheet.', ['%n%' => \count($rapport->changes)]),
            },
            [] === $rapport->alerts ? null : t('%n% point(s) to check.', ['%n%' => \count($rapport->alerts)]),
        );
    }
}
