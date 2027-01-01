<?php

namespace App\Tests\Controller;

use App\Entity\Person;
use App\Entity\Quarter;
use App\Entity\SentMessage;
use App\Planning\Sync\Synchronizer;
use App\Settings\Settings;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\FakeSheets;
use App\Tests\Support\FakeWhatsapp;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use App\Whatsapp\WhatsappSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class WhatsappTest extends WebTestCase
{
    use EmptyDatabase;
    use Login;
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private FakeWhatsapp $whatsapp;
    private string $address;

    protected function setUp(): void
    {
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        self::mockTime('2027-01-10 12:00');
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        $this->knowVolunteers($this->em);
        $this->whatsapp = $c->get(FakeWhatsapp::class);
        $c->get(FakeSheets::class)->files['sheet-de-test-0000000000'] = FakeSheets::schedule();
        $quarter = new Quarter('T1', 'sheet-de-test-0000000000');
        $this->em->persist($quarter);
        $this->em->flush();
        $c->get(Synchronizer::class)->pull($quarter);
        // On the 16th: Iris and Hugo on sound, Gaspard on slides, Félix on video.
        foreach (['IRIS' => '+33639980001', 'HUGO' => '+33639980002', 'GASPARD' => '+33639980003'] as $name => $number) {
            $person = Given::found($this->em->getRepository(Person::class)->findOneBy(['name' => $name]));
            $person->setPhone($number);
            $person->giveWhatsappConsent('GASPARD' !== $name);
        }
        $this->em->flush();
        $this->address = '/fr/rappels/'.$quarter->getId().'/2027-01-16';
    }

    private function configure(): void
    {
        $crawler = $this->client->request('GET', '/fr/parametres');
        $this->client->submit($crawler->selectButton('Enregistrer WhatsApp')->form(['number_id' => '123456789', 'token' => 'jeton-secret']));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash', 'Réglages WhatsApp enregistrés');
    }

    public function testAutomaticRemindersAtD14AndD3(): void
    {
        $this->configure();
        $reminders = static::getContainer()->get(\App\Whatsapp\Reminders::class);
        $numbers = fn () => array_column($this->whatsapp->messages, 0);

        // On the 10th, D-6 of the 16th: the D-14 deadline has passed, Iris and Hugo have received nothing.
        // Gaspard has not given his consent.
        self::assertSame(2, $reminders->sendDue()['sent']);
        self::assertSame(['+33639980002', '+33639980001'], $numbers());
        // The next run sends nothing again.
        self::assertSame(0, $reminders->sendDue()['sent']);

        // Hugo has withdrawn: at D-3, only Iris is reminded.
        foreach ($this->em->getRepository(\App\Entity\Assignment::class)->findBy(['person' => $this->em->getRepository(Person::class)->findOneBy(['name' => 'HUGO'])]) as $slot) {
            $slot->setStatus(\App\Planning\Status::Refused);
        }
        $this->em->flush();
        self::mockTime('2027-01-13 22:00');
        self::assertSame(0, $reminders->sendDue()['sent'], 'pas de message la nuit');
        self::mockTime('2027-01-14 08:00');
        self::assertSame(1, $reminders->sendDue()['sent']);
        self::assertSame(['+33639980002', '+33639980001', '+33639980001'], $numbers());
        self::assertSame(0, $reminders->sendDue()['sent']);
    }

    public function testSettingsAndTestMessage(): void
    {
        $this->configure();
        self::assertStringNotContainsString('jeton-secret', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('jeton-secret', Given::found(static::getContainer()->get(Settings::class)->raw('whatsapp_jeton')));

        $this->client->submitForm('Envoyer un essai', ['number' => '06 39 98 00 09']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', 'essai accepté');
        self::assertSame(['+33639980009', 'rappel_planning', 'fr'], \array_slice($this->whatsapp->messages[0], 0, 3));
    }

    public function testTestWithMetasHelloWorldTemplate(): void
    {
        $this->configure();
        $this->client->submitForm('Enregistrer le modèle', ['template' => 'hello_world']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', 'Modèle du rappel enregistré');

        $this->client->submitForm('Envoyer un essai', ['number' => '06 39 98 00 09']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', 'essai accepté');
        self::assertSame(['+33639980009', 'hello_world', 'en_US', []], $this->whatsapp->messages[0]);
    }

    public function testTemplateAndAccessAreSavedSeparately(): void
    {
        $this->configure();
        $this->client->submitForm('Enregistrer le modèle', ['template' => 'autre_rappel']);
        $this->client->followRedirect();
        $this->client->submitForm('Enregistrer le modèle', ['template' => 'Nom Refusé']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-error', 'minuscules');
        $this->client->submitForm('Enregistrer WhatsApp', ['number_id' => '555555555', 'token' => '']);

        $settings = static::getContainer()->get(WhatsappSettings::class);
        self::assertSame(['555555555', 'jeton-secret', 'autre_rappel'], [$settings->numberId(), $settings->token(), $settings->template()]);
    }

    public function testWithoutSettingsNothingIsSent(): void
    {
        $crawler = $this->client->request('GET', $this->address);

        // Reminders by e-mail may go out; those by WhatsApp, not.
        self::assertSelectorTextContains('.g-flash', 'pour WhatsApp, configurez-le');
        self::assertStringContainsString('WhatsApp n’est pas configuré', implode(' ', $crawler->filter('.g-reminder')->each(fn ($n) => $n->text())));
        self::assertCount($crawler->filter('input[name="people[]"]')->count(), $crawler->filter('input[name="people[]"][disabled]'));
        $this->client->submit($crawler->selectButton('Envoyer aux personnes cochées')->form());
        self::assertSame([], $this->whatsapp->messages);
    }

    public function testRemindersForASaturday(): void
    {
        $this->configure();
        $this->whatsapp->refused = '+33639980002';
        $crawler = $this->client->request('GET', $this->address);
        self::assertCount(2, $crawler->filter('input[type=checkbox][disabled]'));
        self::assertSelectorTextContains('form', 'WhatsApp sans son accord');
        self::assertSelectorTextContains('form', 'WhatsApp sans numéro');
        $form = $crawler->selectButton('Envoyer aux personnes cochées')->form();

        $this->client->submit($form);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', '1 rappel(s) envoyé(s)');
        self::assertSelectorTextContains('.is-error', 'HUGO : Refusé par WhatsApp');
        self::assertSame([['+33639980001', 'rappel_planning', 'fr', ['Iris', 'samedi 16 janv.', 'sonorisation']]], $this->whatsapp->messages);
        self::assertSame(2, $this->em->getRepository(SentMessage::class)->count([]));

        // Sending the form twice does not write to Iris again; Hugo, refused, is tried again.
        $this->whatsapp->refused = null;
        $this->client->submit($form);
        self::assertSame(['+33639980001', '+33639980002'], array_column(static::getContainer()->get(FakeWhatsapp::class)->messages, 0));
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('form', 'déjà envoyé le');
        self::assertCount(0, $crawler->filter('input[type=checkbox][checked]'));
    }

    public function testAPastSaturdaySendsNothing(): void
    {
        $this->configure();
        self::mockTime('2027-01-17 08:00');
        $crawler = $this->client->request('GET', $this->address);
        $this->client->submit($crawler->selectButton('Envoyer aux personnes cochées')->form());

        self::assertSame([], $this->whatsapp->messages);
        $this->client->request('GET', '/fr/rappels/1/2027-01-17');
        self::assertResponseStatusCodeSame(404);
    }
}
