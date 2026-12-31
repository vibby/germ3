<?php

namespace App\Controller;

use App\Entity\Personne;
use App\Langue\Traduisible;
use App\Telegram\ClientTelegram;
use App\Telegram\ReceptionTelegram;
use App\Telegram\ReglagesTelegram;
use App\Whatsapp\EnvoiRefuse;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function Symfony\Component\Translation\t;

final class TelegramController extends AbstractController
{
    public function __construct(private readonly ReglagesTelegram $reglages)
    {
    }

    /**
     * Adresse publique appelée par Telegram. Sans compte : c'est le secret,
     * convenu à l'activation et renvoyé dans chaque appel, qui protège.
     */
    #[Route('/webhook/telegram', name: 'webhook_telegram', methods: ['POST'])]
    public function recevoir(Request $request, ReceptionTelegram $reception): Response
    {
        $secret = $this->reglages->secretWebhook();
        if ('' === $secret || !hash_equals($secret, (string) $request->headers->get('X-Telegram-Bot-Api-Secret-Token'))) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }
        $notification = json_decode($request->getContent(), true);
        if (\is_array($notification)) {
            $reception->traiter($notification);
        }

        // Toujours 200 : sinon Telegram renvoie la même notification.
        return new Response('', Response::HTTP_OK);
    }

    /** Le jeton de @BotFather : germ lit le nom du bot et active la réception. */
    #[Route('/parametres/telegram', name: 'parametres_telegram', methods: ['POST'])]
    public function enregistrer(Request $request, ClientTelegram $client): Response
    {
        if (!$this->isCsrfTokenValid('telegram', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if ($request->request->getBoolean('oublier')) {
            $this->reglages->oublier();
            $this->addFlash('succes', 'Le bot Telegram est déconnecté de germ.');

            return $this->redirectToRoute('parametres', ['_fragment' => 'telegram']);
        }
        $jeton = trim((string) $request->request->get('jeton')) ?: $this->reglages->jeton();
        if ('' === $jeton) {
            $this->addFlash('erreur', 'Collez le jeton donné par @BotFather.');

            return $this->redirectToRoute('parametres', ['_fragment' => 'telegram']);
        }
        try {
            $nom = $client->nomDuBot($jeton);
            $secret = bin2hex(random_bytes(24));
            $client->activerLaReception($jeton, $this->generateUrl('webhook_telegram', [], UrlGeneratorInterface::ABSOLUTE_URL), $secret);
            $this->reglages->enregistrer($jeton, $nom, $secret);
            $this->addFlash('succes', t('Bot Telegram @%nom% relié à germ.', ['%nom%' => $nom]));
        } catch (EnvoiRefuse $e) {
            $this->addFlash('erreur', Traduisible::de($e));
        }

        return $this->redirectToRoute('parametres', ['_fragment' => 'telegram']);
    }

    /** Nouveau lien d'inscription au bot, à transmettre à la personne. */
    #[Route('/personnes/{id}/telegram', name: 'personne_telegram', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function lien(Personne $personne, Request $request, EntityManagerInterface $em, ClockInterface $horloge): Response
    {
        if (!$this->isCsrfTokenValid('personne_telegram', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->reglages->estConfigure()) {
            $this->addFlash('erreur', 'Reliez d’abord un bot Telegram dans les paramètres.');
        } elseif ($request->request->getBoolean('delier')) {
            $personne->delierTelegram();
            $em->flush();
            $this->addFlash('succes', t('Telegram n’est plus relié à %nom%.', ['%nom%' => $personne->getNomComplet()]));
        } else {
            $jeton = $personne->creerJetonTelegram($horloge->now());
            $em->flush();
            $this->addFlash('info', t('Lien Telegram de %nom%, à lui transmettre (valable 30 jours) : %lien%', ['%nom%' => $personne->getNomComplet(), '%lien%' => $this->reglages->lienDeDemarrage($jeton)]));
        }

        return $this->redirectToRoute('personne_modifier', ['id' => $personne->getId()]);
    }
}
