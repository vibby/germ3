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
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use App\Tests\Support\FauxWhatsapp;
use App\Whatsapp\WhatsappSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class EnvoiDesLiensTest extends WebTestCase
{
    use BaseVide;
    use ClockSensitiveTrait;
    use Connexion;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private FauxWhatsapp $whatsapp;
    private QuarterPeriod $period;

    protected function setUp(): void
    {
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        self::mockTime('2026-12-02 09:00');
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        $this->whatsapp = $c->get(FauxWhatsapp::class);
        $this->whatsapp->messages = $this->whatsapp->links = $this->whatsapp->submitted = $this->whatsapp->submittedLinks = [];
        $this->whatsapp->refused = '+33639980002';
        $this->whatsapp->template = null;
        $c->get(WhatsappSettings::class)->save('123456', 'jeton', 'rappel_planning', '654321');
        $this->period = new QuarterPeriod(2027, 1);

        $soundDuty = $this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => 'sonorisation']);
        // nom => [poste, téléphone, accord]
        foreach ([
            'IRIS' => [$soundDuty, '+33639980001', true],
            'JULES' => [$soundDuty, '+33639980002', true], // WhatsApp refuse
            'KARL' => [$soundDuty, null, true],            // pas de numéro
            'LÉA' => [null, '+33639980004', true],    // pas de poste : pas bénévole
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

    public function testChaqueBenevoleRecoitSonLien(): void
    {
        $summary = $this->step()->run($this->period);

        self::assertSame('1 lien(s) envoyé(s) : 1 par WhatsApp. À prévenir autrement (impossible à joindre : Karl (WhatsApp sans numéro) ; envoi refusé : Jules).', $summary);
        self::assertSame([['+33639980001', LinkSending::TEMPLATE, 'fr', ['Iris', 'janvier – mars 2027']]], $this->whatsapp->messages);

        // Le bouton ouvre la page personnelle d'Iris.
        $this->client->restart();
        $this->client->request('GET', '/disponibilites/'.$this->whatsapp->links[0]);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#bandeau', 'Bonjour Iris');

        // Le lien de Jules n'est parti nulle part : il est révoqué.
        $jules = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'JULES']);
        foreach ($this->em->getRepository(\App\Entity\AvailabilityLink::class)->findBy(['person' => $jules]) as $link) {
            self::assertFalse($link->isValid(new \DateTimeImmutable('2026-12-02 10:00')));
        }
        $alerts = array_map(fn (\App\Entity\Alert $a) => $a->getMessage(), $this->em->getRepository(\App\Entity\Alert::class)->findAll());
        self::assertCount(1, $alerts);
        self::assertStringContainsString('Karl', $alerts[0]);

        // Suivi : où en est chacun.
        self::connect($this->client);
        $crawler = $this->client->request('GET', '/trimestres/2027-T1/disponibilites');
        $sending = fn (string $name) => $crawler->filter('tr[data-personne]')->reduce(fn ($tr) => str_contains($tr->text(), $name))->filter('[data-envoi]')->text();
        self::assertStringContainsString('envoyé', $sending('Iris'));
        self::assertStringContainsString('refusé', $sending('Jules'));
        self::assertSame('sans numéro ou accord', $sending('Karl'));
        self::assertSame('—', $sending('Léa'));
    }

    public function testRelanceeLEtapeNEcritPasDeuxFois(): void
    {
        $this->step()->run($this->period);
        $this->whatsapp->refused = null;
        $summary = $this->step()->run($this->period);

        self::assertStringStartsWith('1 lien(s) envoyé(s) : 1 par WhatsApp. 1 déjà envoyé(s) avant.', $summary);
        self::assertSame(['+33639980001', '+33639980002'], array_column($this->whatsapp->messages, 0), 'Jules, refusé la première fois, reçoit le sien.');
    }

    public function testToutRefuseLEtapeEstEnErreur(): void
    {
        $this->whatsapp->refused = '+33639980001';
        $jules = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'JULES']);
        $jules->giveWhatsappConsent(false);
        $this->em->flush();

        // Sans doute le modèle pas encore approuvé : la tâche horaire réessaiera.
        $cycle = static::getContainer()->get(QuarterCycle::class);
        try {
            $cycle->launch('disponibilites', $this->period);
            self::fail('L’étape aurait dû échouer.');
        } catch (\RuntimeException $e) {
            self::assertStringStartsWith('aucun lien envoyé', $e->getMessage());
        }
        $step = $cycle->schedule($this->period, new \DateTimeImmutable('2026-12-02'))[1];
        self::assertSame('erreur', $step['etat']);
    }

    public function testUneReponseAuLienNEstPasUneReponseAUnRappel(): void
    {
        $this->step()->run($this->period);
        $message = $this->em->getRepository(\App\Entity\SentMessage::class)->findOneBy(['externalId' => 'wamid.1']);
        self::assertSame(\App\Entity\SentMessage::SUBJECT_AVAILABILITY, $message->getSubject());
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        self::assertSame([], $this->em->getRepository(\App\Entity\SentMessage::class)->remindedDays($iris, new \DateTimeImmutable('2026-01-01')));
    }

    public function testSoumettreLeModeleAvecSonBoutonLien(): void
    {
        $crawler = $this->client->request('GET', '/parametres/messages/disponibilites');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#apercu-whatsapp', 'Mes disponibilités');
        $crawler = $this->client->request('GET', $crawler->filter('#etat-whatsapp [data-url]')->attr('data-url'));
        self::assertSelectorTextContains('body', 'n’existe pas encore');
        $this->client->submit($crawler->selectButton('Soumettre à Meta')->form());
        self::assertResponseRedirects('/parametres/messages/disponibilites');

        self::assertSame(LinkSending::TEMPLATE, $this->whatsapp->submitted[0][1]);
        self::assertSame([], $this->whatsapp->submitted[0][5]);
        self::assertSame(['texte' => 'Mes disponibilités', 'adresse' => 'http://localhost/disponibilites/{{1}}', 'exemple' => 'http://localhost/disponibilites/exemple'], $this->whatsapp->submittedLinks[0]);

        $this->client->request('GET', '/parametres/messages/inconnu');
        self::assertResponseStatusCodeSame(404);
    }
}
