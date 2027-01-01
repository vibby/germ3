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
        private readonly \App\Repository\QuarterRepository $quarters,
        private readonly Synchronizer $synchronizer,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route(['fr' => '/trimestres', 'en' => '/en/quarters', 'de' => '/de/quartale', 'es' => '/es/trimestres', 'pt' => '/pt/trimestres'], name: 'quarters', methods: ['GET'])]
    public function list(GoogleAuthorization $google, #[Autowire('%env(bool:GERM_OUTILS_DEV)%')] bool $devTools, QuarterGenerator $generator, QuarterCycle $cycle): Response
    {
        $cyclePeriod = QuarterPeriod::nextAfter($cycle->today());
        $next = $generator->upcomingPeriod();
        // Le trimestre juste avant, s'il est relié : le nouveau Sheet peut reprendre sa mise en page et ses responsables.
        $previous = $generator->quarterOf($next->previous());

        return $this->render('quarters/list.html.twig', [
            'outils_dev' => $devTools,
            'trimestres' => $this->quarters->findBy([], ['id' => 'DESC']),
            'prochain' => $next,
            'modele' => null !== $previous && $previous->isLinked() ? $previous : null,
            'google_configure' => $google->isConfigured(),
            'google_connecte' => $google->isConnected(),
            'selecteur_pret' => $google->pickerReady(),
            'cycle' => [
                'periode' => $cyclePeriod,
                'actif' => $cycle->isActive(),
                'etapes' => $cycle->schedule($cyclePeriod),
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
        $label = trim((string) $request->request->get('libelle'));
        $id = \App\Entity\Quarter::idFromUrl((string) $request->request->get('adresse'));
        if ('' === $label || null === $id) {
            $this->addFlash('error', 'Enter a name and choose the Google Sheet in Google Drive.');

            return $this->redirectToRoute('quarters');
        }
        if (null !== $this->quarters->findOneBy(['spreadsheetId' => $id])) {
            $this->addFlash('error', 'This Google Sheet is already linked to a quarter.');

            return $this->redirectToRoute('quarters');
        }

        $quarter = new \App\Entity\Quarter($label, $id);
        $this->em->persist($quarter);
        $this->em->flush();
        try {
            $this->addFlash('success', self::summary($this->synchronizer->pull($quarter)));
        } catch (\DomainException $e) {
            // Ses dates sont déjà celles d'un autre trimestre : il n'est pas gardé.
            $this->em->clear();
            $this->em->remove($this->quarters->find($quarter->getId()));
            $this->em->flush();
            $this->addFlash('error', t('This Google Sheet is not linked: %erreur%', ['%erreur%' => Translatable::of($e)]));

            return $this->redirectToRoute('quarters');
        } catch (\Throwable $e) {
            $this->addFlash('error', t('Reading the Google Sheet failed: %erreur%', ['%erreur%' => Translatable::of($e)]));
        }

        return $this->redirectToRoute('schedule', ['trimestre' => $quarter->getId()]);
    }

    #[Route(['fr' => '/trimestres/vierge', 'en' => '/en/quarters/blank', 'de' => '/de/quartale/leer', 'es' => '/es/trimestres/en-blanco', 'pt' => '/pt/trimestres/em-branco'], name: 'quarter_blank', methods: ['POST'])]
    public function createBlank(Request $request, QuarterGenerator $generator): Response
    {
        if (!$this->isCsrfTokenValid('vierge', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $period = $generator->upcomingPeriod();
        // Un double envoi du formulaire ne doit pas créer aussi le trimestre d'après.
        if ($period->code() !== $request->request->get('periode')) {
            $this->addFlash('error', 'This quarter already has a Google Sheet, or the page was out of date. Check the list before trying again.');

            return $this->redirectToRoute('quarters');
        }
        try {
            $new = $generator->generateBlank($period);
        } catch (\Throwable $e) {
            $this->addFlash('error', t('The blank Google Sheet could not be created: %erreur%', ['%erreur%' => Translatable::of($e)]));

            return $this->redirectToRoute('quarters');
        }

        return $this->announceNew($new);
    }

    #[Route(['fr' => '/trimestres/cycle/automatisme', 'en' => '/en/quarters/cycle/automation', 'de' => '/de/quartale/zyklus/automatik', 'es' => '/es/trimestres/ciclo/automatizacion', 'pt' => '/pt/trimestres/ciclo/automacao'], name: 'cycle_automation', methods: ['POST'])]
    public function automation(Request $request, QuarterCycle $cycle): Response
    {
        if (!$this->isCsrfTokenValid('cycle', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $active = '1' === $request->request->get('actif');
        $cycle->activate($active);
        $this->addFlash('success', $active
            ? 'Automation on: the hourly task will run the steps on their date.'
            : 'Automation suspended: the steps now only run by hand.');

        return $this->redirect($this->generateUrl('quarters').'#cycle');
    }

    #[Route(['fr' => '/trimestres/cycle/{period}/{step}', 'en' => '/en/quarters/cycle/{period}/{step}', 'de' => '/de/quartale/zyklus/{period}/{step}', 'es' => '/es/trimestres/ciclo/{period}/{step}', 'pt' => '/pt/trimestres/ciclo/{period}/{step}'], name: 'cycle_launch', methods: ['POST'], requirements: ['period' => '\\d{4}-T[1-4]', 'step' => '[a-z]+'])]
    public function launchStep(string $period, string $step, Request $request, QuarterCycle $cycle): Response
    {
        if (!$this->isCsrfTokenValid('cycle', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        [$year, $number] = explode('-T', $period);
        try {
            $this->addFlash('success', $cycle->launch($step, new QuarterPeriod((int) $year, (int) $number)));
        } catch (\Throwable $e) {
            $this->addFlash('error', t('The step did not succeed: %erreur%', ['%erreur%' => Translatable::of($e)]));
        }

        return $this->redirect($this->generateUrl('quarters').'#cycle');
    }

    #[Route(['fr' => '/trimestres/{id}/delier', 'en' => '/en/quarters/{id}/unlink', 'de' => '/de/quartale/{id}/trennen', 'es' => '/es/trimestres/{id}/desvincular', 'pt' => '/pt/trimestres/{id}/desvincular'], name: 'quarter_unlink', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function unlink(\App\Entity\Quarter $quarter, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('delier_'.$quarter->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if ($quarter->isLinked()) {
            $quarter->unlink();
            // Les copies des cellules ne servaient qu'à comparer avec le Sheet.
            $this->em->createQuery('DELETE FROM App\Entity\SyncedCell c WHERE c.quarter = :t')->setParameter('t', $quarter)->execute();
            $this->em->flush();
            $this->addFlash('success', t('%trimestre% is unlinked from its Google Sheet: the schedule stays in germ, and nothing more is read from or written to the file, which is not deleted.', ['%trimestre%' => $quarter->getLabel()]));
        }

        return $this->redirectToRoute('schedule', ['trimestre' => $quarter->getId()]);
    }

    /**
     * Un trimestre délié reprend ses dates dans un autre Google Sheet : le fichier
     * est lu entièrement et devient la source du planning.
     */
    #[Route(['fr' => '/trimestres/{id}/relier', 'en' => '/en/quarters/{id}/link', 'de' => '/de/quartale/{id}/verbinden', 'es' => '/es/trimestres/{id}/vincular', 'pt' => '/pt/trimestres/{id}/vincular'], name: 'quarter_link', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function link(\App\Entity\Quarter $quarter, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('relier_'.$quarter->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $id = \App\Entity\Quarter::idFromUrl((string) $request->request->get('adresse'));
        $back = $this->redirectToRoute('schedule', ['trimestre' => $quarter->getId()]);
        if ($quarter->isLinked() || null === $id) {
            $this->addFlash('error', $quarter->isLinked() ? 'This quarter is already linked: unlink it first.' : 'Choose the Google Sheet in Google Drive.');

            return $back;
        }
        if (null !== $this->quarters->findOneBy(['spreadsheetId' => $id])) {
            $this->addFlash('error', 'This Google Sheet is already linked to a quarter.');

            return $back;
        }

        $quarter->link($id);
        $this->em->flush();
        try {
            $report = $this->synchronizer->pull($quarter);
        } catch (\Throwable $e) {
            // Rien n'a été repris du fichier : le trimestre reste délié.
            $this->em->clear();
            $this->quarters->find($quarter->getId())->unlink();
            $this->em->flush();
            $this->addFlash('error', $e instanceof \DomainException ? t('This Google Sheet is not linked: %erreur%', ['%erreur%' => Translatable::of($e)]) : t('This Google Sheet is not linked: reading it failed, %erreur%', ['%erreur%' => Translatable::of($e)]));

            return $back;
        }
        // Les places de samedis que le nouveau fichier n'a pas disparaissent : pas de rappel pour elles.
        $saturdays = $quarter->getSaturdays();
        foreach ($this->em->getRepository(\App\Entity\Assignment::class)->findBy(['quarter' => $quarter]) as $slot) {
            if (!\in_array($slot->getDuty()->saturdayOf($slot->getDate()->format('Y-m-d')), $saturdays, true)) {
                $this->em->remove($slot);
            }
        }
        $this->em->flush();
        $this->addFlash('success', new Phrases(t('%trimestre% is linked to the new Google Sheet.', ['%trimestre%' => $quarter->getLabel()]), self::summary($report)));

        return $back;
    }

    #[Route(['fr' => '/trimestres/{id}/synchroniser', 'en' => '/en/quarters/{id}/sync', 'de' => '/de/quartale/{id}/synchronisieren', 'es' => '/es/trimestres/{id}/sincronizar', 'pt' => '/pt/trimestres/{id}/sincronizar'], name: 'quarter_sync', methods: ['POST'])]
    public function sync(\App\Entity\Quarter $quarter, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('synchroniser', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        return $this->syncAndReturn($quarter);
    }

    #[Route(['fr' => '/trimestres/{id}/suivant', 'en' => '/en/quarters/{id}/next', 'de' => '/de/quartale/{id}/naechstes', 'es' => '/es/trimestres/{id}/siguiente', 'pt' => '/pt/trimestres/{id}/seguinte'], name: 'quarter_next', methods: ['POST'])]
    public function generateNext(\App\Entity\Quarter $quarter, Request $request, QuarterGenerator $generator): Response
    {
        if (!$this->isCsrfTokenValid('suivant', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        try {
            $new = $generator->generate($quarter);
        } catch (\Throwable $e) {
            $this->addFlash('error', t('The next quarter’s Google Sheet could not be prepared: %erreur%', ['%erreur%' => Translatable::of($e)]));

            return $this->redirectToRoute('schedule', ['trimestre' => $quarter->getId()]);
        }

        return $this->announceNew($new);
    }

    private function announceNew(\App\Entity\Quarter $new): Response
    {
        $this->addFlash('success', t(
            'The Google Sheet “%trimestre%” is ready, at the root of your Google Drive. File it with the others and share it with the coordinators.',
            ['%trimestre%' => $new->getLabel()],
        ));

        return $this->redirectToRoute('schedule', ['trimestre' => $new->getId()]);
    }

    private function syncAndReturn(\App\Entity\Quarter $quarter): Response
    {
        try {
            $this->addFlash('success', self::summary($this->synchronizer->pull($quarter)));
        } catch (\Throwable $e) {
            $this->addFlash('error', t('Reading the Google Sheet failed: %erreur%', ['%erreur%' => Translatable::of($e)]));
        }

        return $this->redirectToRoute('schedule', ['trimestre' => $quarter->getId()]);
    }

    public static function summary(Report $report): Phrases
    {
        return new Phrases(
            match (true) {
                $report->firstSync => 'Schedule imported from the Google Sheet.',
                [] === $report->changes => 'Synchronised: no change in the Google Sheet.',
                default => t('Synchronised: %n% change(s) taken from the Google Sheet.', ['%n%' => \count($report->changes)]),
            },
            [] === $report->alerts ? null : t('%n% point(s) to check.', ['%n%' => \count($report->alerts)]),
        );
    }
}
