<?php

namespace App\Controller;

use App\Langue\Phrases;
use App\Langue\Traduisible;
use App\Messagerie\Canaux\CanalDeMessages;
use App\Messagerie\Canaux\Canaux;
use App\Messagerie\Modeles\ModeleDeMessage;
use App\Messagerie\Modeles\Modeles;
use App\Whatsapp\EnvoiRefuse;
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
        private readonly Modeles $modeles,
        private readonly Canaux $canaux,
    ) {
    }

    #[Route('/parametres/messages', name: 'parametres_messages', methods: ['GET'])]
    public function liste(): Response
    {
        $messages = [];
        foreach ($this->modeles->tous() as $code => $modele) {
            $messages[] = ['modele' => $modele, 'texte' => $this->modeles->texte($code), 'modifie' => $this->modeles->estModifie($code), 'canaux' => $this->canauxDe($modele)];
        }

        return $this->render('parametres/messages/liste.html.twig', ['messages' => $messages]);
    }

    #[Route('/parametres/messages/{code}', name: 'parametres_message', methods: ['GET', 'POST'])]
    public function modifier(string $code, Request $request): Response
    {
        $modele = $this->modele($code);
        $texte = $this->modeles->texte($code);
        $erreur = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('message_'.$code, (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $texte = $request->request->has('retablir') ? $modele->defaut : str_replace("\r\n", "\n", (string) $request->request->get('texte'));
            $erreur = $this->erreurDeTexte($modele, $texte);
            if (null === $erreur) {
                $this->modeles->enregistrer($code, $texte);
                $echecs = [];
                $faits = [];
                foreach ($this->canauxDe($modele) as $canal) {
                    try {
                        $faits[] = $canal->publier($modele, $texte);
                    } catch (EnvoiRefuse $e) {
                        $echecs[] = t('%canal% : %erreur%', ['%canal%' => $canal->libelle(), '%erreur%' => Traduisible::de($e)]);
                    }
                }
                $this->addFlash('succes', new Phrases($request->request->has('retablir') ? 'Texte de départ rétabli.' : 'Texte enregistré.', ...$faits));
                foreach ($echecs as $echec) {
                    $this->addFlash('erreur', $echec);
                }

                return $this->redirectToRoute('parametres_message', ['code' => $code]);
            }
        }

        return $this->render('parametres/messages/modifier.html.twig', [
            'modele' => $modele,
            'texte' => $texte,
            'modifie' => $texte !== $modele->defaut,
            'canaux' => $this->canauxDe($modele),
            'erreur' => $erreur,
        ], new Response(status: null === $erreur ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** Morceau de page chargé après coup : Meta peut être lent à répondre. */
    #[Route('/parametres/messages/{code}/etat/{canal}', name: 'parametres_message_etat', methods: ['GET'])]
    public function etat(string $code, string $canal): Response
    {
        $modele = $this->modele($code);

        return $this->render('parametres/messages/_etat.html.twig', [
            'modele' => $modele,
            'canal' => $this->canalDe($modele, $canal),
            'etat' => $this->canalDe($modele, $canal)->etat($modele, $this->modeles->texte($code)),
        ]);
    }

    /** Publie de nouveau le texte enregistré sur un canal (une soumission à Meta refusée ou remise à plus tard). */
    #[Route('/parametres/messages/{code}/publier/{canal}', name: 'parametres_message_publier', methods: ['POST'])]
    public function publier(string $code, string $canal, Request $request): Response
    {
        $modele = $this->modele($code);
        $leCanal = $this->canalDe($modele, $canal);
        if (!$this->isCsrfTokenValid('message_'.$code, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $texte = $this->modeles->texte($code);
        $erreur = Modeles::erreurDeTexte($modele, $texte) ?? $leCanal->erreurDeTexte($modele, $texte);
        try {
            if (null !== $erreur) {
                throw EnvoiRefuse::traduisible('%erreur%', ['%erreur%' => \is_string($erreur) ? t($erreur) : $erreur]);
            }
            $this->addFlash('succes', $leCanal->publier($modele, $texte));
        } catch (EnvoiRefuse $e) {
            $this->addFlash('erreur', t('%canal% : %erreur%', ['%canal%' => $leCanal->libelle(), '%erreur%' => Traduisible::de($e)]));
        }

        return $this->redirectToRoute('parametres_message', ['code' => $code]);
    }

    /** Les anciennes pages, sous WhatsApp. */
    #[Route('/parametres/whatsapp/modele', name: 'whatsapp_modele', methods: ['GET'])]
    #[Route('/parametres/whatsapp/modeles/{code}', name: 'whatsapp_modele_fixe', methods: ['GET'])]
    public function anciennePage(string $code = 'rappel'): Response
    {
        return $this->redirectToRoute('parametres_message', ['code' => $this->modele($code)->code], Response::HTTP_MOVED_PERMANENTLY);
    }

    private function modele(string $code): ModeleDeMessage
    {
        if (!$this->modeles->existe($code)) {
            throw $this->createNotFoundException();
        }

        return $this->modeles->modele($code);
    }

    /** @return array<string, CanalDeMessages> */
    private function canauxDe(ModeleDeMessage $modele): array
    {
        return array_filter($this->canaux->tous(), static fn (CanalDeMessages $c) => $modele->estEnvoyePar($c->code()));
    }

    private function canalDe(ModeleDeMessage $modele, string $code): CanalDeMessages
    {
        return $this->canauxDe($modele)[$code] ?? throw $this->createNotFoundException();
    }

    private function erreurDeTexte(ModeleDeMessage $modele, string $texte): string|TranslatableInterface|null
    {
        $erreur = Modeles::erreurDeTexte($modele, $texte);
        foreach ($this->canauxDe($modele) as $canal) {
            $erreur ??= $canal->erreurDeTexte($modele, $texte);
        }

        return $erreur;
    }
}
