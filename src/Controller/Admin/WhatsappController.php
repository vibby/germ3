<?php

namespace App\Controller\Admin;

use App\Entity\Quarter;
use App\Entity\ReceivedMessage;
use App\Language\Phrases;
use App\Language\Translatable;
use App\Planning\Phone;
use App\Planning\Sync\Synchronizer;
use App\Repository\PersonRepository;
use App\Repository\ReceivedMessageRepository;
use App\Support\Values;
use App\Whatsapp\Reminders;
use App\Whatsapp\SendRefused;
use App\Whatsapp\UnknownSenders;
use App\Whatsapp\WhatsappClient;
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

    public function __construct(private readonly WhatsappSettings $settings)
    {
    }

    /** Preview of a Saturday's reminders, then sending to those ticked. */
    #[Route(['fr' => '/fr/rappels/{id}/{date}', 'en' => '/en/reminders/{id}/{date}', 'de' => '/de/erinnerungen/{id}/{date}', 'es' => '/es/recordatorios/{id}/{date}', 'pt' => '/pt/lembretes/{id}/{date}'], name: 'reminders', requirements: ['id' => '\d+', 'date' => '\d{4}-\d{2}-\d{2}'], methods: ['GET', 'POST'])]
    public function reminders(Quarter $quarter, string $date, Request $request, Reminders $reminders, ClockInterface $clock): Response
    {
        if (!\in_array($date, $quarter->getSaturdays(), true)) {
            throw $this->createNotFoundException();
        }
        $past = $date < $clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d');
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('reminders', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            if ($past) {
                $this->addFlash('error', 'This Saturday is over.');

                return $this->redirectToRoute('reminders', ['id' => $quarter->getId(), 'date' => $date]);
            }
            $latest = $request->request->all('latest');
            $chosen = [];
            foreach ($request->request->all('people') as $id) {
                $id = Values::int([$id], 0);
                $chosen[$id] = Values::int($latest, $id);
            }
            $result = $reminders->send($quarter, $date, $chosen);
            foreach ($result['errors'] as $error) {
                $this->addFlash('error', $error);
            }
            if ($result['sent'] > 0) {
                $this->addFlash('success', t('%n% reminder(s) sent.', ['%n%' => $result['sent']]));
            } elseif ([] === $result['errors']) {
                $this->addFlash('error', 'No reminder sent: nobody is ticked, or these reminders have just gone out.');
            }

            return $this->redirectToRoute('reminders', ['id' => $quarter->getId(), 'date' => $date]);
        }

        return $this->render('reminders/preview.html.twig', [
            'quarter' => $quarter,
            'date' => Synchronizer::readableDate($date, $request->getLocale()),
            'reminders' => $reminders->preparedOne($quarter, $date),
            'configure' => $this->settings->isConfigured(),
            'past' => $past,
        ]);
    }

    /** The last messages received. */
    #[Route(['fr' => '/fr/messages', 'en' => '/en/messages', 'de' => '/de/nachrichten', 'es' => '/es/mensajes', 'pt' => '/pt/mensagens'], name: 'messages', methods: ['GET'])]
    public function messages(ReceivedMessageRepository $receivedOnes, UnknownSenders $unknown, PersonRepository $people): Response
    {
        $messages = $receivedOnes->findBy([], ['sentAt' => 'DESC', 'id' => 'DESC'], self::MAX_MESSAGES);

        return $this->render('messages/list.html.twig', [
            'messages' => $messages,
            'unknowns' => $unknown->among($messages),
            'people' => $people->findBy([], ['name' => 'ASC']),
            'max' => self::MAX_MESSAGES,
            'whatsapp' => $this->settings,
        ]);
    }

    /** Who wrote this message? A new person, or someone already known. */
    #[Route(['fr' => '/fr/messages/{id}/identifier', 'en' => '/en/messages/{id}/identify', 'de' => '/de/nachrichten/{id}/zuordnen', 'es' => '/es/mensajes/{id}/identificar', 'pt' => '/pt/mensagens/{id}/identificar'], name: 'message_identify', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function identify(ReceivedMessage $message, Request $request, UnknownSenders $unknown, PersonRepository $people): Response
    {
        if (!$this->isCsrfTokenValid('message_identify', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        try {
            if ('creer' === $request->request->get('action')) {
                $person = $unknown->create($message, trim((string) $request->request->get('name')), $request->request->getBoolean('whatsapp_consent'));
                $this->addFlash('success', t('%name% is now in the list of people. Complete their roles and place in their record.', ['%name%' => $person->getName()]));
            } else {
                $person = $people->find($request->request->getInt('person')) ?? throw new \DomainException('Choose the person to link.');
                $old = $unknown->associate($message, $person);
                $this->addFlash('success', new Phrases(
                    t('This sender is now recognised as %name%.', ['%name%' => $person->getName()]),
                    null === $old ? null : t('Their number replaces %phone_number% in their record.', ['%phone_number%' => $old]),
                ));
            }
        } catch (\DomainException $e) {
            $this->addFlash('error', Translatable::of($e));
        }

        return $this->redirectToRoute('messages');
    }

    #[Route(['fr' => '/fr/parametres/whatsapp/reception', 'en' => '/en/settings/whatsapp/reception', 'de' => '/de/einstellungen/whatsapp/empfang', 'es' => '/es/ajustes/whatsapp/recepcion', 'pt' => '/pt/definicoes/whatsapp/rececao'], name: 'settings_whatsapp_reception', methods: ['POST'])]
    public function receiving(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp_receiving', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $secret = trim((string) $request->request->get('secret'));
        if ('' === $secret ? '' === $this->settings->appSecret() : !preg_match('/^[0-9a-f]{32}$/i', $secret)) {
            $this->addFlash('error', 'The Meta app secret has 32 characters: digits and letters a to f.');
        } else {
            $this->settings->saveReception($secret);
            $this->addFlash('success', 'Receiving saved. Copy the address and the verification token into Meta.');
        }

        return $this->redirectToRoute('settings');
    }

    #[Route(['fr' => '/fr/parametres/whatsapp', 'en' => '/en/settings/whatsapp', 'de' => '/de/einstellungen/whatsapp', 'es' => '/es/ajustes/whatsapp', 'pt' => '/pt/definicoes/whatsapp'], name: 'settings_whatsapp', methods: ['POST'])]
    public function save(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $id = trim((string) $request->request->get('number_id'));
        $token = trim((string) $request->request->get('token'));
        $tally = trim((string) $request->request->get('account_id'));
        $error = match (true) {
            !preg_match('/^\d{5,30}$/', $id) => 'The phone number ID contains only digits. It is not the phone number.',
            !preg_match('/^(\d{5,30})?$/', $tally) => 'The WhatsApp account ID contains only digits.',
            '' === $token && '' === $this->settings->token() => 'Enter the access token.',
            default => null,
        };
        if (null === $error) {
            $this->settings->save($id, $token, $this->settings->template(), $tally);
        }
        $this->addFlash(null === $error ? 'success' : 'error', $error ?? 'WhatsApp settings saved. Send yourself a test message.');

        return $this->redirectToRoute('settings');
    }

    /** Asks Meta for the state of the sending number and of its display name. */
    #[Route(['fr' => '/fr/parametres/whatsapp/numero', 'en' => '/en/settings/whatsapp/number', 'de' => '/de/einstellungen/whatsapp/nummer', 'es' => '/es/ajustes/whatsapp/numero', 'pt' => '/pt/definicoes/whatsapp/numero'], name: 'settings_whatsapp_number', methods: ['POST'])]
    public function checkNumber(Request $request, WhatsappClient $client): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp_number', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->settings->isConfigured()) {
            $this->addFlash('error', 'First fill in the access to the WhatsApp API.');
        } else {
            try {
                $number = $client->readNumber();
                $this->addFlash($number->canSend() ? 'success' : ($number->approvedNamePending() ? 'warning' : 'error'), $number->summary());
            } catch (SendRefused $e) {
                $this->addFlash('error', Translatable::of($e));
            }
        }

        return $this->redirect($this->generateUrl('settings').'#whatsapp');
    }

    #[Route(['fr' => '/fr/parametres/whatsapp/nom', 'en' => '/en/settings/whatsapp/name', 'de' => '/de/einstellungen/whatsapp/name', 'es' => '/es/ajustes/whatsapp/nombre', 'pt' => '/pt/definicoes/whatsapp/nome'], name: 'settings_whatsapp_name', methods: ['POST'])]
    public function templateName(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp_name', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $template = trim((string) $request->request->get('template'));
        if (preg_match('/^[a-z0-9_]{1,512}$/', $template)) {
            $this->settings->save($this->settings->numberId(), '', $template, $this->settings->accountId());
            $this->addFlash('success', 'Reminder template saved.');
        } else {
            $this->addFlash('error', 'The template name is written in lower-case letters, digits and underscores.');
        }

        return $this->redirectToRoute('settings');
    }

    #[Route(['fr' => '/fr/parametres/whatsapp/essai', 'en' => '/en/settings/whatsapp/test', 'de' => '/de/einstellungen/whatsapp/test', 'es' => '/es/ajustes/whatsapp/prueba', 'pt' => '/pt/definicoes/whatsapp/teste'], name: 'settings_whatsapp_test', methods: ['POST'])]
    public function test(Request $request, WhatsappClient $client): Response
    {
        if (!$this->isCsrfTokenValid('whatsapp_test', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $number = Phone::normalize((string) $request->request->get('number'));
        try {
            if (null === $number) {
                throw new SendRefused('This phone number is not valid.');
            }
            if (WhatsappSettings::META_TEMPLATE === $this->settings->template()) {
                $client->sendTemplate($number, WhatsappSettings::META_TEMPLATE, 'en_US', []);
            } else {
                $client->sendTemplate($number, $this->settings->template(), WhatsappSettings::LANGUAGE, ['Camille', 'samedi 1 janv.', 'sonorisation (essai)']);
            }
            $this->addFlash('success', 'Test message accepted by WhatsApp. It should arrive within a few seconds.');
        } catch (SendRefused $e) {
            $this->addFlash('error', Translatable::of($e));
        }

        return $this->redirectToRoute('settings');
    }
}
