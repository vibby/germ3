<?php

namespace App\Controller;

use App\Confidentialite\Coordonnees;
use App\Messagerie\DemandesInscription;
use App\Messagerie\Modeles\Modeles;
use App\Planning\Cycle\EnvoiDesLiens;
use App\Planning\Cycle\EnvoiDesSabbats;
use App\Whatsapp\Remplacements;
use App\Whatsapp\Reponses;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/** Page d'accueil publique : ce qu'est l'application, pour les personnes au planning, Google et Meta. */
final class PresentationController extends AbstractController
{
    /**
     * Page publique, avec le formulaire d'inscription : une personne demande à
     * recevoir les messages du planning. La réponse est la même que l'adresse
     * soit connue ou non.
     */
    #[Route('/', name: 'presentation', methods: ['GET', 'POST'])]
    public function page(Request $request, Coordonnees $coordonnees, Modeles $modeles, DemandesInscription $demandes, RateLimiterFactory $rejoindreLimiter): Response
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
                    $erreur = 'Trop de demandes depuis cette connexion. Réessaie dans une heure.';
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
            'etapes' => self::parcours($modeles),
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
    public static function parcours(Modeles $modeles): array
    {
        $site = 'germ.beauvivre.fr';

        return [
            [
                'titre' => 'Tu choisis comment être prévenu',
                'quand' => 'Une fois',
                'texte' => 'Un responsable t’invite par e-mail, ou tu le demandes toi-même sur cette page. Le lien reçu ouvre tes réglages : WhatsApp, e-mail ou Telegram.',
                'actions' => [
                    ['type' => 'page', 'image' => 'reglages', 'hauteur' => 1352, 'adresse' => $site.'/inscription/…'],
                    ['type' => 'toucherPage', 'x' => 53, 'y' => 607],
                    ['type' => 'image', 'image' => 'reglages-1'],
                    ['type' => 'toucherPage', 'x' => 180, 'y' => 850],
                    ['type' => 'image', 'image' => 'reglages-2'],
                    ['type' => 'toucherPage', 'x' => 43, 'y' => 979],
                    ['type' => 'image', 'image' => 'reglages-rempli'],
                    ['type' => 'toucherPage', 'x' => 120, 'y' => 1056],
                    ['type' => 'charger', 'image' => 'reglages-ok', 'hauteur' => 1475],
                ],
            ],
            [
                'titre' => 'Tu donnes tes disponibilités',
                'quand' => 'Un mois avant chaque trimestre',
                'texte' => 'L’assistant t’envoie un lien vers tes samedis du trimestre. Tu dis lesquels tu ne peux pas ; sans réponse, tu es compté disponible.',
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'jour', 'texte' => 'mercredi 2 décembre'],
                    ['type' => 'recu', 'texte' => $modeles->remplir('disponibilites', ['Camille', 'janvier – mars 2027']), 'boutons' => [['texte' => EnvoiDesLiens::BOUTON, 'lien' => true]]],
                    ['type' => 'toucher', 'bouton' => EnvoiDesLiens::BOUTON],
                    ['type' => 'page', 'image' => 'dispos', 'hauteur' => 2741, 'adresse' => $site.'/disponibilites/…'],
                    ['type' => 'toucherPage', 'x' => 176, 'y' => 1207],
                    ['type' => 'image', 'image' => 'dispos-1'],
                    ['type' => 'toucherPage', 'x' => 288, 'y' => 1634],
                    ['type' => 'image', 'image' => 'dispos-2'],
                    ['type' => 'toucherPage', 'x' => 176, 'y' => 1933],
                    ['type' => 'image', 'image' => 'dispos-rempli'],
                    ['type' => 'toucherPage', 'x' => 79, 'y' => 2468],
                    ['type' => 'charger', 'image' => 'dispos-ok', 'hauteur' => 2843],
                ],
            ],
            [
                'titre' => 'Tu reçois tes services du trimestre',
                'quand' => 'Quinze jours avant le trimestre',
                'texte' => 'Le planning fait, l’assistant t’envoie tes dates. Un bouton suffit pour dire que tout est bon.',
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'jour', 'texte' => 'jeudi 17 décembre'],
                    ['type' => 'recu', 'texte' => $modeles->remplir('services', ['Camille', 'janvier – mars 2027', 'samedi 16 janv. (sonorisation), samedi 6 févr. (diaporama), samedi 13 mars (sonorisation)']), 'boutons' => [['texte' => EnvoiDesSabbats::BOUTON_OUI]]],
                    ['type' => 'toucher', 'bouton' => EnvoiDesSabbats::BOUTON_OUI],
                ],
            ],
            [
                'titre' => 'Un rappel avant chaque service',
                'quand' => 'Deux semaines, puis trois jours avant',
                'texte' => 'Tu confirmes d’un bouton. « Je ne suis plus disponible » libère la place : ton responsable est prévenu et la place est proposée aux personnes disponibles.',
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'jour', 'texte' => 'samedi 2 janvier'],
                    ['type' => 'recu', 'texte' => $modeles->remplir('rappel', ['Camille', 'samedi 16 janv.', 'sonorisation']), 'boutons' => [['texte' => Reponses::BOUTON_OUI], ['texte' => Reponses::BOUTON_NON]]],
                    ['type' => 'toucher', 'bouton' => Reponses::BOUTON_OUI],
                ],
            ],
            [
                'titre' => 'On te demande de remplacer quelqu’un',
                'quand' => 'Quand une personne est empêchée',
                'texte' => 'Si tu es disponible ce jour-là et que tu as le rôle du poste, tu peux prendre la place. Le premier qui accepte l’a, et le planning est mis à jour.',
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'jour', 'texte' => 'mercredi 20 janvier'],
                    ['type' => 'recu', 'texte' => $modeles->remplir('remplacement', ['Camille', 'Noah', 'sonorisation', 'samedi 23 janv']), 'boutons' => [['texte' => Remplacements::BOUTON_OUI], ['texte' => Remplacements::BOUTON_NON]]],
                    ['type' => 'toucher', 'bouton' => Remplacements::BOUTON_OUI],
                    ['type' => 'recu', 'texte' => 'Merci Camille ! C’est noté : le samedi 23 janv., tu es au poste sonorisation.'],
                ],
            ],
            [
                'titre' => 'Tu écris à l’assistant',
                'quand' => 'Quand tu veux',
                'texte' => 'Il ne sait pas répondre, mais ton message est gardé pour les responsables. Il t’envoie deux liens : tes prochains services, où tu peux te dire indisponible, et tes réglages.',
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'jour', 'texte' => 'lundi 1er février'],
                    ['type' => 'ecrit', 'texte' => 'Je serai en déplacement le 6 février, désolée !'],
                    ['type' => 'recu', 'texte' => $modeles->texte('reponse_libre'), 'liens' => ['Tes prochains services : https://'.$site.'/mes-services/…', 'Modifier tes paramètres : https://'.$site.'/mon-compte/…']],
                    ['type' => 'toucherLien', 'lien' => 0],
                    ['type' => 'page', 'image' => 'services', 'hauteur' => 1303, 'adresse' => $site.'/mes-services/…'],
                    ['type' => 'toucherPage', 'x' => 75, 'y' => 827],
                    ['type' => 'charger', 'image' => 'services-ok', 'hauteur' => 1393],
                ],
            ],
        ];
    }
}
