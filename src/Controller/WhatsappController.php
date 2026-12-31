<?php

namespace App\Controller;

use App\Entity\ReceivedMessage;
use App\Entity\Quarter;
use App\Langue\Phrases;
use App\Langue\Traduisible;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Telephone;
use App\Repository\ReceivedMessageRepository;
use App\Repository\PersonRepository;
use App\Whatsapp\ClientWhatsapp;
use App\Whatsapp\EnvoiRefuse;
use App\Whatsapp\ExpediteursInconnus;
use App\Whatsapp\Rappels;
use App\Whatsapp\ReglagesWhatsapp;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

final class WhatsappController extends AbstractController
{
    private const MESSAGES_MAX = 100;

    public function __construct(private readonly ReglagesWhatsapp $reglages)
    {
    }

    /** Aperçu des rappels d'un samedi, puis envoi à ceux qu'on a cochés. */
    #[Route('/rappels/{id}/{date}', name: 'rappels', requirements: ['id' => '\d+', 'date' => '\d{4}-\d{2}-\d{2}'], methods: ['GET', 'POST'])]
    public function rappels(\App\Entity\Quarter $trimestre, string $date, Request $request, Rappels $rappels, ClockInterface $horloge): Response
    {
        if (!\in_array($date, $trimestre->getSaturdays(), true)) {
            throw $this->createNotFoundException();
        }
        $passe = $date < $horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d');
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('rappels', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            if ($passe) {
                $this->addFlash('erreur', 'This Saturday is over.');

                return $this->redirectToRoute('rappels', ['id' => $trimestre->getId(), 'date' => $date]);
            }
            $derniers = $request->request->all('derniers');
            $choisis = [];
            foreach ($request->request->all('personnes') as $id) {
                $choisis[(int) $id] = (int) ($derniers[$id] ?? 0);
            }
            $resultat = $rappels->envoyer($trimestre, $date, $choisis);
            foreach ($resultat['erreurs'] as $erreur) {
                $this->addFlash('erreur', $erreur);
            }
            if ($resultat['envoyes'] > 0) {
                $this->addFlash('succes', t('%n% reminder(s) sent.', ['%n%' => $resultat['envoyes']]));
            } elseif ([] === $resultat['erreurs']) {
                $this->addFlash('erreur', 'No reminder sent: nobody is ticked, or these reminders have just gone out.');
            }

            return $this->redirectToRoute('rappels', ['id' => $trimestre->getId(), 'date' => $date]);
        }

        return $this->render('rappels/apercu.html.twig', [
            'trimestre' => $trimestre,
            'date' => Synchroniseur::dateLisible($date, $request->getLocale()),
            'rappels' => $rappels->preparer($trimestre, $date),
            'configure' => $this->reglages->estConfigure(),
            'passe' => $passe,
        ]);
    }

    /** Les derniers messages reçus. */
    #[Route('/messages', name: 'messages', methods: ['GET'])]
    public function messages(\App\Repository\ReceivedMessageRepository $recus, ExpediteursInconnus $inconnus, \App\Repository\PersonRepository $personnes): Response
    {
        $messages = $recus->findBy([], ['sentAt' => 'DESC', 'id' => 'DESC'], self::MESSAGES_MAX);

        return $this->render('messages/liste.html.twig', [
            'messages' => $messages,
            'inconnus' => $inconnus->parmi($messages),
            'personnes' => $personnes->findBy([], ['name' => 'ASC']),
            'max' => self::MESSAGES_MAX,
            'whatsapp' => $this->reglages,
        ]);
    }

