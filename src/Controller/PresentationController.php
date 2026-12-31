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
        // Les messages de l'assistant : le texte de départ dans la langue de la page ; un texte modifié par les
        // responsables reste tel quel (il n'existe qu'en une langue).
        $message = static fn (string $code, array $valeurs): string => $modeles->estModifie($code)
            ? $modeles->remplir($code, $valeurs)
            : $modeles->modele($code)->remplir($t($modeles->modele($code)->defaut), $valeurs);
        $site = 'germ.beauvivre.fr';
        $captures = CapturesDemo::pour($traducteur->getLocale());
        // Le centre du n-ième élément touché sur une page.
        $touche = static fn (string $page, int $n): array => ['type' => 'toucherPage', 'x' => $captures[$page]['touches'][$n][0], 'y' => $captures[$page]['touches'][$n][1]];

        return [
            [
                'titre' => $t('Tu choisis comment être prévenu'),
                'quand' => $t('Une fois'),
                'texte' => $t('Un responsable t’invite par e-mail, ou tu le demandes toi-même sur cette page. Le lien reçu ouvre tes réglages : WhatsApp, e-mail ou Telegram.'),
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
                'titre' => $t('Tu donnes tes disponibilités'),
                'quand' => $t('Un mois avant chaque trimestre'),
                'texte' => $t('L’assistant t’envoie un lien vers tes samedis du trimestre. Tu dis lesquels tu ne peux pas ; sans réponse, tu es compté disponible.'),
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'jour', 'texte' => $t('mercredi 2 décembre')],
                    ['type' => 'recu', 'texte' => $message('disponibilites', ['Camille', $t('janvier – mars 2027')]), 'boutons' => [['texte' => $t(EnvoiDesLiens::BOUTON), 'lien' => true]]],
                    ['type' => 'toucher', 'bouton' => $t(EnvoiDesLiens::BOUTON)],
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
                'titre' => $t('Tu reçois tes services du trimestre'),
                'quand' => $t('Quinze jours avant le trimestre'),
                'texte' => $t('Le planning fait, l’assistant t’envoie tes dates. Un bouton suffit pour dire que tout est bon.'),
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'jour', 'texte' => $t('jeudi 17 décembre')],
                    ['type' => 'recu', 'texte' => $message('services', ['Camille', $t('janvier – mars 2027'), $t('samedi 16 janv. (sonorisation), samedi 6 févr. (diaporama), samedi 13 mars (sonorisation)')]), 'boutons' => [['texte' => $t(EnvoiDesSabbats::BOUTON_OUI)]]],
                    ['type' => 'toucher', 'bouton' => $t(EnvoiDesSabbats::BOUTON_OUI)],
                ],
            ],
            [
                'titre' => $t('Un rappel avant chaque service'),
                'quand' => $t('Deux semaines, puis trois jours avant'),
                'texte' => $t('Tu confirmes d’un bouton. « Je ne suis plus disponible » libère la place : ton responsable est prévenu et la place est proposée aux personnes disponibles.'),
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'jour', 'texte' => $t('samedi 2 janvier')],
                    ['type' => 'recu', 'texte' => $message('rappel', ['Camille', $t('samedi 16 janv.'), $t('sonorisation')]), 'boutons' => [['texte' => $t(Reponses::BOUTON_OUI)], ['texte' => $t(Reponses::BOUTON_NON)]]],
                    ['type' => 'toucher', 'bouton' => $t(Reponses::BOUTON_OUI)],
                ],
            ],
            [
                'titre' => $t('On te demande de remplacer quelqu’un'),
                'quand' => $t('Quand une personne est empêchée'),
                'texte' => $t('Si tu es disponible ce jour-là et que tu as le rôle du poste, tu peux prendre la place. Le premier qui accepte l’a, et le planning est mis à jour.'),
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'jour', 'texte' => $t('mercredi 20 janvier')],
                    ['type' => 'recu', 'texte' => $message('remplacement', ['Camille', 'Noah', $t('sonorisation'), $t('samedi 23 janv')]), 'boutons' => [['texte' => $t(Remplacements::BOUTON_OUI)], ['texte' => $t(Remplacements::BOUTON_NON)]]],
                    ['type' => 'toucher', 'bouton' => $t(Remplacements::BOUTON_OUI)],
                    ['type' => 'recu', 'texte' => $t('Merci Camille ! C’est noté : le samedi 23 janv., tu es au poste sonorisation.')],
                ],
            ],
            [
                'titre' => $t('Tu écris à l’assistant'),
                'quand' => $t('Quand tu veux'),
                'texte' => $t('Il ne sait pas répondre, mais ton message est gardé pour les responsables. Il t’envoie deux liens : tes prochains services, où tu peux te dire indisponible, et tes réglages.'),
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'jour', 'texte' => $t('lundi 1er février')],
                    ['type' => 'ecrit', 'texte' => $t('Je serai en déplacement le 6 février, désolée !')],
                    ['type' => 'recu', 'texte' => $message('reponse_libre', []), 'liens' => [$t('Tes prochains services :').' https://'.$site.'/mes-services/…', $t('Modifier tes paramètres :').' https://'.$site.'/mon-compte/…']],
                    ['type' => 'toucherLien', 'lien' => 0],
                    ['type' => 'page', 'image' => 'services', 'hauteur' => $captures['services']['hauteur'], 'adresse' => $site.'/mes-services/…'],
                    $touche('services', 0),
                    ['type' => 'charger', 'image' => 'services-ok', 'hauteur' => $captures['services-ok']['hauteur']],
                ],
            ],
        ];
    }
}
