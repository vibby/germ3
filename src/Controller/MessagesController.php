<?php

namespace App\Controller;

use App\Language\Phrases;
use App\Language\Translatable;
use App\Messaging\Channels\MessageChannel;
use App\Messaging\Channels\Channels;
use App\Messaging\Templates\MessageTemplate;
use App\Messaging\Templates\Templates;
use App\Whatsapp\SendRefused;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatableInterface;

use function Symfony\Component\Translation\t;

/**
 * Les textes des messages de l'assistant : un seul texte par message, publié
 * d'un coup sur chaque canal (WhatsApp, e-mail, Telegram…).
 */
final class MessagesController extends AbstractController
{
    public function __construct(
        private readonly Templates $modeles,
        private readonly Channels $canaux,
    ) {
    }

    #[Route(['fr' => '/parametres/messages', 'en' => '/en/settings/messages', 'de' => '/de/einstellungen/nachrichten', 'es' => '/es/ajustes/mensajes', 'pt' => '/pt/definicoes/mensagens'], name: 'settings_messages', methods: ['GET'])]
    public function list(): Response
    {
        $messages = [];
        foreach ($this->modeles->all() as $code => $modele) {
            $messages[] = ['modele' => $modele, 'texte' => $this->modeles->text($code), 'modifie' => $this->modeles->isModified($code), 'canaux' => $this->channelsOf($modele)];
        }

        return $this->render('parametres/messages/liste.html.twig', ['messages' => $messages]);
    }

    #[Route(['fr' => '/parametres/messages/{code}', 'en' => '/en/settings/messages/{code}', 'de' => '/de/einstellungen/nachrichten/{code}', 'es' => '/es/ajustes/mensajes/{code}', 'pt' => '/pt/definicoes/mensagens/{code}'], name: 'settings_message', methods: ['GET', 'POST'])]
    public function edit(string $code, Request $request): Response
    {
        $modele = $this->template($code);
        $texte = $this->modeles->text($code);
        $erreur = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('message_'.$code, (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $texte = $request->request->has('retablir') ? $modele->default : str_replace("\r\n", "\n", (string) $request->request->get('texte'));
            $erreur = $this->textError($modele, $texte);
            if (null === $erreur) {
                $this->modeles->save($code, $texte);
                $echecs = [];
                $faits = [];
                foreach ($this->channelsOf($modele) as $canal) {
                    try {
                        $faits[] = $canal->publish($modele, $texte);
                    } catch (SendRefused $e) {
                        $echecs[] = t('%canal%: %erreur%', ['%canal%' => $canal->label(), '%erreur%' => Translatable::of($e)]);
                    }
                }
                $this->addFlash('succes', new Phrases($request->request->has('retablir') ? 'Original text restored.' : 'Text saved.', ...$faits));
                foreach ($echecs as $echec) {
                    $this->addFlash('erreur', $echec);
                }

                return $this->redirectToRoute('settings_message', ['code' => $code]);
            }
        }

        return $this->render('parametres/messages/modifier.html.twig', [
            'modele' => $modele,
            'texte' => $texte,
            'modifie' => $texte !== $modele->default,
            'canaux' => $this->channelsOf($modele),
            'erreur' => $erreur,
        ], new Response(status: null === $erreur ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** Morceau de page chargé après coup : Meta peut être lent à répondre. */
    #[Route(['fr' => '/parametres/messages/{code}/etat/{canal}', 'en' => '/en/settings/messages/{code}/status/{canal}', 'de' => '/de/einstellungen/nachrichten/{code}/status/{canal}', 'es' => '/es/ajustes/mensajes/{code}/estado/{canal}', 'pt' => '/pt/definicoes/mensagens/{code}/estado/{canal}'], name: 'settings_message_status', methods: ['GET'])]
    public function status(string $code, string $canal): Response
    {
        $modele = $this->template($code);

        return $this->render('parametres/messages/_etat.html.twig', [
            'modele' => $modele,
            'canal' => $this->channelOf($modele, $canal),
            'etat' => $this->channelOf($modele, $canal)->status($modele, $this->modeles->text($code)),
        ]);
    }

    /** Publie de nouveau le texte enregistré sur un canal (une soumission à Meta refusée ou remise à plus tard). */
    #[Route(['fr' => '/parametres/messages/{code}/publier/{canal}', 'en' => '/en/settings/messages/{code}/publish/{canal}', 'de' => '/de/einstellungen/nachrichten/{code}/veroeffentlichen/{canal}', 'es' => '/es/ajustes/mensajes/{code}/publicar/{canal}', 'pt' => '/pt/definicoes/mensagens/{code}/publicar/{canal}'], name: 'settings_message_publish', methods: ['POST'])]
    public function publish(string $code, string $canal, Request $request): Response
    {
        $modele = $this->template($code);
        $leCanal = $this->channelOf($modele, $canal);
        if (!$this->isCsrfTokenValid('message_'.$code, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $texte = $this->modeles->text($code);
        $erreur = Templates::textError($modele, $texte) ?? $leCanal->textError($modele, $texte);
        try {
            if (null !== $erreur) {
                throw SendRefused::translatable('%erreur%', ['%erreur%' => \is_string($erreur) ? t($erreur) : $erreur]);
            }
            $this->addFlash('succes', $leCanal->publish($modele, $texte));
        } catch (SendRefused $e) {
            $this->addFlash('erreur', t('%canal%: %erreur%', ['%canal%' => $leCanal->label(), '%erreur%' => Translatable::of($e)]));
        }

        return $this->redirectToRoute('settings_message', ['code' => $code]);
    }

    /** Les anciennes pages, sous WhatsApp. */
    #[Route(['fr' => '/parametres/whatsapp/modele', 'en' => '/en/settings/whatsapp/template', 'de' => '/de/einstellungen/whatsapp/vorlage', 'es' => '/es/ajustes/whatsapp/plantilla', 'pt' => '/pt/definicoes/whatsapp/modelo'], name: 'legacy_whatsapp_template', methods: ['GET'])]
    #[Route(['fr' => '/parametres/whatsapp/modeles/{code}', 'en' => '/en/settings/whatsapp/templates/{code}', 'de' => '/de/einstellungen/whatsapp/vorlagen/{code}', 'es' => '/es/ajustes/whatsapp/plantillas/{code}', 'pt' => '/pt/definicoes/whatsapp/modelos/{code}'], name: 'legacy_whatsapp_fixed_template', methods: ['GET'])]
    public function oldPage(string $code = 'rappel'): Response
    {
        return $this->redirectToRoute('settings_message', ['code' => $this->template($code)->code], Response::HTTP_MOVED_PERMANENTLY);
    }

    private function template(string $code): MessageTemplate
    {
        if (!$this->modeles->exists($code)) {
            throw $this->createNotFoundException();
        }

        return $this->modeles->template($code);
    }

    /** @return array<string, MessageChannel> */
    private function channelsOf(MessageTemplate $modele): array
    {
        return array_filter($this->canaux->all(), static fn (MessageChannel $c) => $modele->isSentBy($c->code()));
    }

    private function channelOf(MessageTemplate $modele, string $code): MessageChannel
    {
        return $this->channelsOf($modele)[$code] ?? throw $this->createNotFoundException();
    }

    private function textError(MessageTemplate $modele, string $texte): string|TranslatableInterface|null
    {
        $erreur = Templates::textError($modele, $texte);
        foreach ($this->channelsOf($modele) as $canal) {
            $erreur ??= $canal->textError($modele, $texte);
        }

        return $erreur;
    }
}
