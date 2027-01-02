<?php

namespace App\Tests\Controller;

use App\Entity\Alert;
use App\Entity\Assignment;
use App\Entity\Duty;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Entity\ReplacementRequest;
use App\Entity\SentMessage;
use App\Planning\Availability\Availabilities;
use App\Planning\Quarter\QuarterGenerator;
use App\Planning\Quarter\QuarterPeriod;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\FakeSheets;
use App\Tests\Support\FakeWhatsapp;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use App\Whatsapp\Replacements;
use App\Whatsapp\WhatsappSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class ReplacementTest extends WebTestCase
{
    use EmptyDatabase;
    use ClockSensitiveTrait;
    use Login;

    private const SECRET = '0123456789abcdef0123456789abcdef';
    private const SAMEDI = '2027-01-16';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private FakeSheets $sheets;
    private FakeWhatsapp $whatsapp;
    private Quarter $quarter;

    protected function setUp(): void
    {
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        self::mockTime('2027-01-10 12:00');
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        $this->sheets = $c->get(FakeSheets::class);
        $this->sheets->outage = null;
        $this->whatsapp = $c->get(FakeWhatsapp::class);
        $this->whatsapp->messages = $this->whatsapp->texts = [];
        $this->whatsapp->refused = null;

        $settings = $c->get(WhatsappSettings::class);
        $settings->save('123456', 'jeton', 'rappel_planning', '654321');
        $settings->saveReception(self::SECRET);

        $soundDuty = Given::found($this->em->getRepository(Duty::class)->findOneBy(['key' => 'sonorisation']));
        $video = Given::found($this->em->getRepository(Duty::class)->findOneBy(['key' => 'video']));
        // name => [duty, phone, consent]
        foreach ([
            'IRIS' => [$soundDuty, '+33639980001', true],
            'JULES' => [$soundDuty, '+33639980002', true],
            'KARL' => [$soundDuty, '+33639980003', true],
            'LÉA' => [$soundDuty, '+33639980004', true],   // not available that Saturday
            'MONA' => [$soundDuty, '+33639980005', false], // no consent for WhatsApp
            'NILS' => [$soundDuty, null, true],            // no number
            'OLGA' => [$video, '+33639980007', true], // not the duty
        ] as $name => [$duty, $phone, $consent]) {
            $person = new Person($name);
            $person->setRoles([$duty->getRole()]);
            $person->setPhone($phone);
            $person->giveWhatsappConsent($consent);
            $this->em->persist($person);
        }
        $this->em->flush();
        $period = new QuarterPeriod(2027, 1);
        $c->get(Availabilities::class)->answer($this->person('LÉA'), $period, array_values(array_diff($period->saturdays(), [self::SAMEDI])));

        $this->quarter = $c->get(QuarterGenerator::class)->generateBlank($period);
        // Iris on sound on 16 January.
        $this->sheets->type($this->quarter->getSpreadsheetId(), 'E9', 'IRIS');
        $c->get(Synchronizer::class)->pull($this->quarter);
        $reminder = new SentMessage($this->person('IRIS'), new \DateTimeImmutable(self::SAMEDI), 'Rappel');
        $reminder->sent('rappel-iris');
        $this->em->persist($reminder);
        $this->em->flush();
    }

    private function person(string $name): Person
    {
        return Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => $name]));
    }

    /** The link of a button in the last e-mail sent to this address. */
    private function emailLink(string $address, string $button): string
    {
        $mails = array_values(array_filter(Given::emails(self::getMailerMessages()), fn ($m) => $m->getTo()[0]->getAddress() === $address));
        self::assertNotEmpty($mails, 'un e-mail pour '.$address);
        $text = Given::string(Given::last($mails)->getTextBody());
        self::assertSame(1, preg_match('#'.preg_quote($button, '#').' : (https?://\S+)#u', $text, $m), $text);

        return Given::string(parse_url($m[1], \PHP_URL_PATH));
    }

    private function byEmail(string $name, string $address): void
    {
        $person = $this->person($name);
        $person->setEmail($address);
        $person->chooseChannel(Person::CHANNEL_EMAIL);
        $this->em->flush();
    }

    public function testReminderByEmailAndWithdrawalByLink(): void
    {
        $this->byEmail('IRIS', 'iris@example.org');
        $reminders = static::getContainer()->get(\App\Whatsapp\Reminders::class);
        $prepared = $reminders->preparedOne($this->quarter, self::SAMEDI);
        $iris = Given::found(Given::found($this->person('IRIS'))->getId());
        self::assertNull($prepared[$iris]['absence']);
        $sending = $reminders->send($this->quarter, self::SAMEDI, [$iris => Given::found(Given::found($prepared[$iris]['last'])->getId())]);
        self::assertSame(1, $sending['sent']);
        self::assertSame([], $this->whatsapp->messages, 'rien par WhatsApp');
        $mail = Given::emails(self::getMailerMessages())[0];
        self::assertSame('Planning : rappel pour le samedi 16 janv.', $mail->getSubject());
        self::assertStringContainsString('tu es au planning du samedi 16 janv. pour sonorisation', Given::string($mail->getTextBody()));

        $link = $this->emailLink('iris@example.org', 'Je ne suis plus disponible');
        // Opening the link changes nothing: a mail service may have checked it.
        $crawler = $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertSame(Status::Planned, $this->slot()->getStatus());
        self::assertSame('no-referrer', $this->client->getResponse()->headers->get('Referrer-Policy'));

        $this->client->submit($crawler->selectButton('Envoyer ma réponse')->form());
        self::assertSelectorTextContains('#thanks', 'ta place est libérée');
        self::assertSame(Status::Refused, $this->slot()->getStatus());
        self::assertSame(['+33639980002', '+33639980003'], array_keys($this->receivedRequests()));
        $crawler = $this->client->request('GET', '/fr/personnes/'.$this->person('IRIS')->getId());
        self::assertStringContainsString('lien d’un e-mail', $crawler->filter('[data-history]')->text());

        // An invented link, or an answer this message does not offer.
        $this->client->request('GET', '/fr/reponse/inconnu/confirme');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', str_replace('/indisponible', '/remplace', $link));
        self::assertResponseStatusCodeSame(404);
    }

    public function testEachEmailCarriesTheServicesAndSettingsLinks(): void
    {
        $this->byEmail('IRIS', 'iris@example.org');
        $reminders = static::getContainer()->get(\App\Whatsapp\Reminders::class);
        $iris = Given::found(Given::found($this->person('IRIS'))->getId());
        $prepared = $reminders->preparedOne($this->quarter, self::SAMEDI);
        $reminders->send($this->quarter, self::SAMEDI, [$iris => Given::found(Given::found($prepared[$iris]['last'])->getId())]);
        $mail = Given::emails(self::getMailerMessages())[0];
        self::assertStringContainsString('Tes prochains services', (string) $mail->getHtmlBody());
        self::assertStringContainsString('Modifier tes paramètres', (string) $mail->getHtmlBody());

        // The services, then the settings: Iris switches to WhatsApp.
        $this->client->request('GET', $this->emailLink('iris@example.org', 'Tes prochains services'));
        self::assertResponseIsSuccessful();
        $crawler = $this->client->request('GET', $this->emailLink('iris@example.org', 'Modifier tes paramètres'));
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('Enregistrer mes choix')->form();
        Given::choice($form, 'channel')->select('whatsapp');
        Given::choice($form, 'whatsapp_consent')->tick();
        $this->client->submit($form, ['phone' => '06 39 98 00 01']);
        self::assertResponseRedirects();
        $this->em->clear();
        self::assertSame(Person::CHANNEL_WHATSAPP, $this->person('IRIS')->getChannel());

        // A plain word ("Merci, c'est noté") carries them too.
        $this->byEmail('IRIS', 'iris@example.org');
        static::getContainer()->get(\App\Messaging\Messenger::class)->write($this->person('IRIS'), 'Merci, c’est noté.');
        self::assertStringContainsString('Modifier tes paramètres : http', Given::string(Given::last(Given::emails(self::getMailerMessages()))->getTextBody()));
    }

    public function testReplacementAcceptedByEmail(): void
    {
        $this->byEmail('JULES', 'jules@example.org');
        $this->button('w1', 'Je ne peux pas', 'rappel-iris', '+33639980001');
        self::assertSame(['+33639980003'], array_keys($this->receivedRequests()), 'Karl par WhatsApp, Jules par e-mail');
        self::assertStringContainsString('à 2 personne(s)', $this->alerts()[0]);

        $crawler = $this->client->request('GET', $this->emailLink('jules@example.org', 'Je le remplace'));
        $this->client->submit($crawler->selectButton('Envoyer ma réponse')->form());
        self::assertSelectorTextContains('#thanks', 'Merci Jules ! C’est noté : le samedi 16 janv., tu es au poste sonorisation.');
        self::assertSame('JULES', Given::found($this->slot()->getPerson())->getName());
        self::assertStringContainsString('Jules remplace Iris (réponse par e-mail)', $this->alerts()[1]);
        self::assertSame([['+33639980003', 'C’est réglé pour le samedi 16 janv., quelqu’un a pris la place. Merci Karl !']], $this->whatsapp->texts);
    }

    public function testQuarterServicesByEmail(): void
    {
        $this->byEmail('IRIS', 'iris@example.org');
        $summary = static::getContainer()->get(\App\Planning\Alerts::class)->summary(static::getContainer()->get(\App\Planning\Cycle\SabbathMessages::class)->run(new QuarterPeriod(2027, 1)), 'fr');
        self::assertStringStartsWith('1 personne(s) ont reçu leurs services : 1 par e-mail.', $summary);
        self::assertStringStartsWith('/fr/disponibilites/', $this->emailLink('iris@example.org', 'Mes disponibilités'));

        $crawler = $this->client->request('GET', $this->emailLink('iris@example.org', 'Tout est bon'));
        $this->client->submit($crawler->selectButton('Envoyer ma réponse')->form());
        self::assertSelectorTextContains('#thanks', '1 service(s) confirmé(s)');
        self::assertSame(Status::Confirmed, $this->slot()->getStatus());
    }

    public function testQuarterServicesAndAllGood(): void
    {
        $summary = static::getContainer()->get(\App\Planning\Alerts::class)->summary(static::getContainer()->get(\App\Planning\Cycle\SabbathMessages::class)->run(new QuarterPeriod(2027, 1)), 'fr');

        self::assertStringStartsWith('1 personne(s) ont reçu leurs services : 1 par WhatsApp.', $summary);
        self::assertSame([['+33639980001', \App\Planning\Cycle\SabbathMessages::TEMPLATE, 'fr', ['Iris', 'janvier – mars 2027', 'samedi 16 janv. (sonorisation)']]], $this->whatsapp->messages);
        self::assertNotEmpty($this->whatsapp->links[0], 'le bouton ouvre ses disponibilités');

        $this->button('w9', 'Tout est bon', 'wamid.1', '+33639980001');
        $this->em->clear();
        $slot = Given::found($this->em->getRepository(Assignment::class)->findOneBy(['person' => $this->person('IRIS')]));
        self::assertSame(Status::Confirmed, $slot->getStatus());
        self::assertSame([], $this->receivedRequests());

        // Run again, the step does not write twice.
        static::getContainer()->get(\App\Planning\Cycle\SabbathMessages::class)->run(new QuarterPeriod(2027, 1));
        self::assertCount(1, $this->whatsapp->messages);
    }

    public function testNoLongerAvailableOnTheirPageStartsAReplacement(): void
    {
        $token = static::getContainer()->get(Availabilities::class)->createLink($this->person('IRIS'), new QuarterPeriod(2027, 1));
        $this->client->request('POST', '/fr/disponibilites/'.$token, ['response' => [self::SAMEDI => \App\Entity\AvailabilityResponse::UNAVAILABLE]]);
        self::assertResponseRedirects();
        $crawler = $this->client->request('GET', '/fr/personnes/'.$this->person('IRIS')->getId());
        self::assertSame('page des disponibilités Disponibilités de janvier – mars 2027 : pas disponible le samedi 16 janv.', trim(Given::found(preg_replace('/\s+\d{2}\/\d{2}\/\d{4} à \d{2}:\d{2}/', '', $crawler->filter('[data-history]')->text()))));

        $this->em->clear();
        $slot = Given::found($this->em->getRepository(Assignment::class)->findOneBy(['person' => $this->person('IRIS')]));
        self::assertSame(Status::Refused, $slot->getStatus());
        self::assertSame(['+33639980002', '+33639980003'], array_keys($this->receivedRequests()));
        self::assertStringContainsString('Iris ne peut pas venir', $this->alerts()[0]);

        // A second identical answer starts nothing again.
        $this->client->request('POST', '/fr/disponibilites/'.$token, ['response' => [self::SAMEDI => \App\Entity\AvailabilityResponse::UNAVAILABLE]]);
        self::assertCount(2, $this->receivedRequests());
    }

    /** Click on a button of a sent message, from the person's phone. */
    private function button(string $id, string $text, string $quoted, string $phone): void
    {
        $number = ltrim($phone, '+');
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => 'messages', 'value' => [
            'contacts' => [['profile' => ['name' => 'X'], 'wa_id' => $number]],
            'messages' => [['id' => $id, 'from' => $number, 'timestamp' => '1799600000', 'type' => 'button', 'button' => ['text' => $text, 'payload' => $text], 'context' => ['id' => $quoted]]],
        ]]]]]], \JSON_THROW_ON_ERROR);
        $this->client->request('POST', '/webhook/whatsapp', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, self::SECRET)], content: $body);
        self::assertResponseIsSuccessful();
    }

    /** @return array<string, string> number => id of the request message received */
    private function receivedRequests(): array
    {
        $receivedItems = [];
        foreach ($this->whatsapp->messages as $i => [$number, $template]) {
            if (Replacements::TEMPLATE === $template) {
                $receivedItems[$number] = 'wamid.'.($i + 1);
            }
        }

        return $receivedItems;
    }

    /** @return list<string> */
    private function alerts(): array
    {
        $this->em->clear();

        return array_map(fn (Alert $a) => $a->getMessage(), $this->em->getRepository(Alert::class)->findBy([], ['id' => 'ASC']));
    }

    private function slot(): Assignment
    {
        $this->em->clear();

        return Given::found($this->em->getRepository(Assignment::class)->findOneBy(['date' => new \DateTimeImmutable(self::SAMEDI)]));
    }

    public function testTheFirstVolunteerTakesTheSlot(): void
    {
        $this->button('w1', 'Je ne peux pas', 'rappel-iris', '+33639980001');

        // Only Jules and Karl can replace.
        $receivedItems = $this->receivedRequests();
        self::assertSame(['+33639980002', '+33639980003'], array_keys($receivedItems));
        self::assertSame(['Jules', 'Iris', 'sonorisation', 'samedi 16 janv'], $this->whatsapp->messages[0][3]);
        self::assertStringContainsString('proposée par WhatsApp à 2 personne(s)', $this->alerts()[0]);
        self::assertSame(Status::Refused, $this->slot()->getStatus());

        $this->button('w2', 'Je le remplace', $receivedItems['+33639980002'], '+33639980002');

        $slot = $this->slot();
        self::assertSame('JULES', Given::found($slot->getPerson())->getName());
        self::assertSame(Status::Confirmed, $slot->getStatus());
        self::assertSame('JULES', $this->sheets->read($this->quarter->getSpreadsheetId())[8][4], 'Écrit dans le Google Sheet.');
        $request = Given::found($this->em->getRepository(ReplacementRequest::class)->findOneBy([]));
        self::assertSame(ReplacementRequest::FILLED, $request->getState());
        self::assertStringContainsString('Jules remplace Iris', $this->alerts()[1]);
        // In the history: Iris declined, then Jules took her place.
        $history = \array_slice(static::getContainer()->get(\App\Repository\ScheduleChangeRepository::class)->latest(), 0, 2);
        self::assertSame(
            [['IRIS', 'JULES', 'replacement', 'JULES'], ['IRIS', 'IRIS', 'reply', 'IRIS']],
            array_map(fn (\App\Entity\ScheduleChange $c) => [$c->getBefore(), $c->getAfter(), $c->getChannel()->value, $c->getActor()], $history),
        );
        self::assertSame([
            ['+33639980002', 'Merci Jules ! C’est noté : le samedi 16 janv., tu es au poste sonorisation.'],
            ['+33639980003', 'C’est réglé pour le samedi 16 janv., quelqu’un a pris la place. Merci Karl !'],
        ], $this->whatsapp->texts);

        // Karl answers too late.
        $this->button('w3', 'Je le remplace', $receivedItems['+33639980003'], '+33639980003');
        self::assertSame(['+33639980003', 'Merci Karl ! La place du samedi 16 janv. est déjà prise.'], Given::last($this->whatsapp->texts));
        self::assertSame('JULES', Given::found($this->slot()->getPerson())->getName());
    }

    public function testNotThisTimeChangesNothing(): void
    {
        $this->button('w1', 'Je ne peux pas', 'rappel-iris', '+33639980001');
        $this->button('w2', 'Pas cette fois', $this->receivedRequests()['+33639980002'], '+33639980002');

        self::assertSame('IRIS', Given::found($this->slot()->getPerson())->getName());
        self::assertSame([], $this->whatsapp->texts);
        self::assertTrue(Given::found($this->em->getRepository(ReplacementRequest::class)->findOneBy([]))->isOpen());
    }

    public function testWithoutAVolunteerTheCoordinatorIsNotified(): void
    {
        $this->button('w1', 'Je ne peux pas', 'rappel-iris', '+33639980001');
        $replacements = static::getContainer()->get(Replacements::class);

        self::assertSame(0, $replacements->closeExpired(), 'Pas encore l’échéance.');
        // 48 heures plus tard.
        self::mockTime('2027-01-12 12:01');
        self::assertSame(1, $replacements->closeExpired());
        self::assertStringContainsString('personne n’a accepté de remplacer Iris', (string) Given::last($this->alerts()));
        self::assertSame(ReplacementRequest::UNANSWERED, Given::found($this->em->getRepository(ReplacementRequest::class)->findOneBy([]))->getState());
    }

    public function testTheEveningBeforeAtTheLatest(): void
    {
        self::mockTime('2027-01-14 18:00');
        $this->button('w1', 'Je ne peux pas', 'rappel-iris', '+33639980001');
        $request = Given::found($this->em->getRepository(ReplacementRequest::class)->findOneBy([]));
        self::assertSame('2027-01-15 20:00', $request->getDeadline()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d H:i'));
    }

    public function testWithoutACandidateTheCoordinatorMustSearch(): void
    {
        foreach (['JULES', 'KARL'] as $name) {
            $this->person($name)->giveWhatsappConsent(false);
        }
        $this->em->flush();

        $this->button('w1', 'Je ne peux pas', 'rappel-iris', '+33639980001');

        self::assertSame([], $this->receivedRequests());
        self::assertStringContainsString('personne de disponible n’a pu être prévenu', $this->alerts()[0]);
        self::assertSame(0, $this->em->getRepository(ReplacementRequest::class)->count([]));
    }
}
