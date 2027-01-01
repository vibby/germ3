<?php

namespace App\Controller;

use App\Privacy\ContactDetails;
use App\Entity\Person;
use App\Messaging\PersonalSpace;
use App\Messaging\Signups;
use App\Planning\Phone;
use App\Telegram\TelegramSettings;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Page publique où une personne invitée par e-mail choisit comment recevoir
 * les messages du planning. Le jeton de l'adresse est le secret.
 */
final class SignupController extends AbstractController
{
    private const ATTEMPTS = 30;

    public function __construct(
        private readonly Signups $signups,
        private readonly TelegramSettings $telegram,
        private readonly ContactDetails $coordinates,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly \App\Calendar\Calendar $calendar,
        private readonly \App\Map\Locator $locator,
        #[Autowire(service: 'cache.app')] private readonly CacheItemPoolInterface $cache,
        private readonly \App\Language\PersonLanguage $language,
    ) {
    }

    #[Route(['fr' => '/inscription/{token}', 'en' => '/en/signup/{token}', 'de' => '/de/anmeldung/{token}', 'es' => '/es/inscripcion/{token}', 'pt' => '/pt/inscricao/{token}'], name: 'signup', methods: ['GET', 'POST'], requirements: ['token' => '[A-Za-z0-9_-]+'])]
    public function page(string $token, Request $request): Response
    {
        $attempts = $this->cache->getItem('inscription_essais_'.hash('sha256', (string) $request->getClientIp()));
        if ($attempts->isHit() && $attempts->get() >= self::ATTEMPTS) {
            return self::protect(new Response('Too many attempts. Try again in ten minutes.', 429));
        }
        $person = $this->signups->find($token);
        if (null === $person) {
            $this->cache->save($attempts->set(($attempts->isHit() ? (int) $attempts->get() : 0) + 1)->expiresAfter(600));

            return self::protect($this->render('signup/expired.html.twig', ['coordonnees' => $this->coordinates], new Response('', 404)));
        }

        return $this->settings($person, $request, 'signup', $token, $person->getSignupExpiresAt(), false);
    }

    /** Les mêmes réglages, ouverts par le lien que le bot envoie à qui lui écrit. */
    #[Route(['fr' => '/mon-compte/{token}', 'en' => '/en/my-account/{token}', 'de' => '/de/mein-konto/{token}', 'es' => '/es/mi-cuenta/{token}', 'pt' => '/pt/minha-conta/{token}'], name: 'my_account', methods: ['GET', 'POST'], requirements: ['token' => '[A-Za-z0-9_-]+'])]
    public function myAccount(string $token, Request $request, PersonalSpace $space): Response
    {
        $attempts = $this->cache->getItem('inscription_essais_'.hash('sha256', (string) $request->getClientIp()));
        if ($attempts->isHit() && $attempts->get() >= self::ATTEMPTS) {
            return self::protect(new Response('Too many attempts. Try again in ten minutes.', 429));
        }
        $link = $space->find($token);
        if (null === $link) {
            $this->cache->save($attempts->set(($attempts->isHit() ? (int) $attempts->get() : 0) + 1)->expiresAfter(600));

            return self::protect($this->render('signup/expired.html.twig', ['coordonnees' => $this->coordinates, 'compte' => true], new Response('', 404)));
        }

        return $this->settings($link->getPerson(), $request, 'my_account', $token, $link->getExpiresAt(), true);
    }

    private function settings(\App\Entity\Person $person, Request $request, string $route, string $token, ?\DateTimeImmutable $expiresAt, bool $tally): Response
    {
        $this->language->follow($request, $person);
        $channels = $this->signups->channels();
        $input = [
            'canal' => isset($channels[$person->getChannel()]) ? $person->getChannel() : array_key_first($channels),
            'telephone' => $person->getReadablePhone() ?? '',
            'accord_whatsapp' => null !== $person->getWhatsappConsentAt(),
            ...\App\Map\Locator::fromPerson($person),
        ];
        $error = null;
        if ($request->isMethod('POST')) {
            $input = [
                'canal' => (string) $request->request->get('canal'),
                'telephone' => trim((string) $request->request->get('telephone')),
                'accord_whatsapp' => $request->request->getBoolean('accord_whatsapp'),
                ...\App\Map\Locator::input($request),
            ];
            $phone = Phone::normalize($input['telephone']);
            $whatsapp = \App\Entity\Person::CHANNEL_WHATSAPP === $input['canal'];
            $error = match (true) {
                !isset($channels[$input['canal']]) => 'Choose how to receive the messages.',
                $whatsapp && '' === $input['telephone'] => 'For WhatsApp, enter your phone number.',
                '' !== $input['telephone'] && null === $phone => 'This phone number is not valid. For a foreign number, start with + and the country code.',
                $whatsapp && !$input['accord_whatsapp'] => 'For WhatsApp, tick the box that accepts the messages.',
                default => null,
            };
            $problem = null === $error ? $this->locator->complete($input, true) : null;
            $error ??= $problem['message'] ?? \App\Map\Locator::error($input, true);
            if (null === $error) {
                $person->chooseChannel($input['canal']);
                $person->setPhone($phone);
                // Sans WhatsApp proposé, la case n'est pas affichée : l'accord déjà donné reste.
                if (isset($channels[\App\Entity\Person::CHANNEL_WHATSAPP])) {
                    $person->giveWhatsappConsent($input['accord_whatsapp'] && null !== $phone);
                }
                // Une adresse introuvable n'empêche pas d'enregistrer : les responsables le verront sur la carte.
                $this->locator->locate($person, $input);
                $person->recordSignup($this->clock->now());
                $this->em->flush();

                return self::protect($this->redirectToRoute($route, ['token' => $token, 'enregistre' => 1], Response::HTTP_SEE_OTHER));
            }
        }

        // Le lien vers le bot est refait à chaque affichage : seul le dernier marche.
        $telegramLink = null;
        if (\App\Entity\Person::CHANNEL_TELEGRAM === $person->getChannel() && null === $person->getTelegramChat() && $this->telegram->isConfigured()) {
            $telegramLink = $this->telegram->startLink($person->createTelegramToken($this->clock->now()));
            $this->em->flush();
        }

        return self::protect($this->render('signup/page.html.twig', [
            'coordonnees' => $this->coordinates,
            'prenom' => $person->getFirstName(),
            'personne' => $person,
            'canaux' => $channels,
            'saisie' => $input,
            'erreur' => $error,
            'probleme_adresse' => $problem ?? null,
            'enregistre' => $request->query->has('enregistre') && null === $error,
            'lien_telegram' => $telegramLink,
            'bot' => $this->telegram->botName(),
            'expire_le' => $expiresAt,
            'compte' => $tally,
            'agenda' => $tally ? $this->calendar->links($person) : null,
            'jeton' => $token,
        ], new Response('', null === $error ? 200 : 422)));
    }

    /** Ni moteur de recherche, ni cache, ni adresse transmise à un autre site. */
    private static function protect(Response $response): Response
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
