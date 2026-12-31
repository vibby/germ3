<?php

namespace App\Controller;

use App\Entity\Person;
use App\Planning\Availability\Availabilities;
use App\Planning\Sync\Synchronizer;
use App\Planning\Quarter\QuarterPeriod;
use App\Entity\SentMessage;
use App\Repository\SentMessageRepository;
use App\Repository\PersonRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function Symfony\Component\Translation\t;

/** Pour les responsables : qui a donné ses disponibilités, et combien de personnes sont libres chaque samedi. */
final class AvailabilityTrackingController extends AbstractController
{
    public function __construct(private readonly Availabilities $disponibilites)
    {
    }

    #[Route(['fr' => '/trimestres/{periode}/disponibilites', 'en' => '/en/quarters/{periode}/availability', 'de' => '/de/quartale/{periode}/verfuegbarkeit', 'es' => '/es/trimestres/{periode}/disponibilidad', 'pt' => '/pt/trimestres/{periode}/disponibilidade'], name: 'availability_tracking', requirements: ['periode' => '\d{4}-T[1-4]'], methods: ['GET'])]
    public function tracking(string $periode, \App\Repository\PersonRepository $personnes, \App\Repository\SentMessageRepository $messages, Request $request): Response
    {
        $periode = self::period($periode);
        $reponses = $this->disponibilites->responsesFor($periode);
        $liste = $personnes->findBy([], ['name' => 'ASC']);
        // Le dernier envoi WhatsApp du lien, par personne.
        $envois = [];
        foreach ($messages->findBy(['subject' => \App\Entity\SentMessage::SUBJECT_AVAILABILITY, 'date' => $periode->start()], ['id' => 'ASC']) as $message) {
            $envois[$message->getPerson()->getId()] = $message;
        }
        $samedis = [];
        foreach ($periode->saturdays() as $samedi) {
            $libres = array_filter($liste, fn (\App\Entity\Person $p) => ($reponses[$p->getId()] ?? null)?->isAvailable($samedi) ?? true);
            $incertains = array_filter($libres, fn (\App\Entity\Person $p) => ($reponses[$p->getId()] ?? null)?->isUncertain($samedi) ?? false);
            $samedis[] = ['libelle' => Synchronizer::readableDate($samedi, $request->getLocale()), 'libres' => \count($libres) - \count($incertains), 'incertains' => \count($incertains)];
        }

        return $this->render('availability/tracking.html.twig', [
            'periode' => $periode,
            'personnes' => array_map(fn (\App\Entity\Person $p) => [
                'personne' => $p,
                'reponse' => $reponses[$p->getId()] ?? null,
                'envoi' => $envois[$p->getId()] ?? null,
                'indisponible' => array_map(static fn (string $d) => Synchronizer::readableDate($d, $request->getLocale()), ($reponses[$p->getId()] ?? null)?->getUnavailable() ?? []),
                'incertain' => array_map(static fn (string $d) => Synchronizer::readableDate($d, $request->getLocale()), ($reponses[$p->getId()] ?? null)?->getUncertain() ?? []),
            ], $liste),
            'samedis' => $samedis,
            'total' => \count($liste),
            'repondu' => \count($reponses),
        ]);
    }

    #[Route(['fr' => '/trimestres/{periode}/disponibilites/{id}/lien', 'en' => '/en/quarters/{periode}/availability/{id}/link', 'de' => '/de/quartale/{periode}/verfuegbarkeit/{id}/link', 'es' => '/es/trimestres/{periode}/disponibilidad/{id}/enlace', 'pt' => '/pt/trimestres/{periode}/disponibilidade/{id}/ligacao'], name: 'availability_tracking_link', requirements: ['periode' => '\d{4}-T[1-4]'], methods: ['POST'])]
    public function createLink(string $periode, \App\Entity\Person $personne, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('disponibilites', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $jeton = $this->disponibilites->createLink($personne, self::period($periode));
        $this->addFlash('success', t('Personal link for %nom%, to send them (it won’t be shown again): %lien%', [
            '%nom%' => $personne->getFullName(),
            '%lien%' => $this->generateUrl('availability', ['jeton' => $jeton], UrlGeneratorInterface::ABSOLUTE_URL),
        ]));

        return $this->redirectToRoute('availability_tracking', ['periode' => $periode]);
    }

    #[Route(['fr' => '/trimestres/{periode}/disponibilites/{id}/revoquer', 'en' => '/en/quarters/{periode}/availability/{id}/revoke', 'de' => '/de/quartale/{periode}/verfuegbarkeit/{id}/widerrufen', 'es' => '/es/trimestres/{periode}/disponibilidad/{id}/revocar', 'pt' => '/pt/trimestres/{periode}/disponibilidade/{id}/revogar'], name: 'availability_tracking_revoke', requirements: ['periode' => '\d{4}-T[1-4]'], methods: ['POST'])]
    public function revoke(string $periode, \App\Entity\Person $personne, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('disponibilites', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $n = $this->disponibilites->revoke($personne, self::period($periode));
        $this->addFlash('success', t('%n% link(s) of %nom% revoked.', ['%n%' => $n, '%nom%' => $personne->getFullName()]));

        return $this->redirectToRoute('availability_tracking', ['periode' => $periode]);
    }

    private static function period(string $code): QuarterPeriod
    {
        [$annee, $numero] = explode('-T', $code);

        return new QuarterPeriod((int) $annee, (int) $numero);
    }
}
