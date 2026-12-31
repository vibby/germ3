<?php

namespace App\Controller;

use App\Entity\ReceivedMessage;
use App\Entity\Quarter;
use App\Language\Phrases;
use App\Language\Translatable;
use App\Planning\Sync\Synchronizer;
use App\Planning\Phone;
use App\Repository\ReceivedMessageRepository;
use App\Repository\PersonRepository;
use App\Whatsapp\WhatsappClient;
use App\Whatsapp\SendRefused;
use App\Whatsapp\UnknownSenders;
use App\Whatsapp\Reminders;
use App\Whatsapp\WhatsappSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

final class WhatsappController extends AbstractController
{
    private const MAX_MESSAGES = 100;

    public function __construct(private readonly WhatsappSettings $reglages)
    {
    }

    /** Aperçu des rappels d'un samedi, puis envoi à ceux qu'on a cochés. */
    #[Route(['fr' => '/rappels/{id}/{date}', 'en' => '/en/reminders/{id}/{date}', 'de' => '/de/erinnerungen/{id}/{date}', 'es' => '/es/recordatorios/{id}/{date}', 'pt' => '/pt/lembretes/{id}/{date}'], name: 'reminders', requirements: ['id' => '\d+', 'date' => '\d{4}-\d{2}-\d{2}'], methods: ['GET', 'POST'])]
    public function reminders(\App\Entity\Quarter $trimestre, string $date, Request $request, Reminders $rappels, ClockInterface $horloge): Response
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

