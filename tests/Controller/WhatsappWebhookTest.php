<?php

namespace App\Tests\Controller;

use App\Entity\Alert;
use App\Entity\Assignment;
use App\Entity\Duty;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Entity\ReceivedMessage;
use App\Entity\SentMessage;
use App\Planning\Status;
use App\Settings\Settings;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\FakeWhatsapp;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use App\Whatsapp\WhatsappSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class WhatsappWebhookTest extends WebTestCase
{
    use EmptyDatabase;
    use Login;
    use ClockSensitiveTrait;

    private const SECRET = '0123456789abcdef0123456789abcdef';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        // Sans compte, comme Meta.
        $this->client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        $iris = new Person('IRIS');
        $iris->setPhone('+33639980001');
        $this->em->persist($iris);
        $this->em->flush();
        static::getContainer()->get('cache.rate_limiter')->clear();
        static::getContainer()->get('cache.app')->clear();
        static::getContainer()->get(FakeWhatsapp::class)->texts = [];
    }

    private function configure(): string
    {
        $settings = static::getContainer()->get(WhatsappSettings::class);
        $settings->saveReception(self::SECRET);

        return $settings->verifyToken();
    }

    /** @param array<mixed> $value */
    private function notifier(array $value, ?string $secret = self::SECRET, string $field = 'messages'): int
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => $field, 'value' => $value]]]]], \JSON_THROW_ON_ERROR);
        $headers = null === $secret ? [] : ['HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret)];
        $this->client->request('POST', '/webhook/whatsapp', server: ['CONTENT_TYPE' => 'application/json'] + $headers, content: $body);

        return $this->client->getResponse()->getStatusCode();
    }

    /** @return array{contacts: list<array<string, mixed>>, messages: list<array<string, mixed>>} */
    private static function translatableText(string $id, string $text, ?string $number = '33639980001'): array
    {
        return [
            'contacts' => [['profile' => ['name' => 'Iris W'], 'user_id' => 'FR.1'] + (null === $number ? [] : ['wa_id' => $number])],
            'messages' => [['id' => $id, 'from_user_id' => 'FR.1', 'timestamp' => '1798131600', 'type' => 'text', 'text' => ['body' => $text]] + (null === $number ? [] : ['from' => $number])],
        ];
    }

    /** @return list<ReceivedMessage> */
    private function receivedOnes(): array
    {
        $this->em->clear();

        return $this->em->getRepository(ReceivedMessage::class)->findBy([], ['id' => 'ASC']);
    }

    public function testMetasAnswerOnALanguageIsAnAlert(): void
    {
        $this->configure();
        $event = fn (string $event, string $language, string $name = \App\Planning\Cycle\LinkSending::TEMPLATE, string $reason = 'NONE') => $this->notifier(
            ['event' => $event, 'message_template_id' => 12, 'message_template_name' => $name, 'message_template_language' => $language, 'reason' => $reason],
            field: 'message_template_status_update',
        );

        self::assertSame(200, $event('APPROVED', 'de'));
        self::assertSame(200, $event('REJECTED', 'pt_PT', reason: 'INCORRECT_CATEGORY'));
        // Under review, another template of the account, a language germ does not send: nothing to say.
        $event('PENDING', 'es');
        $event('APPROVED', 'en', 'un_autre_modele');
        $event('APPROVED', 'it');

        $alerts = $this->em->getRepository(Alert::class)->findBy([], ['id' => 'ASC']);
        self::assertSame([
            '« Lien des disponibilités », version en allemand : approuvée par Meta. WhatsApp l’envoie désormais dans cette langue.',
            '« Lien des disponibilités », version en portugais : refusée par Meta (raison : INCORRECT_CATEGORY). Corrigez le texte dans son onglet de langue et enregistrez-le à nouveau.',
        ], array_map(fn (Alert $a) => $a->getMessage(), $alerts));
        self::assertNull($alerts[0]->getQuarter());
        self::assertSame('“Availability link”, German version: approved by Meta. WhatsApp now sends it in this language.', static::getContainer()->get(\App\Planning\Alerts::class)->of($alerts[0], 'en'));
    }

    public function testAddressVerification(): void
    {
        $address = '/webhook/whatsapp?hub.mode=subscribe&hub.challenge=1158201444&hub.verify_token=';
        $this->client->request('GET', $address);
        self::assertResponseStatusCodeSame(403, 'Rien n’est configuré : un jeton vide ne passe pas.');

        $token = $this->configure();
        $this->client->request('GET', $address.'faux');
        self::assertResponseStatusCodeSame(403);
        self::assertSame('', $this->client->getResponse()->getContent());

        $this->client->request('GET', $address.$token);
        self::assertResponseIsSuccessful();
        self::assertSame('1158201444', $this->client->getResponse()->getContent());
        self::assertResponseHeaderSame('Content-Type', 'text/plain; charset=utf-8');
    }

    public function testRefusesWhatIsNotSignedByMeta(): void
    {
        self::assertSame(403, $this->notifier(self::translatableText('a', 'x'), ''), 'Aucun secret configuré.');
        $this->configure();
        self::assertSame(403, $this->notifier(self::translatableText('a', 'x'), null));
        self::assertSame(403, $this->notifier(self::translatableText('a', 'x'), 'autre'));
        self::assertSame([], $this->receivedOnes());
    }

    public function testSavesAMessageOnlyOnce(): void
    {
        $this->configure();
        self::assertSame(200, $this->notifier(self::translatableText('wamid.1', 'Je ne peux pas samedi 😕')));
        self::assertSame(200, $this->notifier(self::translatableText('wamid.1', 'Je ne peux pas samedi 😕')));

        $receivedOnes = $this->receivedOnes();
        self::assertCount(1, $receivedOnes);
        self::assertSame('IRIS', Given::found($receivedOnes[0]->getPerson())->getName());
        self::assertSame('Je ne peux pas samedi 😕', $receivedOnes[0]->getText());
        self::assertSame(1798131600, $receivedOnes[0]->getSentAt()->getTimestamp());

        $this->client->request('GET', '/fr/messages');
        self::assertResponseRedirects('/fr/connexion');
        self::connect($this->client);
        $this->client->request('GET', '/fr/messages');
        self::assertSelectorTextContains('article', 'Je ne peux pas samedi');
        self::assertSelectorTextContains('article', 'Iris');
    }

    public function testAMessageNotUnderstoodGetsTheGenericMessage(): void
    {
        $this->configure();
        $whatsapp = static::getContainer()->get(FakeWhatsapp::class);
        $this->notifier(self::translatableText('wamid.1', 'Bonjour'));
        $this->notifier(self::translatableText('wamid.1', 'Bonjour'));
        self::assertCount(1, $whatsapp->texts, 'Une seule fois, même si Meta renvoie la notification.');
        self::assertStringStartsWith(\App\Messaging\PersonalSpace::TEXT, $whatsapp->texts[0][1]);
        self::assertStringNotContainsString('Oui', $whatsapp->texts[0][1]);
        self::assertStringContainsString('Tes prochains services : ', $whatsapp->texts[0][1]);

        // No more test "Oui" reply in the settings.
        self::connect($this->client);
        $this->client->request('GET', '/fr/parametres');
        self::assertSelectorNotExists('form[action$="reponse-automatique"]');
        $this->client->request('POST', '/fr/parametres/whatsapp/reponse-automatique');
        self::assertResponseStatusCodeSame(404);
    }

    public function testUnknownSenderOrWithoutNumber(): void
    {
        $this->configure();
        $this->notifier(self::translatableText('wamid.1', '<b>Bonjour</b>', '33639980009'));
        $this->notifier(self::translatableText('wamid.2', 'Oui'));
        // The number is no longer sent: recognised thanks to the previous message.
        $this->notifier(self::translatableText('wamid.3', 'Encore moi', null));

        [$unknownOne, , $withoutNumber] = $this->receivedOnes();
        self::assertNull($unknownOne->getPerson());
        self::assertNull($withoutNumber->getPhone());
        self::assertSame('IRIS', Given::found($withoutNumber->getPerson())->getName());

        self::connect($this->client);
        $this->client->request('GET', '/fr/messages');
        self::assertStringContainsString('&lt;b&gt;Bonjour', (string) $this->client->getResponse()->getContent());
        self::assertSelectorTextContains('main', 'pas dans Personnes');
    }

    public function testOtherTypesAndUnexpectedNotifications(): void
    {
        $this->configure();
        $this->notifier(['messages' => [
            ['id' => '1', 'type' => 'button', 'button' => ['text' => 'Je confirme', 'payload' => 'oui']],
            ['id' => '2', 'type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'x', 'title' => 'Non']]],
            ['id' => '3', 'type' => 'image', 'image' => ['id' => '9', 'caption' => 'Regarde']],
            ['id' => '4', 'type' => 'unsupported', 'errors' => [['code' => 131051]]],
            ['type' => 'text'],
            'n’importe quoi',
        ]]);
        self::assertSame(['Je confirme', 'Non', '[image] Regarde', '[message non lisible ici]'], array_map(fn (ReceivedMessage $m) => $m->getText(), $this->receivedOnes()));

        self::assertSame(200, $this->notifier(['messages' => 'non', 'statuses' => [['id' => ['a'], 'status' => 3]]]));
    }

    public function testTracksRemindersDelivery(): void
    {
        $this->configure();
        $iris = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS']));
        foreach (['wamid.A', 'wamid.B'] as $id) {
            $message = new SentMessage($iris, new \DateTimeImmutable('2027-01-16'), 'Bonjour');
            $message->sent($id);
            $this->em->persist($message);
        }
        $this->em->flush();
        $status = fn (string $id, string $state, array $more = []) => $this->notifier(['statuses' => [['id' => $id, 'status' => $state, 'timestamp' => '1798131600'] + $more]]);

        // Out of order: "delivered" arrives after "read".
        $status('wamid.A', 'read');
        $status('wamid.A', 'delivered');
        $status('wamid.B', 'failed', ['errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]);
        $status('wamid.B', 'sent');
        self::assertSame(200, $status('wamid.inconnu', 'sent'));

        $this->em->clear();
        $repository = $this->em->getRepository(SentMessage::class);
        self::assertSame('lu', Given::found($repository->findOneBy(['externalId' => 'wamid.A']))->getReadableState());
        self::assertSame('Non remis : Message undeliverable (code 131026).', Given::found($repository->findOneBy(['externalId' => 'wamid.B']))->getError());
    }

    /** Iris is in the first slot of the first duty, and received a reminder, on each of these Saturdays. */
    private function remind(string ...$days): void
    {
        $this->configure();
        self::mockTime('2027-01-10 12:00');
        $iris = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS']));
        $duty = Given::found($this->em->getRepository(Duty::class)->findOneBy([], ['id' => 'ASC']));
        $quarter = new Quarter('T1', 'sheet-de-test-0000000000');
        $quarter->setSaturdays($days);
        $this->em->persist($quarter);
        foreach ($days as $day) {
            $slot = new Assignment($quarter, new \DateTimeImmutable($day), $duty, 0);
            $slot->assign($iris, 'IRIS', Assignment::BY_SHEET);
            $this->em->persist($slot);
            $reminder = new SentMessage($iris, new \DateTimeImmutable($day), 'Bonjour');
            $reminder->sent('rappel-'.$day);
            $this->em->persist($reminder);
        }
        $this->em->flush();
    }

    private function reply(string $id, string $text, ?string $quoted = null, int $time = 1799600000, ?string $number = '33639980001'): void
    {
        $value = self::translatableText($id, $text, $number);
        $value['messages'][0]['timestamp'] = (string) $time;
        if (null !== $quoted) {
            $value['messages'][0] = ['type' => 'button', 'button' => ['text' => $text, 'payload' => $text], 'context' => ['id' => $quoted]] + $value['messages'][0];
        }
        self::assertSame(200, $this->notifier($value));
    }

    private function statusOn(string $day): Status
    {
        $this->em->clear();

        return Given::found($this->em->getRepository(Assignment::class)->findOneBy(['date' => new \DateTimeImmutable($day)]))->getStatus();
    }

    /** @return list<string> */
    private function alerts(): array
    {
        return array_map(fn (Alert $a) => $a->getMessage(), $this->em->getRepository(Alert::class)->findBy([], ['id' => 'ASC']));
    }

    public function testButtonsChangeTheStatusOfTheRightSaturday(): void
    {
        $this->remind('2027-01-16', '2027-01-23');
        // Even without a number, the quoted reminder says who is answering.
        $this->reply('1', 'Je confirme', 'rappel-2027-01-16', number: null);
        self::assertSame(Status::Confirmed, $this->statusOn('2027-01-16'));
        self::assertSame(Status::Planned, $this->statusOn('2027-01-23'));
        self::assertSame([], $this->alerts());

        $this->reply('2', 'Je ne peux pas', 'rappel-2027-01-23');
        $this->reply('2', 'Je ne peux pas', 'rappel-2027-01-23');
        $this->reply('3', 'Je ne peux pas', 'rappel-2027-01-23');
        self::assertSame(Status::Refused, $this->statusOn('2027-01-23'));
        self::assertCount(1, $this->alerts());
        self::assertStringContainsString('Iris ne peut pas venir', $this->alerts()[0]);

        self::connect($this->client);
        $this->client->request('GET', '/fr/planning');
        self::assertSelectorTextContains('.g-weeks', 'Iris (désisté)');
        self::assertSelectorTextContains('main', 'Iris ne peut pas venir');
        $this->client->request('GET', '/fr/messages');
        self::assertSelectorTextContains('main', 'Désisté pour le 23/01/2027');
        $quarter = Given::found($this->em->getRepository(Quarter::class)->findOneBy([]));
        $this->client->request('GET', '/fr/rappels/'.$quarter->getId().'/2027-01-23');
        self::assertSelectorTextContains('form', 'Désisté');
    }

    public function testTheLastWrittenReplyWins(): void
    {
        $this->remind('2027-01-16');
        $this->reply('1', 'Je ne peux pas', 'rappel-2027-01-16', 1799600100);
        $this->reply('2', 'Je confirme', 'rappel-2027-01-16', 1799600000);
        self::assertSame(Status::Refused, $this->statusOn('2027-01-16'), 'Livrée en retard.');

        $this->reply('3', 'ok', time: 1799600200);
        self::assertSame(Status::Refused, $this->statusOn('2027-01-16'), 'Un « ok » isolé n’annule pas un désistement.');

        $this->reply('4', 'Je confirme', 'rappel-2027-01-16', 1799600300);
        self::assertSame(Status::Confirmed, $this->statusOn('2027-01-16'));
        self::assertStringContainsString('finalement disponible', $this->alerts()[1]);
    }

    public function testReplyTypedOnTheKeyboard(): void
    {
        $this->remind('2027-01-16');
        $this->reply('1', 'Oui mais pas avant 10 h');
        self::assertSame(Status::Planned, $this->statusOn('2027-01-16'));
        $this->reply('2', 'Oui !');
        self::assertSame(Status::Confirmed, $this->statusOn('2027-01-16'));
        $this->reply('3', 'je ne peux pas.');
        self::assertSame(Status::Refused, $this->statusOn('2027-01-16'));
    }

    public function testWhenInDoubtTheStatusDoesNotChange(): void
    {
        $this->remind('2027-01-16', '2027-01-23');
        $this->reply('1', 'Oui');
        self::assertSame(Status::Planned, $this->statusOn('2027-01-16'), 'Deux samedis possibles.');
        $this->reply('2', 'Je confirme', 'message-inconnu');
        self::assertSame(Status::Planned, $this->statusOn('2027-01-16'));

        self::mockTime('2027-01-17 12:00');
        $this->reply('3', 'Je confirme', 'rappel-2027-01-16');
        self::assertSame(Status::Planned, $this->statusOn('2027-01-16'), 'Samedi passé.');

        $hugo = new Person('HUGO');
        $hugo->setPhone('+33639980001');
        $this->em->persist($hugo);
        $this->em->flush();
        $this->reply('4', 'Oui');
        self::assertSame(Status::Planned, $this->statusOn('2027-01-23'), 'Numéro partagé.');
        self::assertSame([], $this->alerts());
    }

    public function testAWrittenMessageGetsThePersonalLinks(): void
    {
        $this->remind('2027-01-16', '2027-01-23');
        static::getContainer()->get(WhatsappSettings::class)->save('123456', 'jeton', 'rappel_planning', '654321');
        $whatsapp = static::getContainer()->get(FakeWhatsapp::class);
        // A short answer does not call for the links, even if it changes nothing.
        $this->reply('wamid.court', 'Tout est bon');
        self::assertCount(0, $whatsapp->texts);

        $this->reply('wamid.libre', 'Je serai en retard samedi');
        self::assertCount(1, $whatsapp->texts);
        [$number, $text] = Given::first(static::getContainer()->get(FakeWhatsapp::class)->texts);
        self::assertSame('+33639980001', $number);
        self::assertStringStartsWith(\App\Messaging\PersonalSpace::TEXT, $text);
        self::assertSame(1, preg_match('#Tes prochains services : http://localhost(/fr/mes-services/[A-Za-z0-9_-]+)#', $text, $services));
        self::assertSame(1, preg_match('#Modifier tes paramètres : http://localhost(/fr/mon-compte/[A-Za-z0-9_-]+)#', $text, $tally));
        // A second message within the hour: no second reply.
        $this->reply('wamid.libre2', 'Et je ramène le câble');
        self::assertCount(1, $whatsapp->texts);

        $crawler = $this->client->request('GET', $services[1]);
        self::assertResponseIsSuccessful();
        self::assertSame('noindex, nofollow', $this->client->getResponse()->headers->get('X-Robots-Tag'));
        self::assertCount(2, $crawler->filter('[data-service]'));
        self::assertSelectorTextContains('[data-service]', 'Samedi 16 janv.');
        $this->client->submit($crawler->filter('[data-service]')->eq(0)->selectButton('Je ne peux pas')->form());
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('#thanks', 'ta place est libérée');
        self::assertSelectorTextContains('[data-service]', 'Tu t’es dit indisponible');
        self::assertSame(Status::Refused, $this->statusOn('2027-01-16'));
        self::assertSame(Status::Planned, $this->statusOn('2027-01-23'));
        self::assertNotEmpty($this->alerts());
        $response = array_values(array_filter($this->receivedOnes(), fn (ReceivedMessage $m) => 'web' === $m->getChannel()));
        self::assertCount(1, $response);
        self::assertSame(Status::Refused, $response[0]->getReply());

        // Another person's service cannot be released through this link.
        $other = new Person('JULES');
        $this->em->persist($other);
        $slot = Given::found($this->em->getRepository(Assignment::class)->findOneBy(['date' => new \DateTimeImmutable('2027-01-23')]));
        $slot->assign($other, 'JULES', Assignment::BY_SHEET);
        $this->em->flush();
        $this->client->request('POST', $services[1], ['service' => $slot->getId()]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#thanks', 'n’est plus le tien');
        self::assertSame(Status::Planned, $this->statusOn('2027-01-23'));

        // The settings, through the second link.
        $crawler = $this->client->request('GET', $tally[1]);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#to-services');
        $this->client->submit($crawler->selectButton('Enregistrer mes choix')->form(['channel' => 'whatsapp', 'phone' => '06 39 98 00 05', 'whatsapp_consent' => true]));
        $this->client->followRedirect();
        self::assertSelectorTextContains('#thanks', 'C’est enregistré');
        $this->em->clear();
        self::assertSame('+33639980005', Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS']))->getPhone());

        // An invented link, or one too old, does not work.
        $this->client->request('GET', '/fr/mes-services/'.str_repeat('a', 43));
        self::assertResponseStatusCodeSame(404);
        self::mockTime('2027-02-20 12:00');
        $this->client->request('GET', $services[1]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $tally[1]);
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('h1', 'Ce lien ne fonctionne plus');
    }

    public function testReceptionSettings(): void
    {
        self::connect($this->client);
        $crawler = $this->client->request('GET', '/fr/parametres');
        $form = $crawler->selectButton('Enregistrer la réception')->form();
        $this->client->submit($form, ['secret' => 'trop court']);
        $this->client->request('GET', '/fr/parametres');
        self::assertSelectorTextContains('.is-error', 'clé secrète');

        $this->client->submit($form, ['secret' => self::SECRET]);
        $this->client->request('GET', '/fr/parametres');
        $page = (string) $this->client->getResponse()->getContent();
        $token = static::getContainer()->get(WhatsappSettings::class)->verifyToken();
        self::assertSame(40, \strlen($token));
        self::assertStringContainsString($token, $page);
        self::assertStringContainsString('http://localhost/webhook/whatsapp', $page);
        self::assertStringNotContainsString(self::SECRET, $page);
        self::assertStringNotContainsString(self::SECRET, Given::found(static::getContainer()->get(Settings::class)->raw('whatsapp_secret_application')));

        // Saving again keeps the token already given to Meta.
        $this->client->submit($form, ['secret' => '']);
        self::assertSame($token, static::getContainer()->get(WhatsappSettings::class)->verifyToken());
    }
}
