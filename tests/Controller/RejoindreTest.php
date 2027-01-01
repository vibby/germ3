<?php

namespace App\Tests\Controller;

use App\Entity\SignupRequest;
use App\Entity\Person;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class RejoindreTest extends WebTestCase
{
    use BaseVide;
    use Connexion;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        foreach ($this->em->getRepository(\App\Entity\SignupRequest::class)->findAll() as $d) {
            $this->em->remove($d);
        }
        $this->em->flush();
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    private function ask(string $firstName, string $email, string $website = '', string $lastName = 'Test'): void
    {
        $crawler = $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Envoyer ma demande')->form(['prenom' => $firstName, 'nom_de_famille' => $lastName, 'email' => $email, 'site_web' => $website]));
    }

    /** @return list<\App\Entity\SignupRequest> */
    private function requests(): array
    {
        $this->em->clear();

        return $this->em->getRepository(\App\Entity\SignupRequest::class)->findAll();
    }

    public function testUnBenevoleDemandePuisUnAdminValide(): void
    {
        $this->client->request('GET', '/rejoindre');
        self::assertResponseRedirects('/#rejoindre', 301);
        $this->client->request('GET', '/');
        self::assertSelectorExists('a[href="#rejoindre"]');
        self::assertSelectorExists('#rejoindre form');

        $this->ask('Zoé', 'zoe@example.org', '', '');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.g-flash', 'Indique ton nom de famille.');
        $this->ask('Zoé', 'pas-une-adresse');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.g-flash', 'adresse e-mail n’est pas valable');

        $this->ask('Zoé', 'Zoe@Example.org', '', 'Garnier');
        $this->client->followRedirect();
        self::assertSelectorTextContains('#merci', 'ta demande est enregistrée');
        self::assertSame([], self::getMailerMessages(), 'rien avant la validation');
        // La même adresse ne crée pas une deuxième demande.
        $this->ask('Zoé B', 'zoe@example.org');
        self::assertCount(1, $this->requests());

        self::connect($this->client);
        $crawler = $this->client->request('GET', '/personnes');
        self::assertSelectorTextContains('[data-demande]', 'zoe@example.org');
        self::assertSelectorTextContains('[data-demande]', 'Zoé Garnier');
        $this->client->submit($crawler->selectButton('Valider')->form());
        $mail = self::getMailerMessages()[0];
        self::assertSame('Planning : comment veux-tu recevoir tes messages ?', $mail->getSubject());
        self::assertSame('zoe@example.org', $mail->getTo()[0]->getAddress());
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Demande validée : Zoé Garnier a reçu l’e-mail', implode(' ', $crawler->filter('.g-flash')->each(fn ($n) => $n->text())));
        $zoe = $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'ZOÉ']);
        self::assertSame('zoe@example.org', $zoe->getEmail());
        self::assertSame('Zoé Garnier', $zoe->getFullName());
        self::assertNotNull($zoe->getInvitedAt());
        self::assertSame([], $this->requests());
    }

    public function testLesEMailsPartentDansLaLangueDeLaPersonne(): void
    {
        // Zoé fait sa demande sur la page en anglais ; le responsable valide en allemand.
        $this->client->setServerParameter('HTTP_ACCEPT_LANGUAGE', 'en');
        $crawler = $this->client->request('GET', '/');
        $this->client->submit($crawler->selectButton('Send my request')->form(['prenom' => 'Zoé', 'nom_de_famille' => 'Garnier', 'email' => 'zoe@example.org']));
        self::assertSame('en', $this->requests()[0]->getLanguage());

        self::connect($this->client);
        $this->client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie('langue', 'de'));
        $this->client->request('GET', '/personnes');
        self::assertResponseRedirects('/de/personen');
        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->selectButton('Bestätigen')->form());
        $mail = self::getMailerMessages()[0];
        self::assertInstanceOf(\Symfony\Component\Mime\Email::class, $mail);
        self::assertSame('Schedule: how do you want to receive your messages?', $mail->getSubject());
        self::assertStringContainsString('<html lang="en">', (string) $mail->getHtmlBody());
        self::assertStringContainsString('Choose how to receive my messages', (string) $mail->getHtmlBody());

        // Son lien s'ouvre en anglais, même dans un navigateur en français, tant qu'elle ne choisit pas une autre langue.
        self::assertSame(1, preg_match('#https?://[^\s"]+/en/signup/[A-Za-z0-9_-]+#', (string) $mail->getTextBody(), $link));
        $this->client->getCookieJar()->clear();
        $this->client->setServerParameter('HTTP_ACCEPT_LANGUAGE', 'fr');
        $crawler = $this->client->request('GET', $link[0]);
        self::assertSame('en', $crawler->filter('html')->attr('lang'));
        $this->client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie('langue', 'pt'));
        $this->client->request('GET', $link[0]);
        self::assertResponseRedirects(str_replace('/en/signup/', '/pt/inscricao/', $link[0]));
        $crawler = $this->client->followRedirect();
        self::assertSame('pt', $crawler->filter('html')->attr('lang'));
        $this->em->clear();
        self::assertSame('pt', $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['email' => 'zoe@example.org'])->getLanguage());
    }

    public function testRattacherAUneFicheExistanteOuRefuser(): void
    {
        $karl = new \App\Entity\Person('KARL');
        $this->em->persist($karl);
        $this->em->flush();
        $this->ask('Karl', 'karl@example.org');
        $this->ask('Robot', 'robot@example.org', 'http://spam.example');
        $this->ask('Inconnu', 'inconnu@example.org');
        self::assertSame(['karl@example.org', 'inconnu@example.org'], array_map(fn ($d) => $d->getEmail(), $this->requests()), 'le robot ne laisse rien');

        self::connect($this->client);
        $crawler = $this->client->request('GET', '/personnes');
        // La fiche de Karl est proposée d'office.
        $form = $crawler->filter('[data-demande]')->eq(0)->selectButton('Valider')->form();
        self::assertSame((string) $karl->getId(), $form['personne']->getValue());
        $this->client->submit($form);
        self::assertSame('karl@example.org', self::getMailerMessages()[0]->getTo()[0]->getAddress());
        $this->em->clear();
        $karl = $this->em->getRepository(\App\Entity\Person::class)->find($karl->getId());
        self::assertSame('karl@example.org', $karl->getEmail());
        self::assertSame('Karl Test', $karl->getFullName(), 'la fiche à compléter prend le prénom et le nom de la demande');
        self::assertCount(1, $this->em->getRepository(\App\Entity\Person::class)->findAll());

        $crawler = $this->client->request('GET', '/personnes');
        $this->client->submit($crawler->filter('[data-demande]')->selectButton('Refuser')->form());
        self::assertSame([], $this->requests());
        self::assertCount(0, self::getMailerMessages(), 'un refus n’écrit pas');
    }

    public function testCinqDemandesParHeureAuPlus(): void
    {
        for ($i = 1; $i <= 6; ++$i) {
            $this->ask('Personne '.$i, 'p'.$i.'@example.org');
        }
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.g-flash', 'Trop de demandes');
        self::assertCount(5, $this->requests());
    }
}
