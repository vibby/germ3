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
    public function __construct(private readonly Availabilities $availabilities)
    {
    }

    #[Route(['fr' => '/trimestres/{period}/disponibilites', 'en' => '/en/quarters/{period}/availability', 'de' => '/de/quartale/{period}/verfuegbarkeit', 'es' => '/es/trimestres/{period}/disponibilidad', 'pt' => '/pt/trimestres/{period}/disponibilidade'], name: 'availability_tracking', requirements: ['period' => '\d{4}-T[1-4]'], methods: ['GET'])]
    public function tracking(string $period, \App\Repository\PersonRepository $people, \App\Repository\SentMessageRepository $messages, Request $request): Response
    {
        $period = self::period($period);
        $replies = $this->availabilities->responsesFor($period);
        $list = $people->findBy([], ['name' => 'ASC']);
        // Le dernier envoi WhatsApp du lien, par personne.
        $sendings = [];
        foreach ($messages->findBy(['subject' => \App\Entity\SentMessage::SUBJECT_AVAILABILITY, 'date' => $period->start()], ['id' => 'ASC']) as $message) {
            $sendings[$message->getPerson()->getId()] = $message;
        }
        $saturdays = [];
        foreach ($period->saturdays() as $saturday) {
            $free = array_filter($list, fn (\App\Entity\Person $p) => ($replies[$p->getId()] ?? null)?->isAvailable($saturday) ?? true);
            $uncertainOnes = array_filter($free, fn (\App\Entity\Person $p) => ($replies[$p->getId()] ?? null)?->isUncertain($saturday) ?? false);
            $saturdays[] = ['label' => Synchronizer::readableDate($saturday, $request->getLocale()), 'free' => \count($free) - \count($uncertainOnes), 'uncertain_ones' => \count($uncertainOnes)];
        }

        return $this->render('availability/tracking.html.twig', [
            'period' => $period,
            'people' => array_map(fn (\App\Entity\Person $p) => [
                'person' => $p,
                'response' => $replies[$p->getId()] ?? null,
                'sending' => $sendings[$p->getId()] ?? null,
                'unavailable' => array_map(static fn (string $d) => Synchronizer::readableDate($d, $request->getLocale()), ($replies[$p->getId()] ?? null)?->getUnavailable() ?? []),
                'uncertain' => array_map(static fn (string $d) => Synchronizer::readableDate($d, $request->getLocale()), ($replies[$p->getId()] ?? null)?->getUncertain() ?? []),
            ], $list),
            'saturdays' => $saturdays,
            'total' => \count($list),
            'replied' => \count($replies),
        ]);
    }

    #[Route(['fr' => '/trimestres/{period}/disponibilites/{id}/lien', 'en' => '/en/quarters/{period}/availability/{id}/link', 'de' => '/de/quartale/{period}/verfuegbarkeit/{id}/link', 'es' => '/es/trimestres/{period}/disponibilidad/{id}/enlace', 'pt' => '/pt/trimestres/{period}/disponibilidade/{id}/ligacao'], name: 'availability_tracking_link', requirements: ['period' => '\d{4}-T[1-4]'], methods: ['POST'])]
    public function createLink(string $period, \App\Entity\Person $person, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('disponibilites', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $token = $this->availabilities->createLink($person, self::period($period));
        $this->addFlash('success', t('Personal link for %name%, to send them (it won’t be shown again): %link%', [
            '%name%' => $person->getFullName(),
            '%link%' => $this->generateUrl('availability', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL),
        ]));

        return $this->redirectToRoute('availability_tracking', ['period' => $period]);
    }

    #[Route(['fr' => '/trimestres/{period}/disponibilites/{id}/revoquer', 'en' => '/en/quarters/{period}/availability/{id}/revoke', 'de' => '/de/quartale/{period}/verfuegbarkeit/{id}/widerrufen', 'es' => '/es/trimestres/{period}/disponibilidad/{id}/revocar', 'pt' => '/pt/trimestres/{period}/disponibilidade/{id}/revogar'], name: 'availability_tracking_revoke', requirements: ['period' => '\d{4}-T[1-4]'], methods: ['POST'])]
    public function revoke(string $period, \App\Entity\Person $person, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('disponibilites', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $n = $this->availabilities->revoke($person, self::period($period));
        $this->addFlash('success', t('%n% link(s) of %name% revoked.', ['%n%' => $n, '%name%' => $person->getFullName()]));

        return $this->redirectToRoute('availability_tracking', ['period' => $period]);
    }

    private static function period(string $code): QuarterPeriod
    {
        [$year, $number] = explode('-T', $code);

        return new QuarterPeriod((int) $year, (int) $number);
    }
}
