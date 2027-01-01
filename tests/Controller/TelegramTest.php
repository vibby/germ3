<?php

namespace App\Tests\Controller;

use App\Entity\Assignment;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Messaging\Reply;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
use App\Planning\Quarter\QuarterGenerator;
use App\Planning\Quarter\QuarterPeriod;
use App\Telegram\TelegramReceiver;
use App\Telegram\TelegramSettings;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use App\Tests\Support\FauxSheets;
use App\Tests\Support\FauxTelegram;
use App\Tests\Support\FauxWhatsapp;
use App\Whatsapp\Reminders;
use App\Whatsapp\WhatsappSettings;
use App\Whatsapp\Replacements;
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
    private \App\Entity\Quarter $quarter;

    protected function setUp(): void
    {
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        self::mockTime('2027-01-10 12:00');
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        $this->telegram = $c->get(FauxTelegram::class);
        $this->telegram->clearAll();
        $this->whatsapp = $c->get(FauxWhatsapp::class);
        $this->whatsapp->messages = $this->whatsapp->texts = [];
        $c->get(WhatsappSettings::class)->save('123456', 'jeton', 'rappel_planning', '654321');

        $soundDuty = $this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => 'sonorisation']);
        foreach (['IRIS' => '+33639980001', 'JULES' => '+33639980002', 'KARL' => '+33639980003'] as $name => $phone) {
            $person = new \App\Entity\Person($name);
        $person->identify(mb_convert_case($person->getName(), \MB_CASE_TITLE), 'Test');
            $person->setRoles([$soundDuty->getRole()]);
            $person->setPhone($phone);
            $person->giveWhatsappConsent(true);
            $this->em->persist($person);
        }
        $this->em->flush();
        $this->quarter = $c->get(QuarterGenerator::class)->generateBlank(new QuarterPeriod(2027, 1));
        $c->get(FauxSheets::class)->type($this->quarter->getSpreadsheetId(), 'E9', 'IRIS');
        $c->get(Synchronizer::class)->pull($this->quarter);
    }

    private function person(string $name): \App\Entity\Person
    {
        $this->em->clear();

        return $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => $name]);
    }

    private function linkBot(): void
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
            'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => $secret ?? static::getContainer()->get(TelegramSettings::class)->webhookSecret(),
        ], content: json_encode($notification));
    }

    private function write(string $chat, string $text): void
    {
        $this->notifier(['update_id' => 1, 'message' => ['message_id' => 1, 'chat' => ['id' => (int) $chat, 'type' => 'private'], 'from' => ['id' => (int) $chat], 'text' => $text]]);
        self::assertResponseIsSuccessful();
    }

    private function click(string $chat, string $data): void
    {
        $this->notifier(['update_id' => 2, 'callback_query' => ['id' => 'clic-'.\count($this->telegram->clicks), 'from' => ['id' => (int) $chat], 'data' => $data]]);
        self::assertResponseIsSuccessful();
    }

    /** Iris ouvre le bot par le lien créé depuis sa fiche. */
    private function signUpIris(): void
    {
        $this->linkBot();
        $crawler = $this->client->request('GET', '/personnes/'.$this->person('IRIS')->getId());
        $this->client->submit($crawler->selectButton('Créer le lien Telegram')->form());
        $crawler = $this->client->followRedirect();
        $link = $crawler->filter('.g-flash input')->attr('value');
        self::assertSame(1, preg_match('#^https://t\.me/germ_essai_bot\?start=([A-Za-z0-9_-]{20,64})$#', $link, $m), $link);
        $this->write(self::CHAT_IRIS, '/start '.$m[1]);
    }

    public function testRelierLeBot(): void
    {
        $crawler = $this->client->request('GET', '/parametres');
        $this->client->submit($crawler->selectButton('Relier le bot Telegram')->form(['jeton' => 'mauvais']));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash', 'Telegram refuse ce jeton');
        self::assertFalse(static::getContainer()->get(TelegramSettings::class)->isConfigured());

        $this->linkBot();
        self::assertSelectorTextContains('.g-flash', 'Bot Telegram @germ_essai_bot relié à germ.');
        $settings = static::getContainer()->get(TelegramSettings::class);
        self::assertSame([['http://localhost/webhook/telegram', $settings->webhookSecret()]], $this->telegram->webhooks);
        self::assertSame(48, \strlen($settings->webhookSecret()));

        // Sans le secret, Telegram n'est pas reconnu.
        $this->notifier(['message' => ['chat' => ['id' => 1, 'type' => 'private'], 'text' => '/start x']], 'faux');
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->telegram->messages);
    }

    public function testInscriptionParLeLienDeLaFiche(): void
    {
        $this->signUpIris();
        $iris = $this->person('IRIS');
        self::assertSame(self::CHAT_IRIS, $iris->getTelegramChat());
        self::assertTrue($iris->receivesByTelegram());
        self::assertStringStartsWith('Bonjour Iris, c’est Onésime', end($this->telegram->messages)[1]);

        // Le lien ne resert pas ; un autre texte n'est pas lu.
        $this->write('700002', '/start '.str_repeat('x', 30));
        self::assertSame(['700002', 'Ce lien ne marche plus, ou il est incomplet. Demande un nouveau lien à ton responsable de planning.', []], end($this->telegram->messages));
        // Un texte écrit au bot arrive dans Messages ; le même, renvoyé par Telegram, une seule fois.
        $this->write(self::CHAT_IRIS, 'Je serai en retard samedi');
        $this->write(self::CHAT_IRIS, 'Je serai en retard samedi');
        // Le bot ne sait pas répondre : une seule réponse, avec deux boutons vers les pages personnelles.
        self::assertCount(1, array_filter($this->telegram->messages, fn ($m) => \App\Messaging\PersonalSpace::TEXT === $m[1]));
        [, $text, $buttons] = end($this->telegram->messages);
        self::assertSame(\App\Messaging\PersonalSpace::TEXT, $text);
        self::assertSame(['Tes prochains services', 'Modifier tes paramètres'], array_column($buttons, 'texte'));
        self::assertMatchesRegularExpression('#/mes-services/[A-Za-z0-9_-]{40,}$#', $buttons[0]['adresse']);
        $crawler = $this->client->request('GET', '/messages');
        self::assertCount(1, $crawler->filter('.g-message'));
        self::assertSelectorTextContains('.g-message', 'Iris');
        self::assertSelectorTextContains('.g-message', 'Telegram');
        self::assertSelectorTextContains('.g-message__text', 'Je serai en retard samedi');
        self::assertSelectorNotExists('#a-traiter');
        // D'une conversation inconnue, rien n'est gardé.
        $this->write('700002', 'Bonjour');
        self::assertSame(TelegramReceiver::UNKNOWN, end($this->telegram->messages)[1]);
        self::assertCount(1, $this->client->request('GET', '/messages')->filter('.g-message'));

        $crawler = $this->client->request('GET', '/personnes/'.$iris->getId());
        self::assertSelectorTextContains('[aria-labelledby="telegram"]', 'a ouvert le bot');
        self::assertSame('telegram', $crawler->filter('input[name=canal][checked]')->attr('value'));

        $this->write(self::CHAT_IRIS, '/stop');
        self::assertNull($this->person('IRIS')->getTelegramChat());
    }

    public function testRappelEtDesistementParTelegram(): void
    {
        $this->signUpIris();
        $this->telegram->messages = [];
        $reminders = static::getContainer()->get(Reminders::class);
        $iris = $this->person('IRIS');
        $sending = $reminders->send($this->quarter, self::SAMEDI, [$iris->getId() => 0]);
        self::assertSame(1, $sending['envoyes']);
        self::assertSame([], $this->whatsapp->messages);
        [$chat, $text, $buttons] = $this->telegram->messages[0];
        self::assertSame(self::CHAT_IRIS, $chat);
        self::assertStringContainsString('tu es au planning du samedi 16 janv. pour sonorisation', $text);
        self::assertSame(['Je confirme', 'Je ne suis plus disponible'], array_column($buttons, 'texte'));

        // Un bouton venu d'une autre conversation ne compte pas.
        $this->click('700009', $buttons[1]['reponse']);
        self::assertSame('Ce bouton ne marche plus.', end($this->telegram->clicks)[1]);
        $this->click(self::CHAT_IRIS, str_replace(':indisponible', ':remplace', $buttons[1]['reponse']));
        self::assertSame('Ce bouton ne marche plus.', end($this->telegram->clicks)[1]);

        $this->click(self::CHAT_IRIS, $buttons[1]['reponse']);
        $this->em->clear();
        $slot = $this->em->getRepository(\App\Entity\Assignment::class)->findOneBy(['date' => new \DateTimeImmutable(self::SAMEDI)]);
        self::assertSame(Status::Refused, $slot->getStatus());
        self::assertStringContainsString('ta place est libérée', end($this->telegram->messages)[1]);
        $requests = array_filter($this->whatsapp->messages, fn ($m) => Replacements::TEMPLATE === $m[1]);
        self::assertSame(['+33639980002', '+33639980003'], array_values(array_column($requests, 0)));

        // La fiche d'Iris montre son message et sa réponse par le bouton.
        $this->write(self::CHAT_IRIS, 'Désolée, je serai absente');
        $crawler = $this->client->request('GET', '/personnes/'.$this->person('IRIS')->getId());
        $history = $crawler->filter('[data-historique]')->each(fn ($n) => $n->text());
        self::assertCount(2, $history);
        self::assertStringContainsString('Désolée, je serai absente', $history[0]);
        self::assertStringContainsString('bouton Telegram', $history[1]);
        self::assertStringContainsString('Je ne suis plus disponible', $history[1]);
        self::assertStringContainsString('pour le 16/01/2027', $history[1]);

        // La page des rappels dit par où le message est parti.
        $this->client->request('GET', '/rappels/'.$this->quarter->getId().'/'.self::SAMEDI);
        self::assertSelectorTextContains('.g-reminder', 'par Telegram');
        self::assertSelectorTextContains('.g-reminder', 'envoyé par Telegram');
    }

    /** L'admin renseigne l'e-mail et coche l'invitation ; la personne reçoit son lien. */
    private function invite(string $name, string $email): string
    {
        $crawler = $this->client->request('GET', '/personnes/'.$this->person($name)->getId());
        $form = $crawler->selectButton('Enregistrer')->form(['email' => $email]);
        $form['inviter']->tick();
        $this->client->submit($form);
        self::assertResponseRedirects('/personnes');
        $mail = self::getMailerMessages()[0];
        self::assertSame('Planning : comment veux-tu recevoir tes messages ?', $mail->getSubject());
        self::assertSame('Onésime, assistant eADN', $mail->getFrom()[0]->getName());
        self::assertSame(1, preg_match('#https?://\S+/inscription/\S+#', $mail->getTextBody(), $m), $mail->getTextBody());
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Invitation envoyée à '.$email, implode(' ', $crawler->filter('.g-flash')->each(fn ($n) => $n->text())));

        return parse_url($m[0], \PHP_URL_PATH);
    }

    public function testLaPersonneChoisitWhatsappElleMeme(): void
    {
        $karl = $this->person('KARL');
        $karl->setPhone(null);
        $karl->giveWhatsappConsent(false);
        $this->em->flush();
        $link = $this->invite('KARL', 'karl@example.org');

        $crawler = $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertSame('noindex, nofollow', $this->client->getResponse()->headers->get('X-Robots-Tag'));
        // Sans bot relié, Telegram n'est pas proposé.
        self::assertSame(['whatsapp', 'email'], $crawler->filter('input[name=canal]')->each(fn ($n) => $n->attr('value')));

        $this->client->submit($crawler->selectButton('Enregistrer mes choix')->form(['canal' => 'whatsapp']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.g-flash', 'indique ton numéro');
        $crawler = $this->client->submit($crawler->selectButton('Enregistrer mes choix')->form(['canal' => 'whatsapp', 'telephone' => '06 39 98 00 07']));
        self::assertSelectorTextContains('.g-flash', 'coche la case');

        $form = $crawler->selectButton('Enregistrer mes choix')->form(['canal' => 'whatsapp', 'telephone' => '06 39 98 00 07']);
        $form['accord_whatsapp']->tick();
        $this->client->submit($form);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#merci', 'Tu recevras les messages par WhatsApp');
        $karl = $this->person('KARL');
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
        $this->linkBot();
        $link = $this->invite('JULES', 'jules@example.org');
        $crawler = $this->client->request('GET', $link);
        $this->client->submit($crawler->selectButton('Enregistrer mes choix')->form(['canal' => 'telegram', 'telephone' => '']));
        $crawler = $this->client->followRedirect();
        self::assertTrue($this->person('JULES')->receivesByTelegram());
        self::assertSelectorTextContains('[aria-labelledby="etape-telegram"]', 'Ouvrir Telegram');

        $address = $crawler->filter('#ouvrir-telegram')->attr('href');
        self::assertSame(1, preg_match('#start=(\S+)$#', $address, $m));
        $this->write('700003', '/start '.$m[1]);
        self::assertSame('700003', $this->person('JULES')->getTelegramChat());
        $this->client->request('GET', $link);
        self::assertSelectorTextContains('.g-flash', 'Le bot Telegram est bien relié.');
    }

    public function testInviterDemandeUneAdresse(): void
    {
        $crawler = $this->client->request('GET', '/personnes/'.$this->person('KARL')->getId());
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['inviter']->tick();
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-error', 'adresse e-mail pour lui envoyer l’invitation');
        self::assertSame([], self::getMailerMessages());
    }

    public function testSansConversationPasDeMessage(): void
    {
        $this->linkBot();
        $iris = $this->person('IRIS');
        $iris->chooseChannel(\App\Entity\Person::CHANNEL_TELEGRAM);
        $this->em->flush();
        $preparedOne = static::getContainer()->get(Reminders::class)->preparedOne($this->quarter, self::SAMEDI);
        self::assertSame('n’a pas encore ouvert le bot Telegram', $preparedOne[$iris->getId()]['empechement']);
        self::assertSame('r:abc:confirme', Reply::buttonPayload('abc', Reply::CONFIRMED));
        self::assertNull(Reply::readButton('r:abc:autre'));
    }
}
