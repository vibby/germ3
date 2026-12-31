<?php

namespace App\Controller;

use App\Confidentialite\Coordonnees;
use App\Langue\ContenuFrancais;
use App\Messagerie\DemandesInscription;
use App\Messagerie\Modeles\Modeles;
use App\Planning\Cycle\EnvoiDesLiens;
use App\Planning\Cycle\EnvoiDesSabbats;
use App\Whatsapp\Remplacements;
use App\Whatsapp\Reponses;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use App\Presentation\CapturesDemo;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Page d'accueil publique : ce qu'est l'application, pour les personnes au planning, Google et Meta. */
final class PresentationController extends AbstractController
{
    /**
     * Page publique, avec le formulaire d'inscription : une personne demande à
     * recevoir les messages du planning. La réponse est la même que l'adresse
     * soit connue ou non.
     */
    #[Route('/', name: 'presentation', methods: ['GET', 'POST'])]
    public function page(Request $request, Coordonnees $coordonnees, Modeles $modeles, DemandesInscription $demandes, RateLimiterFactory $rejoindreLimiter, TranslatorInterface $traducteur): Response
    {
        $saisie = ['prenom' => '', 'nom_de_famille' => '', 'email' => ''];
        $erreur = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('rejoindre', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $saisie = [
                'prenom' => trim((string) $request->request->get('prenom')),
                'nom_de_famille' => trim((string) $request->request->get('nom_de_famille')),
                'email' => mb_strtolower(trim((string) $request->request->get('email'))),
            ];
            $erreur = $demandes->refus($saisie['prenom'], $saisie['nom_de_famille'], $saisie['email']);
            // Champ invisible : seuls les robots le remplissent. Ils croient avoir réussi.
            $robot = '' !== (string) $request->request->get('site_web');
            if (null === $erreur && !$robot) {
                if (!$rejoindreLimiter->create((string) $request->getClientIp())->consume()->isAccepted()) {
                    $erreur = 'Too many requests from this connection. Try again in an hour.';
                } else {
                    $demandes->demander($saisie['prenom'], $saisie['nom_de_famille'], $saisie['email'], $request->getLocale());
                }
            }
            if (null === $erreur) {
                return $this->redirectToRoute('presentation', ['inscription' => 'envoyee', '_fragment' => 'rejoindre'], Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('presentation/page.html.twig', [
            'coordonnees' => $coordonnees,
            'etapes' => self::parcours($modeles, $traducteur),
            'saisie' => $saisie,
            'erreur' => $erreur,
            'envoye' => 'envoyee' === $request->query->get('inscription'),
        ], new Response('', null === $erreur ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** L'ancienne page d'inscription, dont le lien a pu être partagé. */
    #[Route('/rejoindre', name: 'rejoindre', methods: ['GET'])]
    public function rejoindre(): Response
    {
        return $this->redirectToRoute('presentation', ['_fragment' => 'rejoindre'], Response::HTTP_MOVED_PERMANENTLY);
    }

    /**
     * Le parcours de démonstration, vu du téléphone d'une personne au planning.
     * Les textes sont ceux que l'application envoie vraiment, modifiés ou non. Les images sont
     * des captures des pages, avec des données inventées (public/images/demo) ;
     * x et y : le centre de l'élément touché, en pixels CSS d'un écran de 360 px.
     *
     * @return list<array{titre: string, quand: string, texte: string, actions: list<array<string, mixed>>}>
     */
    public static function parcours(Modeles $modeles, TranslatorInterface $traducteur): array
    {
        $t = static fn (string $texte, array $valeurs = []): string => $traducteur->trans($texte, $valeurs);
        // The buttons of the messages are French content: translated through their key.
        $francais = static fn (string $texte): string => ContenuFrancais::traduire($traducteur, $texte);
        // Les messages de l'assistant : le texte de départ dans la langue de la page ; un texte modifié par les
        // responsables reste tel quel (il n'existe qu'en une langue).
        $message = static fn (string $code, array $valeurs): string => $modeles->estModifie($code)
            ? $modeles->remplir($code, $valeurs)
            : $modeles->modele($code)->remplir(ContenuFrancais::traduire($traducteur, $modeles->modele($code)->defaut), $valeurs);
        $site = 'germ.beauvivre.fr';
        $captures = CapturesDemo::pour($traducteur->getLocale());
        // Le centre du n-ième élément touché sur une page.
        $touche = static fn (string $page, int $n): array => ['type' => 'toucherPage', 'x' => $captures[$page]['touches'][$n][0], 'y' => $captures[$page]['touches'][$n][1]];

        return [
            [
                'titre' => $t('You choose how to be notified'),
                'quand' => $t('Once'),
                'texte' => $t('A coordinator invites you by e-mail, or you ask for it yourself on this page. The link you receive opens your settings: WhatsApp, e-mail or Telegram.'),
                'actions' => [
                    ['type' => 'page', 'image' => 'reglages', 'hauteur' => $captures['reglages']['hauteur'], 'adresse' => $site.'/inscription/…'],
                    $touche('reglages', 0),
                    ['type' => 'image', 'image' => 'reglages-1'],
                    $touche('reglages', 1),
                    ['type' => 'image', 'image' => 'reglages-2'],
                    $touche('reglages', 2),
                    ['type' => 'image', 'image' => 'reglages-rempli'],
                    $touche('reglages', 3),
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
                    ['type' => 'recu', 'texte' => $message('disponibilites', ['Camille', $t('january – march 2027')]), 'boutons' => [['texte' => $francais(EnvoiDesLiens::BOUTON), 'lien' => true]]],
                    ['type' => 'toucher', 'bouton' => $francais(EnvoiDesLiens::BOUTON)],
                    ['type' => 'page', 'image' => 'dispos', 'hauteur' => $captures['dispos']['hauteur'], 'adresse' => $site.'/disponibilites/…'],
                    $touche('dispos', 0),
                    ['type' => 'image', 'image' => 'dispos-1'],
                    $touche('dispos', 1),
                    ['type' => 'image', 'image' => 'dispos-2'],
                    $touche('dispos', 2),
                    ['type' => 'image', 'image' => 'dispos-rempli'],
                    $touche('dispos', 3),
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
                    ['type' => 'recu', 'texte' => $message('services', ['Camille', $t('january – march 2027'), $t('Sat 16 Jan (sound), Sat 6 Feb (slides), Sat 13 Mar (sound)')]), 'boutons' => [['texte' => $francais(EnvoiDesSabbats::BOUTON_OUI)]]],
                    ['type' => 'toucher', 'bouton' => $francais(EnvoiDesSabbats::BOUTON_OUI)],
                ],
            ],
            [
                'titre' => $t('A reminder before each service'),
                'quand' => $t('Two weeks, then three days before'),
                'texte' => $t('You confirm with a button. “I’m no longer available” frees the place: your coordinator is told and the place is offered to available people.'),
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'jour', 'texte' => $t('Saturday 2 January')],
                    ['type' => 'recu', 'texte' => $message('rappel', ['Camille', $t('Sat 16 Jan'), $t('sound')]), 'boutons' => [['texte' => $francais(Reponses::BOUTON_OUI)], ['texte' => $francais(Reponses::BOUTON_NON)]]],
                    ['type' => 'toucher', 'bouton' => $francais(Reponses::BOUTON_OUI)],
                ],
            ],
            [
                'titre' => $t('You are asked to replace someone'),
                'quand' => $t('When a person can’t make it'),
                'texte' => $t('If you are available that day and have the position’s role, you can take the place. The first to accept gets it, and the schedule is updated.'),
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'jour', 'texte' => $t('Wednesday 20 January')],
                    ['type' => 'recu', 'texte' => $message('remplacement', ['Camille', 'Noah', $t('sound'), $t('Sat 23 Jan')]), 'boutons' => [['texte' => $francais(Remplacements::BOUTON_OUI)], ['texte' => $francais(Remplacements::BOUTON_NON)]]],
                    ['type' => 'toucher', 'bouton' => $francais(Remplacements::BOUTON_OUI)],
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
                    $touche('services', 0),
                    ['type' => 'charger', 'image' => 'services-ok', 'hauteur' => $captures['services-ok']['hauteur']],
                ],
            ],
        ];
    }
}
