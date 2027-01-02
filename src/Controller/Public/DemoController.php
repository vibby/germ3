<?php

namespace App\Controller\Public;

use App\Controller\PrivatePage;
use App\Demo\DemoVisit;
use App\Entity\AvailabilityResponse;
use App\Entity\Person;
use App\Planning\Phone;
use App\Planning\Sync\Synchronizer;
use App\Privacy\ContactDetails;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The pages a volunteer opens from their messages, with an invented person (DemoVisit): the links of the WhatsApp demo
 * lead here. The forms answer as the real pages do, but nothing is saved and nothing is sent: each page is built
 * again from scratch, with what was just submitted.
 */
final class DemoController extends AbstractController
{
    use PrivatePage;

    public function __construct(
        private readonly DemoVisit $visit,
        private readonly ContactDetails $coordinates,
    ) {
    }

    #[Route(['fr' => '/fr/demo/disponibilites', 'en' => '/en/demo/availability', 'de' => '/de/demo/verfuegbarkeit', 'es' => '/es/demo/disponibilidad', 'pt' => '/pt/demo/disponibilidade'], name: 'demo_availability', methods: ['GET', 'POST'])]
    public function availability(Request $request): Response
    {
        $period = $this->visit->period();
        $choices = $request->request->all('response');

        return self::protect($this->render('availability/page.html.twig', [
            'demo' => true,
            'contact' => $this->coordinates,
            'first_name' => DemoVisit::FIRST_NAME,
            'period' => $period,
            'response' => null,
            'saved' => $request->isMethod('POST'),
            'expires_at' => $period->start()->modify('-1 month'),
            'saturdays' => array_map(static fn (string $saturday) => [
                'date' => $saturday,
                'label' => ucfirst(Synchronizer::readableDate($saturday, $request->getLocale())),
                'state' => \in_array($choices[$saturday] ?? null, [AvailabilityResponse::UNAVAILABLE, AvailabilityResponse::UNCERTAIN], true) ? $choices[$saturday] : AvailabilityResponse::AVAILABLE,
            ], $period->saturdays()),
        ]));
    }

    #[Route(['fr' => '/fr/demo/mes-services', 'en' => '/en/demo/my-services', 'de' => '/de/demo/meine-dienste', 'es' => '/es/demo/mis-servicios', 'pt' => '/pt/demo/meus-servicos'], name: 'demo_services', methods: ['GET', 'POST'])]
    public function services(Request $request): Response
    {
        $language = $request->getLocale();
        $person = $this->visit->person($language);
        // The services already withdrawn during this visit come back with each form.
        $withdrawn = array_values(array_filter(array_map(static fn (mixed $n): int => is_numeric($n) ? (int) $n : 0, $request->request->all('withdrawn')), static fn (int $n) => $n > 0));
        if ($request->isMethod('POST') && $request->request->getInt('service') > 0) {
            $withdrawn[] = $request->request->getInt('service');
            $this->addFlash('success', 'Noted: your place is free again, and your coordinator has been told. Thank you for letting us know.');
        }

        return self::protect($this->render('my_services/page.html.twig', [
            'demo' => true,
            'withdrawn' => $withdrawn,
            'contact' => $this->coordinates,
            'first_name' => DemoVisit::FIRST_NAME,
            'calendar' => null,
            'services' => array_map(static fn ($slot) => [
                'slot' => $slot,
                'date' => Synchronizer::readableDate($slot->getDate()->format('Y-m-d'), $language),
                'offered' => null,
                'options' => [],
            ], $this->visit->slots($person, $language, $withdrawn)),
            'swaps' => ['received' => [], 'made' => []],
            'locale' => $language,
            'token' => '',
            'expires_at' => new \DateTimeImmutable('+30 days'),
        ]));
    }

    #[Route(['fr' => '/fr/demo/mon-compte', 'en' => '/en/demo/my-account', 'de' => '/de/demo/mein-konto', 'es' => '/es/demo/mi-cuenta', 'pt' => '/pt/demo/minha-conta'], name: 'demo_settings', methods: ['GET', 'POST'])]
    public function settings(Request $request): Response
    {
        $person = $this->visit->person($request->getLocale());
        $input = ['channel' => Person::CHANNEL_WHATSAPP, 'phone' => (string) $person->getReadablePhone(), 'whatsapp_consent' => true, 'street' => '', 'postcode' => '', 'town' => ''];
        $error = null;
        if ($request->isMethod('POST')) {
            $input = [
                'channel' => (string) $request->request->get('channel'),
                'phone' => trim((string) $request->request->get('phone')),
                'whatsapp_consent' => $request->request->getBoolean('whatsapp_consent'),
                // Kept as typed: no address is looked up on the map in the demo.
                'street' => trim((string) $request->request->get('street')),
                'postcode' => trim((string) $request->request->get('postcode')),
                'town' => trim((string) $request->request->get('town')),
            ];
            $phone = Phone::normalize($input['phone']);
            $whatsapp = Person::CHANNEL_WHATSAPP === $input['channel'];
            $error = match (true) {
                !isset(Person::CHANNELS[$input['channel']]) => 'Choose how to receive the messages.',
                $whatsapp && '' === $input['phone'] => 'For WhatsApp, enter your phone number.',
                '' !== $input['phone'] && null === $phone => 'This phone number is not valid. For a foreign number, start with + and the country code.',
                $whatsapp && !$input['whatsapp_consent'] => 'For WhatsApp, tick the box that accepts the messages.',
                default => null,
            };
            if (null === $error) {
                $person->chooseChannel($input['channel']);
            }
        }

        return self::protect($this->render('signup/page.html.twig', [
            'demo' => true,
            'contact' => $this->coordinates,
            'first_name' => DemoVisit::FIRST_NAME,
            'person' => $person,
            'channels' => Person::CHANNELS,
            'input' => $input,
            'error' => $error,
            'address_problem' => null,
            'saved' => $request->isMethod('POST') && null === $error,
            'telegram_link' => null,
            'bot' => '',
            'expires_at' => null,
            'account' => true,
            'calendar' => null,
            'token' => '',
        ], new Response('', null === $error ? 200 : 422)));
    }
}
