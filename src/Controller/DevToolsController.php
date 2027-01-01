<?php

namespace App\Controller;

use App\Demo\DemoData;
use App\Entity\Assignment;
use App\Entity\Alert;
use App\Entity\SyncedCell;
use App\Entity\SignupRequest;
use App\Entity\Department;
use App\Entity\ReceivedMessage;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Language\Phrases;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

/**
 * Development tools, active only with GERM_OUTILS_DEV=1.
 */
final class DevToolsController extends AbstractController
{
    /** In the order they can be deleted in. Positions, settings and the Google account stay. */
    private const TO_EMPTY = [\App\Entity\ReceivedMessage::class, \App\Entity\SentMessage::class, \App\Entity\Assignment::class, \App\Entity\SyncedCell::class, \App\Entity\Alert::class, \App\Entity\Quarter::class, \App\Entity\SignupRequest::class, \App\Entity\Person::class, \App\Entity\Department::class];

    public function __construct(
        #[Autowire('%env(bool:GERM_OUTILS_DEV)%')] private readonly bool $enabled,
        #[Autowire('%kernel.environment%')] private readonly string $environment,
    ) {
    }

    /** Empties the database, then loads the demo data (that of germ:demo). */
    #[Route(['fr' => '/dev/reinitialiser', 'en' => '/en/dev/reset', 'de' => '/de/dev/zuruecksetzen', 'es' => '/es/dev/restablecer', 'pt' => '/pt/dev/redefinir'], name: 'dev_reset', methods: ['POST'])]
    public function reset(Request $request, EntityManagerInterface $em, DemoData $demo): Response
    {
        if (!$this->enabled) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('dev_reinitialiser', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $em->wrapInTransaction(function () use ($em): void {
            foreach (self::TO_EMPTY as $className) {
                $em->createQuery('DELETE FROM '.$className)->execute();
            }
        });
        $em->clear();
        // The accounts with the password "password" in dev only: elsewhere, the site is public.
        $withAccounts = 'dev' === $this->environment;
        $load = $demo->load($withAccounts);
        $this->addFlash('success', new Phrases(
            t('Test data reset: %people% people and %services% services.', ['%people%' => $load['people'], '%services%' => $load['services']]),
            $withAccounts
                ? t('Login: %admin% or %coordinator%, password “%password%”.', ['%admin%' => DemoData::SUPER_ADMIN, '%coordinator%' => DemoData::DEPARTMENT_ADMIN, '%password%' => DemoData::PASSWORD])
                : 'Outside development, the demo records have no password: log in with the emergency account.',
            'The Google Sheets were not touched.',
        ));

        return $this->redirectToRoute($withAccounts ? 'login' : 'settings');
    }
}