    /** Qui a écrit ce message ? Une nouvelle personne, ou quelqu'un de déjà connu. */
    #[Route('/messages/{id}/identifier', name: 'message_identifier', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function identifier(\App\Entity\ReceivedMessage $message, Request $request, ExpediteursInconnus $inconnus, \App\Repository\PersonRepository $personnes): Response
    {
        if (!$this->isCsrfTokenValid('message_identifier', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        try {
            if ('creer' === $request->request->get('action')) {
                $personne = $inconnus->creer($message, trim((string) $request->request->get('nom')), $request->request->getBoolean('accord_whatsapp'));
                $this->addFlash('succes', t('%nom% is now in the list of people. Complete their roles and place in their record.', ['%nom%' => $personne->getName()]));
            } else {
                $personne = $personnes->find($request->request->getInt('personne')) ?? throw new \DomainException('Choose the person to link.');
                $ancien = $inconnus->associer($message, $personne);
                $this->addFlash('succes', new Phrases(
                    t('This sender is now recognised as %nom%.', ['%nom%' => $personne->getName()]),
                    null === $ancien ? null : t('Their number replaces %numero% in their record.', ['%numero%' => $ancien]),
                ));
            }
        } catch (\DomainException $e) {
            $this->addFlash('erreur', Traduisible::de($e));
        }

        return $this->redirectToRoute('messages');
    }

    #[Route('/parametres/whatsapp/reception', name: 'parametres_whatsapp_reception', methods: ['POST'])]
    public function reception(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp_reception', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $secret = trim((string) $request->request->get('secret'));
        if ('' === $secret ? '' === $this->reglages->secretApplication() : !preg_match('/^[0-9a-f]{32}$/i', $secret)) {
            $this->addFlash('erreur', 'The Meta app secret has 32 characters: digits and letters a to f.');
        } else {
            $this->reglages->enregistrerReception($secret);
            $this->addFlash('succes', 'Receiving saved. Copy the address and the verification token into Meta.');
        }

        return $this->redirectToRoute('parametres');
    }

    #[Route('/parametres/whatsapp', name: 'parametres_whatsapp', methods: ['POST'])]
    public function enregistrer(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $id = trim((string) $request->request->get('id_numero'));
        $jeton = trim((string) $request->request->get('jeton'));
        $compte = trim((string) $request->request->get('id_compte'));
        $erreur = match (true) {
            !preg_match('/^\d{5,30}$/', $id) => 'The phone number ID contains only digits. It is not the phone number.',
            !preg_match('/^(\d{5,30})?$/', $compte) => 'The WhatsApp account ID contains only digits.',
            '' === $jeton && '' === $this->reglages->jeton() => 'Enter the access token.',
            default => null,
        };
        if (null === $erreur) {
            $this->reglages->enregistrer($id, $jeton, $this->reglages->modele(), $compte);
        }
        $this->addFlash(null === $erreur ? 'succes' : 'erreur', $erreur ?? 'WhatsApp settings saved. Send yourself a test message.');

        return $this->redirectToRoute('parametres');
    }

    /** Demande à Meta l'état du numéro d'envoi et de son nom affiché. */
    #[Route('/parametres/whatsapp/numero', name: 'parametres_whatsapp_numero', methods: ['POST'])]
    public function verifierLeNumero(Request $request, ClientWhatsapp $client): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp_numero', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->reglages->estConfigure()) {
            $this->addFlash('erreur', 'First fill in the access to the WhatsApp API.');
        } else {
            try {
                $numero = $client->lireNumero();
                $this->addFlash($numero->peutEnvoyer() ? 'succes' : ($numero->nomApprouveEnAttente() ? 'attention' : 'erreur'), $numero->resume());
            } catch (EnvoiRefuse $e) {
                $this->addFlash('erreur', Traduisible::de($e));
            }
        }

        return $this->redirect($this->generateUrl('parametres').'#whatsapp');
    }

    #[Route('/parametres/whatsapp/nom', name: 'parametres_whatsapp_nom', methods: ['POST'])]
    public function nomDuModele(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp_nom', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $modele = trim((string) $request->request->get('modele'));
        if (preg_match('/^[a-z0-9_]{1,512}$/', $modele)) {
            $this->reglages->enregistrer($this->reglages->idNumero(), '', $modele, $this->reglages->idCompte());
            $this->addFlash('succes', 'Reminder template saved.');
        } else {
            $this->addFlash('erreur', 'The template name is written in lower-case letters, digits and underscores.');
        }

        return $this->redirectToRoute('parametres');
    }

    #[Route('/parametres/whatsapp/essai', name: 'parametres_whatsapp_essai', methods: ['POST'])]
    public function essai(Request $request, ClientWhatsapp $client): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp_essai', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $numero = Telephone::normaliser((string) $request->request->get('numero'));
        try {
            if (null === $numero) {
                throw new EnvoiRefuse('This phone number is not valid.');
            }
            if (ReglagesWhatsapp::MODELE_DE_META === $this->reglages->modele()) {
                $client->envoyerModele($numero, ReglagesWhatsapp::MODELE_DE_META, 'en_US', []);
            } else {
                $client->envoyerModele($numero, $this->reglages->modele(), ReglagesWhatsapp::LANGUE, ['Camille', 'samedi 1 janv.', 'sonorisation (essai)']);
            }
            $this->addFlash('succes', 'Test message accepted by WhatsApp. It should arrive within a few seconds.');
        } catch (EnvoiRefuse $e) {
            $this->addFlash('erreur', Traduisible::de($e));
        }

        return $this->redirectToRoute('parametres');
    }
}
