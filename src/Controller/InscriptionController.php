<?php

namespace App\Controller;

use App\Confidentialite\Coordonnees;
use App\Entity\Personne;
use App\Messagerie\EspacePersonnel;
use App\Messagerie\Inscriptions;
use App\Planning\Telephone;
use App\Telegram\ReglagesTelegram;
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
final class InscriptionController extends AbstractController
{
    private const ESSAIS = 30;

    public function __construct(
        private readonly Inscriptions $inscriptions,
        private readonly ReglagesTelegram $telegram,
        private readonly Coordonnees $coordonnees,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
        private readonly \App\Agenda\Agenda $agenda,
        private readonly \App\Carte\Localisation $localisation,
        #[Autowire(service: 'cache.app')] private readonly CacheItemPoolInterface $cache,
        private readonly \App\Langue\LangueDeLaPersonne $langue,
    ) {
    }

    #[Route('/inscription/{jeton}', name: 'inscription', methods: ['GET', 'POST'], requirements: ['jeton' => '[A-Za-z0-9_-]+'])]
    public function page(string $jeton, Request $request): Response
    {
        $essais = $this->cache->getItem('inscription_essais_'.hash('sha256', (string) $request->getClientIp()));
        if ($essais->isHit() && $essais->get() >= self::ESSAIS) {
            return self::proteger(new Response('Trop d’essais. Réessayez dans dix minutes.', 429));
        }
        $personne = $this->inscriptions->trouver($jeton);
        if (null === $personne) {
            $this->cache->save($essais->set(($essais->isHit() ? (int) $essais->get() : 0) + 1)->expiresAfter(600));

            return self::proteger($this->render('inscription/expiree.html.twig', ['coordonnees' => $this->coordonnees], new Response('', 404)));
        }

        return $this->reglages($personne, $request, 'inscription', $jeton, $personne->getInscriptionExpireLe(), false);
    }

    /** Les mêmes réglages, ouverts par le lien que le bot envoie à qui lui écrit. */
    #[Route('/mon-compte/{jeton}', name: 'mon_compte', methods: ['GET', 'POST'], requirements: ['jeton' => '[A-Za-z0-9_-]+'])]
    public function monCompte(string $jeton, Request $request, EspacePersonnel $espace): Response
    {
        $essais = $this->cache->getItem('inscription_essais_'.hash('sha256', (string) $request->getClientIp()));
        if ($essais->isHit() && $essais->get() >= self::ESSAIS) {
            return self::proteger(new Response('Trop d’essais. Réessayez dans dix minutes.', 429));
        }
        $lien = $espace->trouver($jeton);
        if (null === $lien) {
            $this->cache->save($essais->set(($essais->isHit() ? (int) $essais->get() : 0) + 1)->expiresAfter(600));

            return self::proteger($this->render('inscription/expiree.html.twig', ['coordonnees' => $this->coordonnees, 'compte' => true], new Response('', 404)));
        }

        return $this->reglages($lien->getPersonne(), $request, 'mon_compte', $jeton, $lien->getExpireLe(), true);
    }

    private function reglages(Personne $personne, Request $request, string $route, string $jeton, ?\DateTimeImmutable $expireLe, bool $compte): Response
    {
        $this->langue->suivre($request, $personne);
        $canaux = $this->inscriptions->canaux();
        $saisie = [
            'canal' => isset($canaux[$personne->getCanal()]) ? $personne->getCanal() : array_key_first($canaux),
            'telephone' => $personne->getTelephoneLisible() ?? '',
            'accord_whatsapp' => null !== $personne->getAccordWhatsappLe(),
            ...\App\Carte\Localisation::deLaFiche($personne),
        ];
        $erreur = null;
        if ($request->isMethod('POST')) {
            $saisie = [
                'canal' => (string) $request->request->get('canal'),
                'telephone' => trim((string) $request->request->get('telephone')),
                'accord_whatsapp' => $request->request->getBoolean('accord_whatsapp'),
                ...\App\Carte\Localisation::saisie($request),
            ];
            $telephone = Telephone::normaliser($saisie['telephone']);
            $whatsapp = Personne::CANAL_WHATSAPP === $saisie['canal'];
            $erreur = match (true) {
                !isset($canaux[$saisie['canal']]) => 'Choisis comment recevoir les messages.',
                $whatsapp && '' === $saisie['telephone'] => 'Pour WhatsApp, indique ton numéro de téléphone.',
                '' !== $saisie['telephone'] && null === $telephone => 'Ce numéro de téléphone n’est pas valable. Pour un numéro étranger, commence par + et l’indicatif du pays.',
                $whatsapp && !$saisie['accord_whatsapp'] => 'Pour WhatsApp, coche la case qui accepte les messages.',
                default => null,
            };
            $probleme = null === $erreur ? $this->localisation->completer($saisie, true) : null;
            $erreur ??= $probleme['message'] ?? \App\Carte\Localisation::erreur($saisie, true);
            if (null === $erreur) {
                $personne->choisirCanal($saisie['canal']);
                $personne->setTelephone($telephone);
                // Sans WhatsApp proposé, la case n'est pas affichée : l'accord déjà donné reste.
                if (isset($canaux[Personne::CANAL_WHATSAPP])) {
                    $personne->donnerAccordWhatsapp($saisie['accord_whatsapp'] && null !== $telephone);
                }
                // Une adresse introuvable n'empêche pas d'enregistrer : les responsables le verront sur la carte.
                $this->localisation->situer($personne, $saisie);
                $personne->noterInscription($this->horloge->now());
                $this->em->flush();

                return self::proteger($this->redirectToRoute($route, ['jeton' => $jeton, 'enregistre' => 1], Response::HTTP_SEE_OTHER));
            }
        }

        // Le lien vers le bot est refait à chaque affichage : seul le dernier marche.
        $lienTelegram = null;
        if (Personne::CANAL_TELEGRAM === $personne->getCanal() && null === $personne->getTelegramChat() && $this->telegram->estConfigure()) {
            $lienTelegram = $this->telegram->lienDeDemarrage($personne->creerJetonTelegram($this->horloge->now()));
            $this->em->flush();
        }

        return self::proteger($this->render('inscription/page.html.twig', [
            'coordonnees' => $this->coordonnees,
            'prenom' => $personne->getPrenom(),
            'personne' => $personne,
            'canaux' => $canaux,
            'saisie' => $saisie,
            'erreur' => $erreur,
            'probleme_adresse' => $probleme ?? null,
            'enregistre' => $request->query->has('enregistre') && null === $erreur,
            'lien_telegram' => $lienTelegram,
            'bot' => $this->telegram->nomDuBot(),
            'expire_le' => $expireLe,
            'compte' => $compte,
            'agenda' => $compte ? $this->agenda->liens($personne) : null,
            'jeton' => $jeton,
        ], new Response('', null === $erreur ? 200 : 422)));
    }

    /** Ni moteur de recherche, ni cache, ni adresse transmise à un autre site. */
    private static function proteger(Response $reponse): Response
    {
        $reponse->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $reponse->headers->set('Cache-Control', 'no-store, private');
        $reponse->headers->set('Referrer-Policy', 'no-referrer');

        return $reponse;
    }
}
