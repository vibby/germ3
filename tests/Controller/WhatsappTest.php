<?php

namespace App\Tests\Controller;

use App\Entity\SentMessage;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Planning\Synchronisation\Synchroniseur;
use App\Reglages\Reglages;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use App\Tests\Support\FauxSheets;
use App\Tests\Support\FauxWhatsapp;
use App\Whatsapp\ReglagesWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class WhatsappTest extends WebTestCase
{
    use BaseVide;
    use Connexion;
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private FauxWhatsapp $whatsapp;
    private string $adresse;

    protected function setUp(): void
    {
        $this->client = self::connecter(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        self::mockTime('2027-01-10 12:00');
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        $this->connaitreLesBenevoles($this->em);
        $this->whatsapp = $c->get(FauxWhatsapp::class);
        $c->get(FauxSheets::class)->fichiers['sheet-de-test-0000000000'] = FauxSheets::planning();
        $trimestre = new \App\Entity\Quarter('T1', 'sheet-de-test-0000000000');
        $this->em->persist($trimestre);
        $this->em->flush();
        $c->get(Synchroniseur::class)->tirer($trimestre);
        // Le 16 : Iris et Hugo à la sono, Gaspard au diaporama, Félix à la vidéo.
        foreach (['IRIS' => '+33639980001', 'HUGO' => '+33639980002', 'GASPARD' => '+33639980003'] as $nom => $numero) {
            $personne = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => $nom]);
            $personne->setPhone($numero);
            $personne->giveWhatsappConsent('GASPARD' !== $nom);
        }
        $this->em->flush();
        $this->adresse = '/rappels/'.$trimestre->getId().'/2027-01-16';
    }

    private function configurer(): void
    {
        $crawler = $this->client->request('GET', '/parametres');
        $this->client->submit($crawler->selectButton('Enregistrer WhatsApp')->form(['id_numero' => '123456789', 'jeton' => 'jeton-secret']));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash', 'Réglages WhatsApp enregistrés');
    }

    public function testRappelsAutomatiquesAJ14EtJ3(): void
    {
        $this->configurer();
        $rappels = static::getContainer()->get(\App\Whatsapp\Rappels::class);
        $numeros = fn () => array_column($this->whatsapp->messages, 0);

        // Le 10, J-6 du 16 : l'échéance J-14 est passée, Iris et Hugo n'ont rien reçu.
        // Gaspard n'a pas donné son accord.
        self::assertSame(2, $rappels->envoyerLesDus()['envoyes']);
        self::assertSame(['+33639980002', '+33639980001'], $numeros());
        // Le passage suivant ne renvoie rien.
        self::assertSame(0, $rappels->envoyerLesDus()['envoyes']);

        // Hugo s'est désisté : à J-3, seule Iris est rappelée.
        foreach ($this->em->getRepository(\App\Entity\Assignment::class)->findBy(['person' => $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'HUGO'])]) as $place) {
            $place->setStatus(\App\Planning\Statut::Refuse);
        }
        $this->em->flush();
        self::mockTime('2027-01-13 22:00');
        self::assertSame(0, $rappels->envoyerLesDus()['envoyes'], 'pas de message la nuit');
        self::mockTime('2027-01-14 08:00');
        self::assertSame(1, $rappels->envoyerLesDus()['envoyes']);
        self::assertSame(['+33639980002', '+33639980001', '+33639980001'], $numeros());
        self::assertSame(0, $rappels->envoyerLesDus()['envoyes']);
    }

    public function testReglagesEtMessageDEssai(): void
    {
        $this->configurer();
        self::assertStringNotContainsString('jeton-secret', $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('jeton-secret', static::getContainer()->get(Reglages::class)->brut('whatsapp_jeton'));

        $this->client->submitForm('Envoyer un essai', ['numero' => '06 39 98 00 09']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-succes', 'essai accepté');
        self::assertSame(['+33639980009', 'rappel_planning', 'fr'], \array_slice($this->whatsapp->messages[0], 0, 3));
    }

    public function testEssaiAvecLeModeleHelloWorldDeMeta(): void
    {
        $this->configurer();
        $this->client->submitForm('Enregistrer le modèle', ['modele' => 'hello_world']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-succes', 'Modèle du rappel enregistré');

        $this->client->submitForm('Envoyer un essai', ['numero' => '06 39 98 00 09']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-succes', 'essai accepté');
        self::assertSame(['+33639980009', 'hello_world', 'en_US', []], $this->whatsapp->messages[0]);
    }

    public function testLeModeleEtLAccesSEnregistrentSeparement(): void
    {
        $this->configurer();
        $this->client->submitForm('Enregistrer le modèle', ['modele' => 'autre_rappel']);
        $this->client->followRedirect();
        $this->client->submitForm('Enregistrer le modèle', ['modele' => 'Nom Refusé']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-erreur', 'minuscules');
        $this->client->submitForm('Enregistrer WhatsApp', ['id_numero' => '555555555', 'jeton' => '']);

        $reglages = static::getContainer()->get(ReglagesWhatsapp::class);
        self::assertSame(['555555555', 'jeton-secret', 'autre_rappel'], [$reglages->idNumero(), $reglages->jeton(), $reglages->modele()]);
    }

    public function testSansReglagesRienNePart(): void
    {
        $crawler = $this->client->request('GET', $this->adresse);

        // Les rappels par e-mail peuvent partir ; ceux par WhatsApp, non.
        self::assertSelectorTextContains('.g-flash', 'pour WhatsApp, configurez-le');
        self::assertStringContainsString('WhatsApp n’est pas configuré', implode(' ', $crawler->filter('.g-rappel')->each(fn ($n) => $n->text())));
        self::assertSame($crawler->filter('input[name="personnes[]"]')->count(), $crawler->filter('input[name="personnes[]"][disabled]')->count());
        $this->client->submit($crawler->selectButton('Envoyer aux personnes cochées')->form());
        self::assertSame([], $this->whatsapp->messages);
    }

    public function testRappelsDUnSamedi(): void
    {
        $this->configurer();
        $this->whatsapp->refuse = '+33639980002';
        $crawler = $this->client->request('GET', $this->adresse);
        self::assertSame(2, $crawler->filter('input[type=checkbox][disabled]')->count());
        self::assertSelectorTextContains('form', 'WhatsApp sans son accord');
        self::assertSelectorTextContains('form', 'WhatsApp sans numéro');
        $formulaire = $crawler->selectButton('Envoyer aux personnes cochées')->form();

        $this->client->submit($formulaire);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-succes', '1 rappel(s) envoyé(s)');
        self::assertSelectorTextContains('.is-erreur', 'HUGO : Refusé par WhatsApp');
        self::assertSame([['+33639980001', 'rappel_planning', 'fr', ['Iris', 'samedi 16 janv.', 'sonorisation']]], $this->whatsapp->messages);
        self::assertSame(2, $this->em->getRepository(\App\Entity\SentMessage::class)->count([]));

        // Un double envoi du formulaire ne réécrit pas à Iris ; Hugo, refusé, est réessayé.
        $this->whatsapp->refuse = null;
        $this->client->submit($formulaire);
        self::assertSame(['+33639980001', '+33639980002'], array_column($this->whatsapp->messages, 0));
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('form', 'déjà envoyé le');
        self::assertSame(0, $crawler->filter('input[type=checkbox][checked]')->count());
    }

    public function testUnSamediPasseNEnvoieRien(): void
    {
        $this->configurer();
        self::mockTime('2027-01-17 08:00');
        $crawler = $this->client->request('GET', $this->adresse);
        $this->client->submit($crawler->selectButton('Envoyer aux personnes cochées')->form());

        self::assertSame([], $this->whatsapp->messages);
        $this->client->request('GET', '/rappels/1/2027-01-17');
        self::assertResponseStatusCodeSame(404);
    }
}
