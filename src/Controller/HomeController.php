<?php

namespace App\Controller;

use App\Privacy\ContactDetails;
use App\Language\FrenchContent;
use App\Messaging\SignupRequests;
use App\Messaging\Templates\Templates;
use App\Planning\Cycle\LinkSending;
use App\Planning\Cycle\SabbathMessages;
use App\Whatsapp\Replacements;
use App\Whatsapp\Replies;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use App\Presentation\DemoScreenshots;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Page d'accueil publique : ce qu'est l'application, pour les personnes au planning, Google et Meta. */
final class HomeController extends AbstractController
{
    /**
     * Page publique, avec le formulaire d'inscription : une personne demande à
     * recevoir les messages du planning. La réponse est la même que l'adresse
     * soit connue ou non.
     */
    #[Route(['fr' => '/', 'en' => '/en', 'de' => '/de', 'es' => '/es', 'pt' => '/pt'], name: 'home', methods: ['GET', 'POST'])]
    public function page(Request $request, ContactDetails $coordinates, Templates $templates, SignupRequests $requests, RateLimiterFactory $rejoindreLimiter, TranslatorInterface $translator): Response
    {
        $input = ['prenom' => '', 'nom_de_famille' => '', 'email' => ''];
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('rejoindre', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $input = [
                'prenom' => trim((string) $request->request->get('prenom')),
                'nom_de_famille' => trim((string) $request->request->get('nom_de_famille')),
                'email' => mb_strtolower(trim((string) $request->request->get('email'))),
            ];
            $error = $requests->refusal($input['prenom'], $input['nom_de_famille'], $input['email']);
            // Champ invisible : seuls les robots le remplissent. Ils croient avoir réussi.
            $robot = '' !== (string) $request->request->get('site_web');
            if (null === $error && !$robot) {
                if (!$rejoindreLimiter->create((string) $request->getClientIp())->consume()->isAccepted()) {
                    $error = 'Too many requests from this connection. Try again in an hour.';
                } else {
                    $requests->request($input['prenom'], $input['nom_de_famille'], $input['email'], $request->getLocale());
                }
            }
            if (null === $error) {
                return $this->redirectToRoute('home', ['inscription' => 'envoyee', '_fragment' => 'rejoindre'], Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('home/page.html.twig', [
            'coordonnees' => $coordinates,
            'etapes' => self::journey($templates, $translator),
            'saisie' => $input,
            'erreur' => $error,
            'envoye' => 'envoyee' === $request->query->get('inscription'),
        ], new Response('', null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** L'ancienne page d'inscription, dont le lien a pu être partagé. */
    #[Route(['fr' => '/rejoindre', 'en' => '/en/join', 'de' => '/de/beitreten', 'es' => '/es/unirse', 'pt' => '/pt/aderir'], name: 'join', methods: ['GET'])]
    public function join(): Response
    {
        return $this->redirectToRoute('home', ['_fragment' => 'rejoindre'], Response::HTTP_MOVED_PERMANENTLY);
    }

    /**
     * Le parcours de démonstration, vu du téléphone d'une personne au planning.
     * Les textes sont ceux que l'application envoie vraiment, modifiés ou non. Les images sont
     * des captures des pages, avec des données inventées (public/images/demo) ;
     * x et y : le centre de l'élément touché, en pixels CSS d'un écran de 360 px.
     *
     * @return list<array{titre: string, quand: string, texte: string, actions: list<array<string, mixed>>}>
     */
    public static function journey(Templates $templates, TranslatorInterface $translator): array
    {
        $t = static fn (string $text, array $values = []): string => $translator->trans($text, $values);
        // The buttons of the messages are French content: translated through their key.
        $french = static fn (string $text): string => FrenchContent::translate($translator, $text);
        // Les messages de l'assistant : le texte de départ dans la langue de la page ; un texte modifié par les
        // responsables reste tel quel (il n'existe qu'en une langue).
        $message = static fn (string $code, array $values): string => $templates->isModified($code)
            ? $templates->fill($code, $values)
            : $templates->template($code)->fill(FrenchContent::translate($translator, $templates->template($code)->default), $values);
        $site = 'germ.beauvivre.fr';
        $captures = DemoScreenshots::for($translator->getLocale());
        // Le centre du n-ième élément touché sur une page.
        $pressed = static fn (string $page, int $n): array => ['type' => 'toucherPage', 'x' => $captures[$page]['touches'][$n][0], 'y' => $captures[$page]['touches'][$n][1]];

        return [
            [
                'titre' => $t('You choose how to be notified'),
                'quand' => $t('Once'),
                'texte' => $t('A coordinator invites you by e-mail, or you ask for it yourself on this page. The link you receive opens your settings: WhatsApp, e-mail or Telegram.'),
                'actions' => [
                    ['type' => 'page', 'image' => 'reglages', 'hauteur' => $captures['reglages']['hauteur'], 'adresse' => $site.'/inscription/…'],
                    $pressed('reglages', 0),
                    ['type' => 'image', 'image' => 'reglages-1'],
                    $pressed('reglages', 1),
                    ['type' => 'image', 'image' => 'reglages-2'],
                    $pressed('reglages', 2),
                    ['type' => 'image', 'image' => 'reglages-rempli'],
                    $pressed('reglages', 3),
                    ['type' => 'charger', 'image' => 'reglages-ok', 'hauteur' => $captures['reglages-ok']['hauteur']],
                ],
            ],
            [
                'titre' => $t('You give your availability'),
                'quand' => $t('One month before each quarter'),
                'texte' => $t('The assistant sends you a link to your Saturdays of the quarter. You say which ones you can’t make; without a reply, you are counted as available.'),
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'jour', 'texte' => $t('Wednesday 2 December')],
                    ['type' => 'recu', 'texte' => $message('disponibilites', ['Camille', $t('january – march 2027')]), 'boutons' => [['texte' => $french(LinkSending::BUTTON), 'lien' => true]]],
                    ['type' => 'toucher', 'bouton' => $french(LinkSending::BUTTON)],
                    ['type' => 'page', 'image' => 'dispos', 'hauteur' => $captures['dispos']['hauteur'], 'adresse' => $site.'/disponibilites/…'],
                    $pressed('dispos', 0),
                    ['type' => 'image', 'image' => 'dispos-1'],
                    $pressed('dispos', 1),
                    ['type' => 'image', 'image' => 'dispos-2'],
                    $pressed('dispos', 2),
                    ['type' => 'image', 'image' => 'dispos-rempli'],
                    $pressed('dispos', 3),
                    ['type' => 'charger', 'image' => 'dispos-ok', 'hauteur' => $captures['dispos-ok']['hauteur']],
                ],
            ],
            [
                'titre' => $t('You receive your services for the quarter'),
                'quand' => $t('Two weeks before the quarter'),
                'texte' => $t('Once the schedule is done, the assistant sends you your dates. One button is enough to say that all is well.'),
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'jour', 'texte' => $t('Thursday 17 December')],
                    ['type' => 'recu', 'texte' => $message('services', ['Camille', $t('january – march 2027'), $t('Sat 16 Jan (sound), Sat 6 Feb (slides), Sat 13 Mar (sound)')]), 'boutons' => [['texte' => $french(SabbathMessages::BUTTON_YES)]]],
                    ['type' => 'toucher', 'bouton' => $french(SabbathMessages::BUTTON_YES)],
                ],
            ],
            [
                'titre' => $t('A reminder before each service'),
                'quand' => $t('Two weeks, then three days before'),
                'texte' => $t('You confirm with a button. “I’m no longer available” frees the place: your coordinator is told and the place is offered to available people.'),
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'jour', 'texte' => $t('Saturday 2 January')],
                    ['type' => 'recu', 'texte' => $message('rappel', ['Camille', $t('Sat 16 Jan'), $t('sound')]), 'boutons' => [['texte' => $french(Replies::BUTTON_YES)], ['texte' => $french(Replies::BUTTON_NO)]]],
                    ['type' => 'toucher', 'bouton' => $french(Replies::BUTTON_YES)],
                ],
            ],
            [
                'titre' => $t('You are asked to replace someone'),
                'quand' => $t('When a person can’t make it'),
                'texte' => $t('If you are available that day and have the position’s role, you can take the place. The first to accept gets it, and the schedule is updated.'),
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'jour', 'texte' => $t('Wednesday 20 January')],
                    ['type' => 'recu', 'texte' => $message('remplacement', ['Camille', 'Noah', $t('sound'), $t('Sat 23 Jan')]), 'boutons' => [['texte' => $french(Replacements::BUTTON_YES)], ['texte' => $french(Replacements::BUTTON_NO)]]],
                    ['type' => 'toucher', 'bouton' => $french(Replacements::BUTTON_YES)],
                    ['type' => 'recu', 'texte' => $t('Thank you Camille! Noted: on Sat 23 Jan, you’re on sound.')],
                ],
            ],
            [
                'titre' => $t('You write to the assistant'),
                'quand' => $t('Whenever you like'),
                'texte' => $t('It can’t answer, but your message is kept for the coordinators. It sends you two links: your upcoming services, where you can say you’re unavailable, and your settings.'),
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'jour', 'texte' => $t('Monday 1 February')],
                    ['type' => 'ecrit', 'texte' => $t('I’ll be away on 6 February, sorry!')],
                    ['type' => 'recu', 'texte' => $message('reponse_libre', []), 'liens' => [$t('Your upcoming services:').' https://'.$site.'/mes-services/…', $t('Change your settings:').' https://'.$site.'/mon-compte/…']],
                    ['type' => 'toucherLien', 'lien' => 0],
                    ['type' => 'page', 'image' => 'services', 'hauteur' => $captures['services']['hauteur'], 'adresse' => $site.'/mes-services/…'],
                    $pressed('services', 0),
                    ['type' => 'charger', 'image' => 'services-ok', 'hauteur' => $captures['services-ok']['hauteur']],
                ],
            ],
        ];
    }
}
