<?php

namespace App\Tests\Controller;

use App\Entity\Alert;
use App\Entity\AvailabilityLink;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Entity\Duty;
use App\Planning\Cycle\QuarterCycle;
use App\Planning\Cycle\LinkSending;
use App\Planning\Quarter\QuarterPeriod;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\Login;
use App\Tests\Support\FakeWhatsapp;
use App\Whatsapp\WhatsappSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class LinkSendingTest extends WebTestCase
{
    use EmptyDatabase;
    use ClockSensitiveTrait;
    use Login;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private FakeWhatsapp $whatsapp;
    private QuarterPeriod $period;

    protected function setUp(): void
    {
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        self::mockTime('2026-12-02 09:00');
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        $this->whatsapp = $c->get(FakeWhatsapp::class);
        $this->whatsapp->messages = $this->whatsapp->links = $this->whatsapp->submitted = $this->whatsapp->submittedLinks = [];
        $this->whatsapp->refused = '+33639980002';
        $this->whatsapp->template = null;
        $this->whatsapp->approvedLanguages = [];
        $c->get(WhatsappSettings::class)->save('123456', 'jeton', 'rappel_planning', '654321');
        $this->period = new QuarterPeriod(2027, 1);

        $soundDuty = $this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => 'sonorisation']);
        // name => [duty, phone, consent]
        foreach ([
            'IRIS' => [$soundDuty, '+33639980001', true],
            'JULES' => [$soundDuty, '+33639980002', true], // WhatsApp refuse
            'KARL' => [$soundDuty, null, true],            // no number
            'LÉA' => [null, '+33639980004', true],    // no duty: not a volunteer
        ] as $name => [$duty, $phone, $consent]) {
            $person = new \App\Entity\Person($name);
            $person->setRoles(null === $duty ? [] : [$duty->getRole()]);
            $person->setPhone($phone);
            $person->giveWhatsappConsent($consent);
            $this->em->persist($person);
        }
        $this->em->flush();
    }

    private function step(): LinkSending
    {
        return static::getContainer()->get(LinkSending::class);
    }

    private function french(\App\Planning\Cycle\Summary $summary): string
    {
        return static::getContainer()->get(\App\Planning\Alerts::class)->summary($summary, 'fr');
    }

    public function testEachVolunteerGetsTheirLink(): void
    {
        $summary = $this->french($this->step()->run($this->period));

        self::assertSame('1 lien(s) envoyé(s) : 1 par WhatsApp. À prévenir autrement (impossible à joindre : Karl (WhatsApp sans numéro) ; envoi refusé : Jules).', $summary);
        self::assertSame([['+33639980001', LinkSending::TEMPLATE, 'fr', ['Iris', 'janvier – mars 2027']]], $this->whatsapp->messages);

        // The button opens Iris's personal page.
        $this->client->restart();
        $this->client->request('GET', '/disponibilites/'.$this->whatsapp->links[0]);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#banner', 'Bonjour Iris');

        // Jules's link went nowhere: it is revoked.
        $jules = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'JULES']);
        foreach ($this->em->getRepository(\App\Entity\AvailabilityLink::class)->findBy(['person' => $jules]) as $link) {
            self::assertFalse($link->isValid(new \DateTimeImmutable('2026-12-02 10:00')));
        }
        $alerts = array_map(fn (\App\Entity\Alert $a) => $a->getMessage(), $this->em->getRepository(\App\Entity\Alert::class)->findAll());
        self::assertCount(1, $alerts);
        self::assertStringContainsString('Karl', $alerts[0]);

        // Follow-up: where everyone stands.
        self::connect($this->client);
        $crawler = $this->client->request('GET', '/trimestres/2027-T1/disponibilites');
        $sending = fn (string $name) => $crawler->filter('tr[data-person]')->reduce(fn ($tr) => str_contains($tr->text(), $name))->filter('[data-sending]')->text();
        self::assertStringContainsString('envoyé', $sending('Iris'));
        self::assertStringContainsString('refusé', $sending('Jules'));
        self::assertSame('sans numéro ou accord', $sending('Karl'));
        self::assertSame('—', $sending('Léa'));
    }

    public function testEachPersonGetsTheMessageInTheirLanguage(): void
    {
        $this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS'])?->setLanguage('de');
        $this->em->flush();

        $this->step()->run($this->period);

        // The German version of the template, with the quarter in German.
        self::assertSame([['+33639980001', LinkSending::TEMPLATE, 'de', ['Iris', 'Januar – März 2027']]], $this->whatsapp->messages);
        $sent = $this->em->getRepository(SentMessage::class)->findOneBy(['externalId' => 'wamid.1']);
        self::assertStringStartsWith('Hallo Iris, hier ist Onésime', (string) $sent?->getText());
    }

    public function testUntilMetaHasTheirLanguageEnglishThenFrench(): void
    {
        $this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS'])?->setLanguage('de');
        $this->em->flush();
        // Meta has approved English and French only.
        $this->whatsapp->approvedLanguages = ['en', 'fr'];

        $this->step()->run($this->period);

        self::assertSame([['+33639980001', LinkSending::TEMPLATE, 'en', ['Iris', 'January – March 2027']]], $this->whatsapp->messages);
        $sent = $this->em->getRepository(SentMessage::class)->findOneBy(['externalId' => 'wamid.1']);
        self::assertStringStartsWith('Hello Iris, it’s Onésime', (string) $sent?->getText());
    }

    public function testWithOnlyTheFrenchVersionTheMessageGoesInFrench(): void
    {
        $this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS'])?->setLanguage('pt');
        $this->em->flush();
        $this->whatsapp->approvedLanguages = ['fr'];

        $this->step()->run($this->period);

        self::assertSame([['+33639980001', LinkSending::TEMPLATE, 'fr', ['Iris', 'janvier – mars 2027']]], $this->whatsapp->messages);
    }

    public function testByEmailEverythingIsInTheirLanguage(): void
    {
        $iris = $this->em->getRepository(Person::class)->findOneBy(['name' => 'IRIS']);
        $iris?->setEmail('iris@example.com');
        $iris?->chooseChannel(Person::CHANNEL_EMAIL);
        $iris?->setLanguage('es');
        $this->em->flush();

        $this->step()->run($this->period);

        $email = self::getMailerMessage();
        self::assertInstanceOf(\Symfony\Component\Mime\Email::class, $email);
        self::assertSame('Planning: tu disponibilidad', $email->getSubject());
        $text = (string) $email->getTextBody();
        self::assertStringContainsString('Hola Iris, soy Onésime', $text);
        self::assertStringContainsString('enero – marzo 2027', $text);
        // The button, the personal links and the e-mail's own note, in Spanish, with Spanish addresses.
        self::assertStringContainsString('Mi disponibilidad : http://localhost/es/disponibilidad/', $text);
        self::assertStringContainsString('Tus próximos servicios : http://localhost/es/', $text);
        self::assertStringContainsString('Estos enlaces son personales', $text);
        self::assertStringContainsString('lang="es"', (string) $email->getHtmlBody());
    }

    public function testRunAgainTheStepDoesNotWriteTwice(): void
    {
        $this->step()->run($this->period);
        $this->whatsapp->refused = null;
        $summary = $this->french($this->step()->run($this->period));

        self::assertStringStartsWith('1 lien(s) envoyé(s) : 1 par WhatsApp. 1 déjà envoyé(s) avant.', $summary);
        self::assertSame(['+33639980001', '+33639980002'], array_column($this->whatsapp->messages, 0), 'Jules, refusé la première fois, reçoit le sien.');
    }

    public function testAllRefusedTheStepIsInError(): void
    {
        $this->whatsapp->refused = '+33639980001';
        $jules = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'JULES']);
        $jules->giveWhatsappConsent(false);
        $this->em->flush();

        // Probably the template not yet approved: the hourly task will try again.
        $cycle = static::getContainer()->get(QuarterCycle::class);
        try {
            $cycle->launch('disponibilites', $this->period);
            self::fail('L’étape aurait dû échouer.');
        } catch (\RuntimeException $e) {
            self::assertStringStartsWith('Aucun lien envoyé', $e->getMessage());
        }
        $step = $cycle->schedule($this->period, new \DateTimeImmutable('2026-12-02'))[1];
        self::assertSame('error', $step['state']);
        self::assertStringStartsWith('Aucun lien envoyé (', (string) $step['detail']);
        // In the page's language, around Meta's own words.
        static::getContainer()->get('translator')->setLocale('de');
        self::assertStringStartsWith('Kein Link gesendet (', (string) $cycle->schedule($this->period, new \DateTimeImmutable('2026-12-02'))[1]['detail']);
        static::getContainer()->get('translator')->setLocale('fr');
    }

    public function testAReplyToTheLinkIsNotAReplyToAReminder(): void
    {
        $this->step()->run($this->period);
        $message = $this->em->getRepository(\App\Entity\SentMessage::class)->findOneBy(['externalId' => 'wamid.1']);
        self::assertSame(\App\Entity\SentMessage::SUBJECT_AVAILABILITY, $message->getSubject());
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        self::assertSame([], $this->em->getRepository(\App\Entity\SentMessage::class)->remindedDays($iris, new \DateTimeImmutable('2026-01-01')));
    }

    public function testSubmitTheTemplateWithItsLinkButton(): void
    {
        $crawler = $this->client->request('GET', '/parametres/messages/disponibilites');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#preview-whatsapp', 'Mes disponibilités');
        $crawler = $this->client->request('GET', $crawler->filter('#state-whatsapp [data-url]')->attr('data-url'));
        self::assertSelectorTextContains('body', 'n’existe pas encore');
        $this->client->submit($crawler->selectButton('Soumettre à Meta')->form());
        self::assertResponseRedirects('/parametres/messages/disponibilites');

        self::assertSame(LinkSending::TEMPLATE, $this->whatsapp->submitted[0][1]);
        self::assertSame([], $this->whatsapp->submitted[0][5]);
        self::assertSame(['text' => 'Mes disponibilités', 'address' => 'http://localhost/disponibilites/{{1}}', 'example' => 'http://localhost/disponibilites/exemple'], $this->whatsapp->submittedLinks[0]);

        $this->client->request('GET', '/parametres/messages/inconnu');
        self::assertResponseStatusCodeSame(404);
    }
}
