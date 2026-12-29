<?php

namespace App\Controller;

use App\Confidentialite\Coordonnees;
use App\Messagerie\EspacePersonnel;
use App\Planning\Cycle\EnvoiDesLiens;
use App\Planning\Cycle\EnvoiDesSabbats;
use App\Whatsapp\Rappels;
use App\Whatsapp\Remplacements;
use App\Whatsapp\Reponses;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Page d'accueil publique : ce qu'est l'application, pour les personnes au planning, Google et Meta. */
final class PresentationController extends AbstractController
{
    #[Route('/', name: 'presentation', methods: ['GET'])]
    public function page(Coordonnees $coordonnees): Response
    {
        return $this->render('presentation/page.html.twig', [
            'coordonnees' => $coordonnees,
            'etapes' => self::parcours(),
        ]);
    }

    /**
     * Le parcours de démonstration, vu du téléphone d'une personne au planning.
     * Les textes sont ceux que l'application envoie vraiment. Les images sont
     * des captures des pages, avec des données inventées (public/images/demo) ;
     * x et y : le centre de l'élément touché, en pixels CSS d'un écran de 360 px.
     *
     * @return list<array{titre: string, quand: string, texte: string, actions: list<array<string, mixed>>}>
     */
    public static function parcours(): array
    {
        $remplir = static fn (string $texte, array $valeurs) => strtr($texte, array_combine(array_map(static fn (int $i) => '{{'.$i.'}}', range(1, \count($valeurs))), $valeurs));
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
                    ['type' => 'recu', 'texte' => $remplir(EnvoiDesLiens::TEXTE, ['Camille', 'janvier – mars 2027']), 'boutons' => [['texte' => EnvoiDesLiens::BOUTON, 'lien' => true]]],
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
                    ['type' => 'recu', 'texte' => $remplir(EnvoiDesSabbats::TEXTE, ['Camille', 'janvier – mars 2027', 'samedi 16 janv. (sonorisation), samedi 6 févr. (diaporama), samedi 13 mars (sonorisation)']), 'boutons' => [['texte' => EnvoiDesSabbats::BOUTON_OUI]]],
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
                    ['type' => 'recu', 'texte' => $remplir(Rappels::TEXTE, ['Camille', 'samedi 16 janv.', 'sonorisation']), 'boutons' => [['texte' => Reponses::BOUTON_OUI], ['texte' => Reponses::BOUTON_NON]]],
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
                    ['type' => 'recu', 'texte' => $remplir(Remplacements::TEXTE, ['Camille', 'Noah', 'sonorisation', 'samedi 23 janv']), 'boutons' => [['texte' => Remplacements::BOUTON_OUI], ['texte' => Remplacements::BOUTON_NON]]],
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
                    ['type' => 'recu', 'texte' => EspacePersonnel::TEXTE, 'liens' => ['Mes prochains services : https://'.$site.'/mes-services/…', 'Modifier mes réglages : https://'.$site.'/mon-compte/…']],
                    ['type' => 'toucherLien', 'lien' => 0],
                    ['type' => 'page', 'image' => 'services', 'hauteur' => 1303, 'adresse' => $site.'/mes-services/…'],
                    ['type' => 'toucherPage', 'x' => 75, 'y' => 827],
                    ['type' => 'charger', 'image' => 'services-ok', 'hauteur' => 1393],
                ],
            ],
        ];
    }
}