                return $this->redirectToRoute('reminders', ['id' => $trimestre->getId(), 'date' => $date]);
            }
            $derniers = $request->request->all('derniers');
            $choisis = [];
            foreach ($request->request->all('personnes') as $id) {
                $choisis[(int) $id] = (int) ($derniers[$id] ?? 0);
            }
            $resultat = $rappels->send($trimestre, $date, $choisis);
            foreach ($resultat['erreurs'] as $erreur) {
                $this->addFlash('erreur', $erreur);
            }
            if ($resultat['envoyes'] > 0) {
                $this->addFlash('succes', t('%n% reminder(s) sent.', ['%n%' => $resultat['envoyes']]));
            } elseif ([] === $resultat['erreurs']) {
                $this->addFlash('erreur', 'No reminder sent: nobody is ticked, or these reminders have just gone out.');
            }

            return $this->redirectToRoute('reminders', ['id' => $trimestre->getId(), 'date' => $date]);
        }

        return $this->render('reminders/preview.html.twig', [
            'trimestre' => $trimestre,
            'date' => Synchronizer::readableDate($date, $request->getLocale()),
            'rappels' => $rappels->prepare($trimestre, $date),
            'configure' => $this->reglages->isConfigured(),
            'passe' => $passe,
        ]);
    }

    /** Les derniers messages reçus. */
    #[Route(['fr' => '/messages', 'en' => '/en/messages', 'de' => '/de/nachrichten', 'es' => '/es/mensajes', 'pt' => '/pt/mensagens'], name: 'messages', methods: ['GET'])]
    public function messages(\App\Repository\ReceivedMessageRepository $recus, UnknownSenders $inconnus, \App\Repository\PersonRepository $personnes): Response
    {
        $messages = $recus->findBy([], ['sentAt' => 'DESC', 'id' => 'DESC'], self::MAX_MESSAGES);

        return $this->render('messages/list.html.twig', [
            'messages' => $messages,
            'inconnus' => $inconnus->among($messages),
            'personnes' => $personnes->findBy([], ['name' => 'ASC']),
            'max' => self::MAX_MESSAGES,
            'whatsapp' => $this->reglages,
        ]);
    }

    /** Qui a écrit ce message ? Une nouvelle personne, ou quelqu'un de déjà connu. */
    #[Route(['fr' => '/messages/{id}/identifier', 'en' => '/en/messages/{id}/identify', 'de' => '/de/nachrichten/{id}/zuordnen', 'es' => '/es/mensajes/{id}/identificar', 'pt' => '/pt/mensagens/{id}/identificar'], name: 'message_identify', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function identify(\App\Entity\ReceivedMessage $message, Request $request, UnknownSenders $inconnus, \App\Repository\PersonRepository $personnes): Response
    {
        if (!$this->isCsrfTokenValid('message_identifier', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        try {
            if ('creer' === $request->request->get('action')) {
                $personne = $inconnus->create($message, trim((string) $request->request->get('nom')), $request->request->getBoolean('accord_whatsapp'));
                $this->addFlash('succes', t('%nom% is now in the list of people. Complete their roles and place in their record.', ['%nom%' => $personne->getName()]));
            } else {
                $personne = $personnes->find($request->request->getInt('personne')) ?? throw new \DomainException('Choose the person to link.');
                $ancien = $inconnus->associate($message, $personne);
                $this->addFlash('succes', new Phrases(
                    t('This sender is now recognised as %nom%.', ['%nom%' => $personne->getName()]),
                    null === $ancien ? null : t('Their number replaces %numero% in their record.', ['%numero%' => $ancien]),
                ));
            }
        } catch (\DomainException $e) {
            $this->addFlash('erreur', Translatable::of($e));
        }

        return $this->redirectToRoute('messages');
    }

    #[Route(['fr' => '/parametres/whatsapp/reception', 'en' => '/en/settings/whatsapp/reception', 'de' => '/de/einstellungen/whatsapp/empfang', 'es' => '/es/ajustes/whatsapp/recepcion', 'pt' => '/pt/definicoes/whatsapp/rececao'], name: 'settings_whatsapp_reception', methods: ['POST'])]
    public function reception(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp_reception', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $secret = trim((string) $request->request->get('secret'));
        if ('' === $secret ? '' === $this->reglages->appSecret() : !preg_match('/^[0-9a-f]{32}$/i', $secret)) {
            $this->addFlash('erreur', 'The Meta app secret has 32 characters: digits and letters a to f.');
        } else {
            $this->reglages->saveReception($secret);
            $this->addFlash('succes', 'Receiving saved. Copy the address and the verification token into Meta.');
        }

        return $this->redirectToRoute('settings');
    }

    #[Route(['fr' => '/parametres/whatsapp', 'en' => '/en/settings/whatsapp', 'de' => '/de/einstellungen/whatsapp', 'es' => '/es/ajustes/whatsapp', 'pt' => '/pt/definicoes/whatsapp'], name: 'settings_whatsapp', methods: ['POST'])]
    public function save(Request $request): Response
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
            '' === $jeton && '' === $this->reglages->token() => 'Enter the access token.',
            default => null,
        };
        if (null === $erreur) {
            $this->reglages->save($id, $jeton, $this->reglages->template(), $compte);
        }
        $this->addFlash(null === $erreur ? 'succes' : 'erreur', $erreur ?? 'WhatsApp settings saved. Send yourself a test message.');

        return $this->redirectToRoute('settings');
    }

    /** Demande à Meta l'état du numéro d'envoi et de son nom affiché. */
    #[Route(['fr' => '/parametres/whatsapp/numero', 'en' => '/en/settings/whatsapp/number', 'de' => '/de/einstellungen/whatsapp/nummer', 'es' => '/es/ajustes/whatsapp/numero', 'pt' => '/pt/definicoes/whatsapp/numero'], name: 'settings_whatsapp_number', methods: ['POST'])]
    public function checkNumber(Request $request, WhatsappClient $client): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp_numero', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->reglages->isConfigured()) {
            $this->addFlash('erreur', 'First fill in the access to the WhatsApp API.');
        } else {
            try {
                $numero = $client->readNumber();
                $this->addFlash($numero->canSend() ? 'succes' : ($numero->approvedNamePending() ? 'attention' : 'erreur'), $numero->summary());
            } catch (SendRefused $e) {
                $this->addFlash('erreur', Translatable::of($e));
            }
        }

        return $this->redirect($this->generateUrl('settings').'#whatsapp');
    }

    #[Route(['fr' => '/parametres/whatsapp/nom', 'en' => '/en/settings/whatsapp/name', 'de' => '/de/einstellungen/whatsapp/name', 'es' => '/es/ajustes/whatsapp/nombre', 'pt' => '/pt/definicoes/whatsapp/nome'], name: 'settings_whatsapp_name', methods: ['POST'])]
    public function templateName(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp_nom', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $modele = trim((string) $request->request->get('modele'));
        if (preg_match('/^[a-z0-9_]{1,512}$/', $modele)) {
            $this->reglages->save($this->reglages->numberId(), '', $modele, $this->reglages->accountId());
            $this->addFlash('succes', 'Reminder template saved.');
        } else {
            $this->addFlash('erreur', 'The template name is written in lower-case letters, digits and underscores.');
        }

        return $this->redirectToRoute('settings');
    }

    #[Route(['fr' => '/parametres/whatsapp/essai', 'en' => '/en/settings/whatsapp/test', 'de' => '/de/einstellungen/whatsapp/test', 'es' => '/es/ajustes/whatsapp/prueba', 'pt' => '/pt/definicoes/whatsapp/teste'], name: 'settings_whatsapp_test', methods: ['POST'])]
    public function test(Request $request, WhatsappClient $client): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp_essai', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $numero = Phone::normalize((string) $request->request->get('numero'));
        try {
            if (null === $numero) {
                throw new SendRefused('This phone number is not valid.');
            }
            if (WhatsappSettings::META_TEMPLATE === $this->reglages->template()) {
                $client->sendTemplate($numero, WhatsappSettings::META_TEMPLATE, 'en_US', []);
            } else {
                $client->sendTemplate($numero, $this->reglages->template(), WhatsappSettings::LANGUAGE, ['Camille', 'samedi 1 janv.', 'sonorisation (essai)']);
            }
            $this->addFlash('succes', 'Test message accepted by WhatsApp. It should arrive within a few seconds.');
        } catch (SendRefused $e) {
            $this->addFlash('erreur', Translatable::of($e));
        }

        return $this->redirectToRoute('settings');
    }
}
