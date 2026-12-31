<?php

namespace App\Tests\Controller;

use App\Entity\Alert;
use App\Entity\AvailabilityLink;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Entity\Duty;
use App\Planning\Cycle\CycleTrimestre;
use App\Planning\Cycle\EnvoiDesLiens;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use App\Tests\Support\FauxWhatsapp;
use App\Whatsapp\ReglagesWhatsapp;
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
    private PeriodeTrimestre $periode;

    protected function setUp(): void
    {
        $this->client = self::connecter(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        self::mockTime('2026-12-02 09:00');
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        $this->whatsapp = $c->get(FauxWhatsapp::class);
        $this->whatsapp->messages = $this->whatsapp->liens = $this->whatsapp->soumis = $this->whatsapp->liensSoumis = [];
        $this->whatsapp->refuse = '+33639980002';
        $this->whatsapp->modele = null;
        $c->get(ReglagesWhatsapp::class)->enregistrer('123456', 'jeton', 'rappel_planning', '654321');
        $this->periode = new PeriodeTrimestre(2027, 1);

        $sono = $this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => 'sonorisation']);
        // nom => [poste, téléphone, accord]
        foreach ([
            'IRIS' => [$sono, '+33639980001', true],
            'JULES' => [$sono, '+33639980002', true], // WhatsApp refuse
            'KARL' => [$sono, null, true],            // pas de numéro
            'LÉA' => [null, '+33639980004', true],    // pas de poste : pas bénévole
        ] as $nom => [$poste, $telephone, $accord]) {
            $personne = new \App\Entity\Person($nom);
            $personne->setRoles(null === $poste ? [] : [$poste->getRole()]);
            $personne->setPhone($telephone);
            $personne->giveWhatsappConsent($accord);
            $this->em->persist($personne);
        }
        $this->em->flush();
    }

    private function etape(): EnvoiDesLiens
    {
        return static::getContainer()->get(EnvoiDesLiens::class);
    }

    public function testChaqueBenevoleRecoitSonLien(): void
    {
        $resume = $this->etape()->executer($this->periode);

        self::assertSame('1 lien(s) envoyé(s) : 1 par WhatsApp. À prévenir autrement (impossible à joindre : Karl (WhatsApp sans numéro) ; envoi refusé : Jules).', $resume);
        self::assertSame([['+33639980001', EnvoiDesLiens::MODELE, 'fr', ['Iris', 'janvier – mars 2027']]], $this->whatsapp->messages);

        // Le bouton ouvre la page personnelle d'Iris.
        $this->client->restart();
        $this->client->request('GET', '/disponibilites/'.$this->whatsapp->liens[0]);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#bandeau', 'Bonjour Iris');

        // Le lien de Jules n'est parti nulle part : il est révoqué.
        $jules = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'JULES']);
        foreach ($this->em->getRepository(\App\Entity\AvailabilityLink::class)->findBy(['person' => $jules]) as $lien) {
            self::assertFalse($lien->isValid(new \DateTimeImmutable('2026-12-02 10:00')));
        }
        $alertes = array_map(fn (\App\Entity\Alert $a) => $a->getMessage(), $this->em->getRepository(\App\Entity\Alert::class)->findAll());
        self::assertCount(1, $alertes);
        self::assertStringContainsString('Karl', $alertes[0]);

        // Suivi : où en est chacun.
        self::connecter($this->client);
        $crawler = $this->client->request('GET', '/trimestres/2027-T1/disponibilites');
        $envoi = fn (string $nom) => $crawler->filter('tr[data-personne]')->reduce(fn ($tr) => str_contains($tr->text(), $nom))->filter('[data-envoi]')->text();
        self::assertStringContainsString('envoyé', $envoi('Iris'));
        self::assertStringContainsString('refusé', $envoi('Jules'));
        self::assertSame('sans numéro ou accord', $envoi('Karl'));
        self::assertSame('—', $envoi('Léa'));
    }

    public function testRelanceeLEtapeNEcritPasDeuxFois(): void
    {
        $this->etape()->executer($this->periode);
        $this->whatsapp->refuse = null;
        $resume = $this->etape()->executer($this->periode);

        self::assertStringStartsWith('1 lien(s) envoyé(s) : 1 par WhatsApp. 1 déjà envoyé(s) avant.', $resume);
        self::assertSame(['+33639980001', '+33639980002'], array_column($this->whatsapp->messages, 0), 'Jules, refusé la première fois, reçoit le sien.');
    }

    public function testToutRefuseLEtapeEstEnErreur(): void
    {
        $this->whatsapp->refuse = '+33639980001';
        $jules = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'JULES']);
        $jules->giveWhatsappConsent(false);
        $this->em->flush();

        // Sans doute le modèle pas encore approuvé : la tâche horaire réessaiera.
        $cycle = static::getContainer()->get(CycleTrimestre::class);
        try {
            $cycle->lancer('disponibilites', $this->periode);
            self::fail('L’étape aurait dû échouer.');
        } catch (\RuntimeException $e) {
            self::assertStringStartsWith('aucun lien envoyé', $e->getMessage());
        }
        $etape = $cycle->calendrier($this->periode, new \DateTimeImmutable('2026-12-02'))[1];
        self::assertSame('erreur', $etape['etat']);
    }

    public function testUneReponseAuLienNEstPasUneReponseAUnRappel(): void
    {
        $this->etape()->executer($this->periode);
        $message = $this->em->getRepository(\App\Entity\SentMessage::class)->findOneBy(['externalId' => 'wamid.1']);
        self::assertSame(\App\Entity\SentMessage::SUBJECT_AVAILABILITY, $message->getSubject());
        $iris = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'IRIS']);
        self::assertSame([], $this->em->getRepository(\App\Entity\SentMessage::class)->joursRappeles($iris, new \DateTimeImmutable('2026-01-01')));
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

        self::assertSame(EnvoiDesLiens::MODELE, $this->whatsapp->soumis[0][1]);
        self::assertSame([], $this->whatsapp->soumis[0][5]);
        self::assertSame(['texte' => 'Mes disponibilités', 'adresse' => 'http://localhost/disponibilites/{{1}}', 'exemple' => 'http://localhost/disponibilites/exemple'], $this->whatsapp->liensSoumis[0]);

        $this->client->request('GET', '/parametres/messages/inconnu');
        self::assertResponseStatusCodeSame(404);
    }
}
