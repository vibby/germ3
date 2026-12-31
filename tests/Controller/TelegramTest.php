<?php

namespace App\Tests\Controller;

use App\Entity\Assignment;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Messagerie\Reponse;
use App\Planning\Statut;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Trimestre\GenerateurTrimestre;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Telegram\ReceptionTelegram;
use App\Telegram\ReglagesTelegram;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use App\Tests\Support\FauxSheets;
use App\Tests\Support\FauxTelegram;
use App\Tests\Support\FauxWhatsapp;
use App\Whatsapp\Rappels;
use App\Whatsapp\ReglagesWhatsapp;
use App\Whatsapp\Remplacements;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class TelegramTest extends WebTestCase
{
    use BaseVide;
    use ClockSensitiveTrait;
    use Connexion;

    private const SAMEDI = '2027-01-16';
    private const CHAT_IRIS = '700001';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private FauxTelegram $telegram;
    private FauxWhatsapp $whatsapp;
    private \App\Entity\Quarter $trimestre;

    protected function setUp(): void
    {
        $this->client = self::connecter(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        self::mockTime('2027-01-10 12:00');
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        $this->telegram = $c->get(FauxTelegram::class);
        $this->telegram->vider();
        $this->whatsapp = $c->get(FauxWhatsapp::class);
        $this->whatsapp->messages = $this->whatsapp->textes = [];
        $c->get(ReglagesWhatsapp::class)->enregistrer('123456', 'jeton', 'rappel_planning', '654321');

        $sono = $this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => 'sonorisation']);
        foreach (['IRIS' => '+33639980001', 'JULES' => '+33639980002', 'KARL' => '+33639980003'] as $nom => $telephone) {
            $personne = new \App\Entity\Person($nom);
        $personne->identify(mb_convert_case($personne->getName(), \MB_CASE_TITLE), 'Test');
            $personne->setRoles([$sono->getRole()]);
            $personne->setPhone($telephone);
            $personne->giveWhatsappConsent(true);
            $this->em->persist($personne);
        }
        $this->em->flush();
        $this->trimestre = $c->get(GenerateurTrimestre::class)->genererVierge(new PeriodeTrimestre(2027, 1));
        $c->get(FauxSheets::class)->taper($this->trimestre->getSpreadsheetId(), 'E9', 'IRIS');
        $c->get(Synchroniseur::class)->tirer($this->trimestre);
    }

    private function personne(string $nom): \App\Entity\Person
    {
        $this->em->clear();

        return $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => $nom]);
    }

    private function relierLeBot(): void
    {
        $crawler = $this->client->request('GET', '/parametres');
        $this->client->submit($crawler->selectButton('Relier le bot Telegram')->form(['jeton' => '123:abc']));
        $this->client->followRedirect();
    }

    /** @param array<mixed> $notification */
    private function notifier(array $notification, ?string $secret = null): void
    {
        $this->client->request('POST', '/webhook/telegram', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => $secret ?? static::getContainer()->get(ReglagesTelegram::class)->secretWebhook(),
        ], content: json_encode($notification));
    }

    private function ecrire(string $chat, string $texte): void
    {
        $this->notifier(['update_id' => 1, 'message' => ['message_id' => 1, 'chat' => ['id' => (int) $chat, 'type' => 'private'], 'from' => ['id' => (int) $chat], 'text' => $texte]]);
        self::assertResponseIsSuccessful();
    }

    private function cliquer(string $chat, string $donnees): void
    {
        $this->notifier(['update_id' => 2, 'callback_query' => ['id' => 'clic-'.\count($this->telegram->clics), 'from' => ['id' => (int) $chat], 'data' => $donnees]]);
        self::assertResponseIsSuccessful();
    }

    /** Iris ouvre le bot par le lien créé depuis sa fiche. */
    private function inscrireIris(): void
    {
        $this->relierLeBot();
        $crawler = $this->client->request('GET', '/personnes/'.$this->personne('IRIS')->getId());
        $this->client->submit($crawler->selectButton('Créer le lien Telegram')->form());
        $crawler = $this->client->followRedirect();
        $lien = $crawler->filter('.g-flash input')->attr('value');
        self::assertSame(1, preg_match('#^https://t\.me/germ_essai_bot\?start=([A-Za-z0-9_-]{20,64})$#', $lien, $m), $lien);
        $this->ecrire(self::CHAT_IRIS, '/start '.$m[1]);
    }

    public function testRelierLeBot(): void
    {
        $crawler = $this->client->request('GET', '/parametres');
        $this->client->submit($crawler->selectButton('Relier le bot Telegram')->form(['jeton' => 'mauvais']));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash', 'Telegram refuse ce jeton');
        self::assertFalse(static::getContainer()->get(ReglagesTelegram::class)->estConfigure());

        $this->relierLeBot();
        self::assertSelectorTextContains('.g-flash', 'Bot Telegram @germ_essai_bot relié à germ.');
        $reglages = static::getContainer()->get(ReglagesTelegram::class);
        self::assertSame([['http://localhost/webhook/telegram', $reglages->secretWebhook()]], $this->telegram->webhooks);
        self::assertSame(48, \strlen($reglages->secretWebhook()));

        // Sans le secret, Telegram n'est pas reconnu.
        $this->notifier(['message' => ['chat' => ['id' => 1, 'type' => 'private'], 'text' => '/start x']], 'faux');
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->telegram->messages);
    }

    public function testInscriptionParLeLienDeLaFiche(): void
    {
        $this->inscrireIris();
        $iris = $this->personne('IRIS');
        self::assertSame(self::CHAT_IRIS, $iris->getTelegramChat());
        self::assertTrue($iris->receivesByTelegram());
        self::assertStringStartsWith('Bonjour Iris, c’est Onésime', end($this->telegram->messages)[1]);

        // Le lien ne resert pas ; un autre texte n'est pas lu.
        $this->ecrire('700002', '/start '.str_repeat('x', 30));
        self::assertSame(['700002', 'Ce lien ne marche plus, ou il est incomplet. Demande un nouveau lien à ton responsable de planning.', []], end($this->telegram->messages));
        // Un texte écrit au bot arrive dans Messages ; le même, renvoyé par Telegram, une seule fois.
        $this->ecrire(self::CHAT_IRIS, 'Je serai en retard samedi');
        $this->ecrire(self::CHAT_IRIS, 'Je serai en retard samedi');
        // Le bot ne sait pas répondre : une seule réponse, avec deux boutons vers les pages personnelles.
        self::assertCount(1, array_filter($this->telegram->messages, fn ($m) => \App\Messagerie\EspacePersonnel::TEXTE === $m[1]));
        [, $texte, $boutons] = end($this->telegram->messages);
        self::assertSame(\App\Messagerie\EspacePersonnel::TEXTE, $texte);
        self::assertSame(['Tes prochains services', 'Modifier tes paramètres'], array_column($boutons, 'texte'));
        self::assertMatchesRegularExpression('#/mes-services/[A-Za-z0-9_-]{40,}$#', $boutons[0]['adresse']);
        $crawler = $this->client->request('GET', '/messages');
        self::assertCount(1, $crawler->filter('.g-message'));
        self::assertSelectorTextContains('.g-message', 'Iris');
        self::assertSelectorTextContains('.g-message', 'Telegram');
        self::assertSelectorTextContains('.g-message__texte', 'Je serai en retard samedi');
        self::assertSelectorNotExists('#a-traiter');
        // D'une conversation inconnue, rien n'est gardé.
        $this->ecrire('700002', 'Bonjour');
        self::assertSame(ReceptionTelegram::INCONNU, end($this->telegram->messages)[1]);
        self::assertCount(1, $this->client->request('GET', '/messages')->filter('.g-message'));

        $crawler = $this->client->request('GET', '/personnes/'.$iris->getId());
        self::assertSelectorTextContains('[aria-labelledby="telegram"]', 'a ouvert le bot');
        self::assertSame('telegram', $crawler->filter('input[name=canal][checked]')->attr('value'));

        $this->ecrire(self::CHAT_IRIS, '/stop');
        self::assertNull($this->personne('IRIS')->getTelegramChat());
    }

    public function testRappelEtDesistementParTelegram(): void
    {
        $this->inscrireIris();
        $this->telegram->messages = [];
        $rappels = static::getContainer()->get(Rappels::class);
        $iris = $this->personne('IRIS');
        $envoi = $rappels->envoyer($this->trimestre, self::SAMEDI, [$iris->getId() => 0]);
        self::assertSame(1, $envoi['envoyes']);
        self::assertSame([], $this->whatsapp->messages);
        [$chat, $texte, $boutons] = $this->telegram->messages[0];
        self::assertSame(self::CHAT_IRIS, $chat);
        self::assertStringContainsString('tu es au planning du samedi 16 janv. pour sonorisation', $texte);
        self::assertSame(['Je confirme', 'Je ne suis plus disponible'], array_column($boutons, 'texte'));

        // Un bouton venu d'une autre conversation ne compte pas.
        $this->cliquer('700009', $boutons[1]['reponse']);
        self::assertSame('Ce bouton ne marche plus.', end($this->telegram->clics)[1]);
        $this->cliquer(self::CHAT_IRIS, str_replace(':indisponible', ':remplace', $boutons[1]['reponse']));
        self::assertSame('Ce bouton ne marche plus.', end($this->telegram->clics)[1]);

        $this->cliquer(self::CHAT_IRIS, $boutons[1]['reponse']);
        $this->em->clear();
        $place = $this->em->getRepository(\App\Entity\Assignment::class)->findOneBy(['date' => new \DateTimeImmutable(self::SAMEDI)]);
        self::assertSame(Statut::Refuse, $place->getStatus());
        self::assertStringContainsString('ta place est libérée', end($this->telegram->messages)[1]);
        $demandes = array_filter($this->whatsapp->messages, fn ($m) => Remplacements::MODELE === $m[1]);
        self::assertSame(['+33639980002', '+33639980003'], array_values(array_column($demandes, 0)));

        // La fiche d'Iris montre son message et sa réponse par le bouton.
        $this->ecrire(self::CHAT_IRIS, 'Désolée, je serai absente');
        $crawler = $this->client->request('GET', '/personnes/'.$this->personne('IRIS')->getId());
        $historique = $crawler->filter('[data-historique]')->each(fn ($n) => $n->text());
        self::assertCount(2, $historique);
        self::assertStringContainsString('Désolée, je serai absente', $historique[0]);
        self::assertStringContainsString('bouton Telegram', $historique[1]);
        self::assertStringContainsString('Je ne suis plus disponible', $historique[1]);
        self::assertStringContainsString('pour le 16/01/2027', $historique[1]);

        // La page des rappels dit par où le message est parti.
        $this->client->request('GET', '/rappels/'.$this->trimestre->getId().'/'.self::SAMEDI);
        self::assertSelectorTextContains('.g-rappel', 'par Telegram');
        self::assertSelectorTextContains('.g-rappel', 'envoyé par Telegram');
    }

    /** L'admin renseigne l'e-mail et coche l'invitation ; la personne reçoit son lien. */
    private function inviter(string $nom, string $email): string
    {
        $crawler = $this->client->request('GET', '/personnes/'.$this->personne($nom)->getId());
        $formulaire = $crawler->selectButton('Enregistrer')->form(['email' => $email]);
        $formulaire['inviter']->tick();
        $this->client->submit($formulaire);
        self::assertResponseRedirects('/personnes');
        $courriel = self::getMailerMessages()[0];
        self::assertSame('Planning : comment veux-tu recevoir tes messages ?', $courriel->getSubject());
        self::assertSame('Onésime, assistant eADN', $courriel->getFrom()[0]->getName());
        self::assertSame(1, preg_match('#https?://\S+/inscription/\S+#', $courriel->getTextBody(), $m), $courriel->getTextBody());
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Invitation envoyée à '.$email, implode(' ', $crawler->filter('.g-flash')->each(fn ($n) => $n->text())));

        return parse_url($m[0], \PHP_URL_PATH);
    }

    public function testLaPersonneChoisitWhatsappElleMeme(): void
    {
        $karl = $this->personne('KARL');
        $karl->setPhone(null);
        $karl->giveWhatsappConsent(false);
        $this->em->flush();
        $lien = $this->inviter('KARL', 'karl@example.org');

        $crawler = $this->client->request('GET', $lien);
        self::assertResponseIsSuccessful();
        self::assertSame('noindex, nofollow', $this->client->getResponse()->headers->get('X-Robots-Tag'));
        // Sans bot relié, Telegram n'est pas proposé.
        self::assertSame(['whatsapp', 'email'], $crawler->filter('input[name=canal]')->each(fn ($n) => $n->attr('value')));

        $this->client->submit($crawler->selectButton('Enregistrer mes choix')->form(['canal' => 'whatsapp']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.g-flash', 'indique ton numéro');
        $crawler = $this->client->submit($crawler->selectButton('Enregistrer mes choix')->form(['canal' => 'whatsapp', 'telephone' => '06 39 98 00 07']));
        self::assertSelectorTextContains('.g-flash', 'coche la case');

        $formulaire = $crawler->selectButton('Enregistrer mes choix')->form(['canal' => 'whatsapp', 'telephone' => '06 39 98 00 07']);
        $formulaire['accord_whatsapp']->tick();
        $this->client->submit($formulaire);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#merci', 'Tu recevras les messages par WhatsApp');
        $karl = $this->personne('KARL');
        self::assertSame('+33639980007', $karl->getPhone());
        self::assertNotNull($karl->getWhatsappConsentAt());
        self::assertNotNull($karl->getSignedUpAt());

        $this->client->request('GET', '/personnes/'.$karl->getId());
        self::assertSelectorTextContains('#etat-inscription', 'A fait ses choix le');

        // Un lien inventé ne mène nulle part.
        $this->client->request('GET', '/inscription/inconnu');
        self::assertResponseStatusCodeSame(404);
    }

    public function testLaPersonneChoisitTelegram(): void
    {
        $this->relierLeBot();
        $lien = $this->inviter('JULES', 'jules@example.org');
        $crawler = $this->client->request('GET', $lien);
        $this->client->submit($crawler->selectButton('Enregistrer mes choix')->form(['canal' => 'telegram', 'telephone' => '']));
        $crawler = $this->client->followRedirect();
        self::assertTrue($this->personne('JULES')->receivesByTelegram());
        self::assertSelectorTextContains('[aria-labelledby="etape-telegram"]', 'Ouvrir Telegram');

        $adresse = $crawler->filter('#ouvrir-telegram')->attr('href');
        self::assertSame(1, preg_match('#start=(\S+)$#', $adresse, $m));
        $this->ecrire('700003', '/start '.$m[1]);
        self::assertSame('700003', $this->personne('JULES')->getTelegramChat());
        $this->client->request('GET', $lien);
        self::assertSelectorTextContains('.g-flash', 'Le bot Telegram est bien relié.');
    }

    public function testInviterDemandeUneAdresse(): void
    {
        $crawler = $this->client->request('GET', '/personnes/'.$this->personne('KARL')->getId());
        $formulaire = $crawler->selectButton('Enregistrer')->form();
        $formulaire['inviter']->tick();
        $this->client->submit($formulaire);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-erreur', 'adresse e-mail pour lui envoyer l’invitation');
        self::assertSame([], self::getMailerMessages());
    }

    public function testSansConversationPasDeMessage(): void
    {
        $this->relierLeBot();
        $iris = $this->personne('IRIS');
        $iris->chooseChannel(\App\Entity\Person::CHANNEL_TELEGRAM);
        $this->em->flush();
        $prepare = static::getContainer()->get(Rappels::class)->preparer($this->trimestre, self::SAMEDI);
        self::assertSame('n’a pas encore ouvert le bot Telegram', $prepare[$iris->getId()]['empechement']);
        self::assertSame('r:abc:confirme', Reponse::donneesDuBouton('abc', Reponse::CONFIRME));
        self::assertNull(Reponse::lireLeBouton('r:abc:autre'));
    }
}
