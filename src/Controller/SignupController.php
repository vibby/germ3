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
        private readonly Signups $inscriptions,
        private readonly TelegramSettings $telegram,
        private readonly ContactDetails $coordonnees,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
        private readonly \App\Calendar\Calendar $agenda,
        private readonly \App\Map\Locator $localisation,
        #[Autowire(service: 'cache.app')] private readonly CacheItemPoolInterface $cache,
        private readonly \App\Language\PersonLanguage $langue,
    ) {
    }

    #[Route(['fr' => '/inscription/{jeton}', 'en' => '/en/signup/{jeton}', 'de' => '/de/anmeldung/{jeton}', 'es' => '/es/inscripcion/{jeton}', 'pt' => '/pt/inscricao/{jeton}'], name: 'signup', methods: ['GET', 'POST'], requirements: ['jeton' => '[A-Za-z0-9_-]+'])]
    public function page(string $jeton, Request $request): Response
    {
        $essais = $this->cache->getItem('inscription_essais_'.hash('sha256', (string) $request->getClientIp()));
        if ($essais->isHit() && $essais->get() >= self::ATTEMPTS) {
            return self::protect(new Response('Too many attempts. Try again in ten minutes.', 429));
        }
        $personne = $this->inscriptions->find($jeton);
        if (null === $personne) {
            $this->cache->save($essais->set(($essais->isHit() ? (int) $essais->get() : 0) + 1)->expiresAfter(600));

            return self::protect($this->render('inscription/expiree.html.twig', ['coordonnees' => $this->coordonnees], new Response('', 404)));
        }

        return $this->settings($personne, $request, 'signup', $jeton, $personne->getSignupExpiresAt(), false);
    }

    /** Les mêmes réglages, ouverts par le lien que le bot envoie à qui lui écrit. */
    #[Route(['fr' => '/mon-compte/{jeton}', 'en' => '/en/my-account/{jeton}', 'de' => '/de/mein-konto/{jeton}', 'es' => '/es/mi-cuenta/{jeton}', 'pt' => '/pt/minha-conta/{jeton}'], name: 'my_account', methods: ['GET', 'POST'], requirements: ['jeton' => '[A-Za-z0-9_-]+'])]
    public function myAccount(string $jeton, Request $request, PersonalSpace $espace): Response
    {
        $essais = $this->cache->getItem('inscription_essais_'.hash('sha256', (string) $request->getClientIp()));
        if ($essais->isHit() && $essais->get() >= self::ATTEMPTS) {
            return self::protect(new Response('Too many attempts. Try again in ten minutes.', 429));
        }
        $lien = $espace->find($jeton);
        if (null === $lien) {
            $this->cache->save($essais->set(($essais->isHit() ? (int) $essais->get() : 0) + 1)->expiresAfter(600));

            return self::protect($this->render('inscription/expiree.html.twig', ['coordonnees' => $this->coordonnees, 'compte' => true], new Response('', 404)));
        }

        return $this->settings($lien->getPerson(), $request, 'my_account', $jeton, $lien->getExpiresAt(), true);
    }

    private function settings(\App\Entity\Person $personne, Request $request, string $route, string $jeton, ?\DateTimeImmutable $expireLe, bool $compte): Response
    {
        $this->langue->follow($request, $personne);
        $canaux = $this->inscriptions->channels();
        $saisie = [
            'canal' => isset($canaux[$personne->getChannel()]) ? $personne->getChannel() : array_key_first($canaux),
            'telephone' => $personne->getReadablePhone() ?? '',
            'accord_whatsapp' => null !== $personne->getWhatsappConsentAt(),
            ...\App\Map\Locator::fromPerson($personne),
        ];
        $erreur = null;
        if ($request->isMethod('POST')) {
            $saisie = [
                'canal' => (string) $request->request->get('canal'),
                'telephone' => trim((string) $request->request->get('telephone')),
                'accord_whatsapp' => $request->request->getBoolean('accord_whatsapp'),
                ...\App\Map\Locator::input($request),
            ];
            $telephone = Phone::normalize($saisie['telephone']);
            $whatsapp = \App\Entity\Person::CHANNEL_WHATSAPP === $saisie['canal'];
            $erreur = match (true) {
                !isset($canaux[$saisie['canal']]) => 'Choose how to receive the messages.',
                $whatsapp && '' === $saisie['telephone'] => 'For WhatsApp, enter your phone number.',
                '' !== $saisie['telephone'] && null === $telephone => 'This phone number is not valid. For a foreign number, start with + and the country code.',
                $whatsapp && !$saisie['accord_whatsapp'] => 'For WhatsApp, tick the box that accepts the messages.',
                default => null,
            };
            $probleme = null === $erreur ? $this->localisation->complete($saisie, true) : null;
            $erreur ??= $probleme['message'] ?? \App\Map\Locator::error($saisie, true);
            if (null === $erreur) {
                $personne->chooseChannel($saisie['canal']);
                $personne->setPhone($telephone);
                // Sans WhatsApp proposé, la case n'est pas affichée : l'accord déjà donné reste.
                if (isset($canaux[\App\Entity\Person::CHANNEL_WHATSAPP])) {
                    $personne->giveWhatsappConsent($saisie['accord_whatsapp'] && null !== $telephone);
                }
                // Une adresse introuvable n'empêche pas d'enregistrer : les responsables le verront sur la carte.
                $this->localisation->locate($personne, $saisie);
                $personne->recordSignup($this->horloge->now());
                $this->em->flush();

                return self::protect($this->redirectToRoute($route, ['jeton' => $jeton, 'enregistre' => 1], Response::HTTP_SEE_OTHER));
            }
        }

        // Le lien vers le bot est refait à chaque affichage : seul le dernier marche.
        $lienTelegram = null;
        if (\App\Entity\Person::CHANNEL_TELEGRAM === $personne->getChannel() && null === $personne->getTelegramChat() && $this->telegram->isConfigured()) {
            $lienTelegram = $this->telegram->startLink($personne->createTelegramToken($this->horloge->now()));
            $this->em->flush();
        }

        return self::protect($this->render('inscription/page.html.twig', [
            'coordonnees' => $this->coordonnees,
            'prenom' => $personne->getFirstName(),
            'personne' => $personne,
            'canaux' => $canaux,
            'saisie' => $saisie,
            'erreur' => $erreur,
            'probleme_adresse' => $probleme ?? null,
            'enregistre' => $request->query->has('enregistre') && null === $erreur,
            'lien_telegram' => $lienTelegram,
            'bot' => $this->telegram->botName(),
            'expire_le' => $expireLe,
            'compte' => $compte,
            'agenda' => $compte ? $this->agenda->links($personne) : null,
            'jeton' => $jeton,
        ], new Response('', null === $erreur ? 200 : 422)));
    }

    /** Ni moteur de recherche, ni cache, ni adresse transmise à un autre site. */
    private static function protect(Response $reponse): Response
    {
        $reponse->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $reponse->headers->set('Cache-Control', 'no-store, private');
        $reponse->headers->set('Referrer-Policy', 'no-referrer');

        return $reponse;
    }
}
