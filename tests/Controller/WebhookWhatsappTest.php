<?php

namespace App\Tests\Controller;

use App\Entity\Affectation;
use App\Entity\Alerte;
use App\Entity\MessageRecu;
use App\Entity\MessageWhatsapp;
use App\Entity\Personne;
use App\Entity\Role;
use App\Entity\Trimestre;
use App\Planning\Statut;
use App\Reglages\Reglages;
use App\Tests\Support\BaseVide;
use App\Tests\Support\FauxWhatsapp;
use App\Whatsapp\ReglagesWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class WebhookWhatsappTest extends WebTestCase
{
    use BaseVide;
    use ClockSensitiveTrait;

    private const SECRET = '0123456789abcdef0123456789abcdef';
    private const COMPTE = ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'germ'];

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        // Sans compte, comme Meta.
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        $iris = new Personne('IRIS');
        $iris->setTelephone('+33639980001');
        $this->em->persist($iris);
        $this->em->flush();
    }

    private function configurer(): string
    {
        $reglages = static::getContainer()->get(ReglagesWhatsapp::class);
        $reglages->enregistrerReception(self::SECRET);

        return $reglages->jetonVerification();
    }

    /** @param array<mixed> $valeur */
    private function notifier(array $valeur, ?string $secret = self::SECRET): int
    {
        $corps = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => 'messages', 'value' => $valeur]]]]]);
        $entetes = null === $secret ? [] : ['HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $corps, $secret)];
        $this->client->request('POST', '/webhook/whatsapp', server: ['CONTENT_TYPE' => 'application/json'] + $entetes, content: $corps);

        return $this->client->getResponse()->getStatusCode();
    }

    /** @return array<mixed> */
    private static function texte(string $id, string $texte, ?string $numero = '33639980001'): array
    {
        return [
            'contacts' => [['profile' => ['name' => 'Iris W'], 'user_id' => 'FR.1'] + (null === $numero ? [] : ['wa_id' => $numero])],
            'messages' => [['id' => $id, 'from_user_id' => 'FR.1', 'timestamp' => '1798131600', 'type' => 'text', 'text' => ['body' => $texte]] + (null === $numero ? [] : ['from' => $numero])],
        ];
    }

    /** @return list<MessageRecu> */
    private function recus(): array
    {
        $this->em->clear();

        return $this->em->getRepository(MessageRecu::class)->findBy([], ['id' => 'ASC']);
    }

    public function testVerificationDeLAdresse(): void
    {
        $adresse = '/webhook/whatsapp?hub.mode=subscribe&hub.challenge=1158201444&hub.verify_token=';
        $this->client->request('GET', $adresse);
        self::assertResponseStatusCodeSame(403, 'Rien n’est configuré : un jeton vide ne passe pas.');

        $jeton = $this->configurer();
        $this->client->request('GET', $adresse.'faux');
        self::assertResponseStatusCodeSame(403);
        self::assertSame('', $this->client->getResponse()->getContent());

        $this->client->request('GET', $adresse.$jeton);
        self::assertResponseIsSuccessful();
        self::assertSame('1158201444', $this->client->getResponse()->getContent());
        self::assertResponseHeaderSame('Content-Type', 'text/plain; charset=utf-8');
    }

    public function testRefuseCeQuiNEstPasSigneParMeta(): void
    {
        self::assertSame(403, $this->notifier(self::texte('a', 'x'), ''), 'Aucun secret configuré.');
        $this->configurer();
        self::assertSame(403, $this->notifier(self::texte('a', 'x'), null));
        self::assertSame(403, $this->notifier(self::texte('a', 'x'), 'autre'));
        self::assertSame([], $this->recus());
    }

    public function testEnregistreUnMessageUneSeuleFois(): void
    {
        $this->configurer();
        self::assertSame(200, $this->notifier(self::texte('wamid.1', 'Je ne peux pas samedi 😕')));
        self::assertSame(200, $this->notifier(self::texte('wamid.1', 'Je ne peux pas samedi 😕')));

        $recus = $this->recus();
        self::assertCount(1, $recus);
        self::assertSame('IRIS', $recus[0]->getPersonne()->getNom());
        self::assertSame('Je ne peux pas samedi 😕', $recus[0]->getTexte());
        self::assertSame(1798131600, $recus[0]->getEnvoyeLe()->getTimestamp());

        $this->client->request('GET', '/messages');
        self::assertResponseStatusCodeSame(401);
        $this->client->request('GET', '/messages', server: self::COMPTE);
        self::assertSelectorTextContains('article', 'Je ne peux pas samedi');
        self::assertSelectorTextContains('article', 'Iris');
    }

    public function testReponseAutomatiqueDEssai(): void
    {
        $this->configurer();
        $whatsapp = static::getContainer()->get(FauxWhatsapp::class);
        $this->notifier(self::texte('wamid.1', 'Bonjour'));
        self::assertSame([], $whatsapp->textes, 'Désactivée par défaut.');

        $crawler = $this->client->request('GET', '/parametres', server: self::COMPTE);
        $this->client->submit($crawler->filter('form[action$="reponse-automatique"]')->form(['active' => true]), [], self::COMPTE);

        $this->notifier(self::texte('wamid.2', 'Salut'));
        $this->notifier(self::texte('wamid.2', 'Salut'));
        self::assertSame([['+33639980001', 'Oui']], $whatsapp->textes, 'Une seule fois, même si Meta renvoie la notification.');

        $this->notifier(self::texte('wamid.3', 'Sans numéro', null));
        $whatsapp->refuse = '+33639980001';
        self::assertSame(200, $this->notifier(self::texte('wamid.4', 'Encore')), 'Un refus ne bloque pas la réception.');
        self::assertCount(1, $whatsapp->textes);
        self::assertCount(4, $this->recus());

        $this->client->request('GET', '/parametres', server: self::COMPTE);
        self::assertSelectorTextContains('#derniere-reponse', 'non envoyée. Refusé par WhatsApp : essai (code 1).');
    }

    public function testExpediteurInconnuOuSansNumero(): void
    {
        $this->configurer();
        $this->notifier(self::texte('wamid.1', '<b>Bonjour</b>', '33639980009'));
        $this->notifier(self::texte('wamid.2', 'Oui'));
        // Le numéro n'est plus transmis : reconnue grâce au message précédent.
        $this->notifier(self::texte('wamid.3', 'Encore moi', null));

        [$inconnu, , $sansNumero] = $this->recus();
        self::assertNull($inconnu->getPersonne());
        self::assertNull($sansNumero->getNumero());
        self::assertSame('IRIS', $sansNumero->getPersonne()->getNom());

        $this->client->request('GET', '/messages', server: self::COMPTE);
        self::assertStringContainsString('&lt;b&gt;Bonjour', $this->client->getResponse()->getContent());
        self::assertSelectorTextContains('main', 'pas dans Personnes');
    }

    public function testAutresTypesEtNotificationsInattendues(): void
    {
        $this->configurer();
        $this->notifier(['messages' => [
            ['id' => '1', 'type' => 'button', 'button' => ['text' => 'Je confirme', 'payload' => 'oui']],
            ['id' => '2', 'type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'x', 'title' => 'Non']]],
            ['id' => '3', 'type' => 'image', 'image' => ['id' => '9', 'caption' => 'Regarde']],
            ['id' => '4', 'type' => 'unsupported', 'errors' => [['code' => 131051]]],
            ['type' => 'text'],
            'n’importe quoi',
        ]]);
        self::assertSame(['Je confirme', 'Non', '[image] Regarde', '[message non lisible ici]'], array_map(fn (MessageRecu $m) => $m->getTexte(), $this->recus()));

        self::assertSame(200, $this->notifier(['messages' => 'non', 'statuses' => [['id' => ['a'], 'status' => 3]]]));
    }

    public function testSuitLaRemiseDesRappels(): void
    {
        $this->configurer();
        $iris = $this->em->getRepository(Personne::class)->findOneBy(['nom' => 'IRIS']);
        foreach (['wamid.A', 'wamid.B'] as $id) {
            $message = new MessageWhatsapp($iris, new \DateTimeImmutable('2027-01-16'), 'Bonjour');
            $message->envoye($id);
            $this->em->persist($message);
        }
        $this->em->flush();
        $statut = fn (string $id, string $etat, array $plus = []) => $this->notifier(['statuses' => [['id' => $id, 'status' => $etat, 'timestamp' => '1798131600'] + $plus]]);

        // Dans le désordre : « remis » arrive après « lu ».
        $statut('wamid.A', 'read');
        $statut('wamid.A', 'delivered');
        $statut('wamid.B', 'failed', ['errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]);
        $statut('wamid.B', 'sent');
        self::assertSame(200, $statut('wamid.inconnu', 'sent'));

        $this->em->clear();
        $depot = $this->em->getRepository(MessageWhatsapp::class);
        self::assertSame('lu', $depot->findOneBy(['identifiant' => 'wamid.A'])->getEtatLisible());
        self::assertSame('Non remis : Message undeliverable (code 131026).', $depot->findOneBy(['identifiant' => 'wamid.B'])->getErreur());
    }

    /** Iris est à la première place du premier rôle, et a reçu un rappel, chacun de ces samedis. */
    private function rappeler(string ...$jours): void
    {
        $this->configurer();
        self::mockTime('2027-01-10 12:00');
        $iris = $this->em->getRepository(Personne::class)->findOneBy(['nom' => 'IRIS']);
        $role = $this->em->getRepository(Role::class)->findOneBy([], ['id' => 'ASC']);
        $trimestre = new Trimestre('T1', 'sheet-de-test-0000000000');
        $trimestre->setSamedis($jours);
        $this->em->persist($trimestre);
        foreach ($jours as $jour) {
            $place = new Affectation($trimestre, new \DateTimeImmutable($jour), $role, 0);
            $place->placer($iris, 'IRIS', Affectation::PAR_SHEET);
            $this->em->persist($place);
            $rappel = new MessageWhatsapp($iris, new \DateTimeImmutable($jour), 'Bonjour');
            $rappel->envoye('rappel-'.$jour);
            $this->em->persist($rappel);
        }
        $this->em->flush();
    }

    private function repondre(string $id, string $texte, ?string $cite = null, int $heure = 1799600000, ?string $numero = '33639980001'): void
    {
        $valeur = self::texte($id, $texte, $numero);
        $valeur['messages'][0]['timestamp'] = (string) $heure;
        if (null !== $cite) {
            $valeur['messages'][0] = ['type' => 'button', 'button' => ['text' => $texte, 'payload' => $texte], 'context' => ['id' => $cite]] + $valeur['messages'][0];
        }
        self::assertSame(200, $this->notifier($valeur));
    }

    private function statut(string $jour): Statut
    {
        $this->em->clear();

        return $this->em->getRepository(Affectation::class)->findOneBy(['date' => new \DateTimeImmutable($jour)])->getStatut();
    }

    /** @return list<string> */
    private function alertes(): array
    {
        return array_map(fn (Alerte $a) => $a->getMessage(), $this->em->getRepository(Alerte::class)->findBy([], ['id' => 'ASC']));
    }

    public function testLesBoutonsChangentLeStatutDuBonSamedi(): void
    {
        $this->rappeler('2027-01-16', '2027-01-23');
        // Même sans numéro, le rappel cité dit qui répond.
        $this->repondre('1', 'Je confirme', 'rappel-2027-01-16', numero: null);
        self::assertSame(Statut::Confirme, $this->statut('2027-01-16'));
        self::assertSame(Statut::Planifie, $this->statut('2027-01-23'));
        self::assertSame([], $this->alertes());

        $this->repondre('2', 'Je ne peux pas', 'rappel-2027-01-23');
        $this->repondre('2', 'Je ne peux pas', 'rappel-2027-01-23');
        $this->repondre('3', 'Je ne peux pas', 'rappel-2027-01-23');
        self::assertSame(Statut::Refuse, $this->statut('2027-01-23'));
        self::assertCount(1, $this->alertes());
        self::assertStringContainsString('Iris ne peut pas venir', $this->alertes()[0]);

        $this->client->request('GET', '/planning', server: self::COMPTE);
        self::assertSelectorTextContains('table', 'Iris (désisté)');
        self::assertSelectorTextContains('main', 'Iris ne peut pas venir');
        $this->client->request('GET', '/messages', server: self::COMPTE);
        self::assertSelectorTextContains('main', 'Désisté pour le 23/01/2027');
        $trimestre = $this->em->getRepository(Trimestre::class)->findOneBy([]);
        $this->client->request('GET', '/rappels/'.$trimestre->getId().'/2027-01-23', server: self::COMPTE);
        self::assertSelectorTextContains('form', 'Désisté');
    }

    public function testLaReponseEcriteEnDernierLEmporte(): void
    {
        $this->rappeler('2027-01-16');
        $this->repondre('1', 'Je ne peux pas', 'rappel-2027-01-16', 1799600100);
        $this->repondre('2', 'Je confirme', 'rappel-2027-01-16', 1799600000);
        self::assertSame(Statut::Refuse, $this->statut('2027-01-16'), 'Livrée en retard.');

        $this->repondre('3', 'ok', heure: 1799600200);
        self::assertSame(Statut::Refuse, $this->statut('2027-01-16'), 'Un « ok » isolé n’annule pas un désistement.');

        $this->repondre('4', 'Je confirme', 'rappel-2027-01-16', 1799600300);
        self::assertSame(Statut::Confirme, $this->statut('2027-01-16'));
        self::assertStringContainsString('finalement disponible', $this->alertes()[1]);
    }

    public function testReponseEcriteAuClavier(): void
    {
        $this->rappeler('2027-01-16');
        $this->repondre('1', 'Oui mais pas avant 10 h');
        self::assertSame(Statut::Planifie, $this->statut('2027-01-16'));
        $this->repondre('2', 'Oui !');
        self::assertSame(Statut::Confirme, $this->statut('2027-01-16'));
        $this->repondre('3', 'je ne peux pas.');
        self::assertSame(Statut::Refuse, $this->statut('2027-01-16'));
    }

    public function testDansLeDouteLeStatutNeChangePas(): void
    {
        $this->rappeler('2027-01-16', '2027-01-23');
        $this->repondre('1', 'Oui');
        self::assertSame(Statut::Planifie, $this->statut('2027-01-16'), 'Deux samedis possibles.');
        $this->repondre('2', 'Je confirme', 'message-inconnu');
        self::assertSame(Statut::Planifie, $this->statut('2027-01-16'));

        self::mockTime('2027-01-17 12:00');
        $this->repondre('3', 'Je confirme', 'rappel-2027-01-16');
        self::assertSame(Statut::Planifie, $this->statut('2027-01-16'), 'Samedi passé.');

        $hugo = new Personne('HUGO');
        $hugo->setTelephone('+33639980001');
        $this->em->persist($hugo);
        $this->em->flush();
        $this->repondre('4', 'Oui');
        self::assertSame(Statut::Planifie, $this->statut('2027-01-23'), 'Numéro partagé.');
        self::assertSame([], $this->alertes());
    }

    public function testReglagesDeReception(): void
    {
        $crawler = $this->client->request('GET', '/parametres', server: self::COMPTE);
        $formulaire = $crawler->selectButton('Enregistrer la réception')->form();
        $this->client->submit($formulaire, ['secret' => 'trop court'], self::COMPTE);
        $this->client->request('GET', '/parametres', server: self::COMPTE);
        self::assertSelectorTextContains('.is-erreur', 'clé secrète');

        $this->client->submit($formulaire, ['secret' => self::SECRET], self::COMPTE);
        $this->client->request('GET', '/parametres', server: self::COMPTE);
        $page = $this->client->getResponse()->getContent();
        $jeton = static::getContainer()->get(ReglagesWhatsapp::class)->jetonVerification();
        self::assertSame(40, \strlen($jeton));
        self::assertStringContainsString($jeton, $page);
        self::assertStringContainsString('http://localhost/webhook/whatsapp', $page);
        self::assertStringNotContainsString(self::SECRET, $page);
        self::assertStringNotContainsString(self::SECRET, static::getContainer()->get(Reglages::class)->brut('whatsapp_secret_application'));

        // Réenregistrer garde le jeton déjà donné à Meta.
        $this->client->submit($formulaire, ['secret' => ''], self::COMPTE);
        self::assertSame($jeton, static::getContainer()->get(ReglagesWhatsapp::class)->jetonVerification());
    }
}
