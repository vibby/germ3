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
 * Outils de développement, actifs seulement avec GERM_OUTILS_DEV=1.
 */
final class DevToolsController extends AbstractController
{
    /** Dans l'ordre où on peut les supprimer. Les postes, les réglages et le compte Google restent. */
    private const TO_EMPTY = [\App\Entity\ReceivedMessage::class, \App\Entity\SentMessage::class, \App\Entity\Assignment::class, \App\Entity\SyncedCell::class, \App\Entity\Alert::class, \App\Entity\Quarter::class, \App\Entity\SignupRequest::class, \App\Entity\Person::class, \App\Entity\Department::class];

    public function __construct(
        #[Autowire('%env(bool:GERM_OUTILS_DEV)%')] private readonly bool $enabled,
        #[Autowire('%kernel.environment%')] private readonly string $environment,
    ) {
    }

    /** Vide la base, puis charge les données de démonstration (celles de germ:demo). */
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
        // Les comptes au mot de passe « password » en dev seulement : ailleurs, le site est public.
        $withAccounts = 'dev' === $this->environment;
        $load = $demo->load($withAccounts);
        $this->addFlash('success', new Phrases(
            t('Test data reset: %personnes% people and %services% services.', ['%personnes%' => $load['personnes'], '%services%' => $load['services']]),
            $withAccounts
                ? t('Login: %admin% or %responsable%, password “%mot_de_passe%”.', ['%admin%' => DemoData::SUPER_ADMIN, '%responsable%' => DemoData::DEPARTMENT_ADMIN, '%mot_de_passe%' => DemoData::PASSWORD])
                : 'Outside development, the demo records have no password: log in with the emergency account.',
            'The Google Sheets were not touched.',
        ));

        return $this->redirectToRoute($withAccounts ? 'login' : 'settings');
    }
}
