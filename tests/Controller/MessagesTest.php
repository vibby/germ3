<?php

namespace App\Tests\Controller;

use App\Entity\SentMessage;
use App\Entity\Person;
use App\Messaging\Templates\Templates;
use App\Settings\Settings;
use App\Telegram\TelegramSettings;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use App\Tests\Support\FauxTelegram;
use App\Tests\Support\FauxWhatsapp;
use App\Whatsapp\WhatsappTemplate;
use App\Whatsapp\Reminders;
use App\Whatsapp\WhatsappSettings;
use App\Whatsapp\Replacements;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Un seul texte par message, publié sur WhatsApp, l'e-mail et Telegram. */
final class MessagesTest extends WebTestCase
{
    use BaseVide;
    use Connexion;

    private const PAGE = '/parametres/messages/rappel';
    private const NOUVEAU = "Salut {{1}} !\nTu es prévu le {{2}} pour {{3}}, merci.";
    private const BOUTONS = ['Je confirme', 'Je ne suis plus disponible'];

    private KernelBrowser $client;
    private FauxWhatsapp $whatsapp;
    private Templates $templates;

    protected function setUp(): void
    {
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $c = static::getContainer();
        $this->emptyDatabase($c->get(EntityManagerInterface::class));
        $this->whatsapp = $c->get(FauxWhatsapp::class);
        $this->templates = $c->get(Templates::class);
        $c->get(WhatsappSettings::class)->save('123456789', 'jeton-secret', 'rappel_planning', '987654321');
    }

    private function whatsappState(string $page = self::PAGE): \Symfony\Component\DomCrawler\Crawler
    {
        $url = $this->client->request('GET', $page)->filter('#etat-whatsapp [data-url]')->attr('data-url');

        return $this->client->request('GET', $url);
    }

    public function testLaListeMontreChaqueMessageEtSesCanaux(): void
    {
        $crawler = $this->client->request('GET', '/parametres/messages');
        self::assertResponseIsSuccessful();
        self::assertSame(['Rappel avant un service', 'Lien des disponibilités', 'Services du trimestre', 'Demande de remplacement', 'Réponse à un message écrit'],
            $crawler->filter('.g-message .g-card__title')->each(fn ($t) => $t->text()));
        self::assertSame(['WhatsApp', 'E-mail', 'Telegram'], $crawler->filter('#message-rappel ~ * .g-pill, .g-message[data-code="rappel"] .g-pill')->each(fn ($p) => $p->text()));
        self::assertSelectorTextContains('.g-message[data-code="rappel"] .g-quote', 'Petit rappel');
        // La réponse aux messages écrits ne part pas par e-mail : on n'écrit pas à l'assistant par e-mail.
        self::assertSame(['WhatsApp', 'Telegram'], $crawler->filter('.g-message[data-code="reponse_libre"] .g-pill')->each(fn ($p) => $p->text()));

        $this->client->request('GET', '/parametres');
        self::assertSelectorExists('#messages + * a[href="/parametres/messages"], a[href="/parametres/messages"]');
    }

    public function testUnTexteModifieSertATousLesCanauxEtEstSoumisAMeta(): void
    {
        $this->client->request('GET', self::PAGE);
        self::assertSame(['whatsapp', 'email', 'telegram'], $this->client->getCrawler()->filter('[id^="apercu-"]')->each(fn ($a) => substr((string) $a->attr('id'), 7)));
        self::assertSelectorTextContains('#apercu-email', 'Camille');
        self::assertSelectorTextContains('#apercu-telegram', 'Je confirme');

        $this->client->submitForm('Enregistrer pour tous les canaux', ['texte' => str_replace("\n", "\r\n", self::NOUVEAU)]);
        self::assertResponseRedirects(self::PAGE);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', 'Texte enregistré. WhatsApp : soumis à Meta');
        self::assertSelectorTextContains('.is-success', 'E-mail : utilisé dès maintenant.');
        self::assertSame([[null, 'rappel_planning', 'fr', self::NOUVEAU, Reminders::EXAMPLE, self::BOUTONS]], $this->whatsapp->submitted);
        self::assertSame(self::NOUVEAU, $this->templates->text('rappel'));
        self::assertSame("Salut Iris !\nTu es prévu le samedi 9 janv. pour son, merci.", $this->templates->fill('rappel', ['Iris', 'samedi 9 janv.', 'son']));

        $this->whatsappState();
        self::assertSelectorTextContains('body', 'en cours de vérification');

        // Retour au texte de départ : rien n'est gardé, Meta reçoit l'ancien texte.
        $this->whatsapp->template = new WhatsappTemplate('42', 'APPROVED', 'UTILITY', self::NOUVEAU, null, self::BOUTONS);
        $this->client->request('GET', self::PAGE);
        $this->client->submitForm('Rétablir le texte de départ');
        self::assertSame(Reminders::TEXT, $this->templates->text('rappel'));
        self::assertFalse($this->templates->isModified('rappel'));
        self::assertSame(['42', Reminders::TEXT], [$this->whatsapp->submitted[1][0], $this->whatsapp->submitted[1][3]]);
    }

    public function testLeTexteChangeAussiLesEnvoisParEmailEtTelegram(): void
    {
        $this->templates->save('remplacement', 'Bonjour {{1}}, {{2}} ne peut pas assurer {{3}} le {{4}}. Tu prends ?');
        self::assertSame('Bonjour Iris, Marc ne peut pas assurer son le samedi 9 janv. Tu prends ?', $this->templates->fill('remplacement', ['Iris', 'Marc', 'son', 'samedi 9 janv']));
        $this->templates->save('reponse_libre', 'Je suis un assistant : voici tes liens.');
        self::assertSame('Je suis un assistant : voici tes liens.', static::getContainer()->get(\App\Messaging\PersonalSpace::class)->response(self::person())['texte']);
    }

    public function testUnTexteRefuseResteAffiche(): void
    {
        $this->client->request('GET', self::PAGE);
        $this->client->submitForm('Enregistrer pour tous les canaux', ['texte' => 'Bonjour {{1}} !']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-error', 'une fois chacun {{1}}, {{2}} et {{3}}');
        self::assertSelectorTextContains('textarea', 'Bonjour {{1}} !');

        // Une règle de Meta : refusé pour tous, puisque le texte est commun.
        $this->client->submitForm('Enregistrer pour tous les canaux', ['texte' => 'Bonjour {{1}}, le {{2}} pour {{3}}']);
        self::assertSelectorTextContains('.is-error', 'commence ou finit par une variable');
        self::assertSame([], $this->whatsapp->submitted);
        self::assertSame(Reminders::TEXT, $this->templates->text('rappel'));
    }

    public function testPendantLaVerificationLeTexteEstGardeEtSoumisPlusTard(): void
    {
        $this->whatsapp->template = new WhatsappTemplate('42', 'PENDING', 'UTILITY', Reminders::TEXT, null, self::BOUTONS);
        $this->client->request('GET', self::PAGE);
        $this->client->submitForm('Enregistrer pour tous les canaux', ['texte' => self::NOUVEAU]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-error', 'WhatsApp : Meta n’accepte pas de modification');
        self::assertSame(self::NOUVEAU, $this->templates->text('rappel'));
        self::assertSame([], $this->whatsapp->submitted);

        $this->whatsappState();
        self::assertSelectorTextContains('body', 'WhatsApp envoie encore l’ancien texte');
        self::assertSelectorTextContains('details', Reminders::TEXT);
        self::assertSelectorNotExists('button');

        // Approuvé entre-temps : le texte de germ se soumet depuis l'état du canal.
        $this->whatsapp->template = new WhatsappTemplate('42', 'APPROVED', 'UTILITY', Reminders::TEXT, null, self::BOUTONS);
        $crawler = $this->whatsappState();
        $this->client->submit($crawler->selectButton('Soumettre à Meta')->form());
        self::assertResponseRedirects(self::PAGE);
        self::assertSame(['42', self::NOUVEAU], [$this->whatsapp->submitted[0][0], $this->whatsapp->submitted[0][3]]);
    }

    public function testLesEtatsChezMeta(): void
    {
        $this->whatsapp->template = new WhatsappTemplate('42', 'APPROVED', 'UTILITY', Reminders::TEXT, null, self::BOUTONS);
        $this->whatsappState();
        self::assertSelectorTextContains('body', 'approuvé. WhatsApp envoie ce texte.');
        self::assertSelectorExists('.g-pill.is-ok');

        $this->whatsapp->template = new WhatsappTemplate('42', 'REJECTED', 'MARKETING', Reminders::TEXT, 'INVALID_FORMAT', self::BOUTONS);
        $this->whatsappState();
        self::assertSelectorTextContains('body', 'refusé (motif : INVALID_FORMAT)');
        self::assertSelectorTextContains('body', 'catégorie MARKETING');
        self::assertSelectorTextContains('button', 'Soumettre de nouveau à Meta');

        // Les boutons ont changé dans germ : même texte, à soumettre de nouveau.
        $this->whatsapp->template = new WhatsappTemplate('42', 'APPROVED', 'UTILITY', Reminders::TEXT, null, ['Oui']);
        $this->whatsappState();
        self::assertSelectorTextContains('body', 'les boutons ont changé');

        $this->whatsapp->template = null;
        $this->whatsappState();
        self::assertSelectorTextContains('body', 'n’existe pas encore');

        $this->client->request('GET', '/parametres/messages/rappel/etat/inconnu');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/parametres/messages/reponse_libre/etat/email');
        self::assertResponseStatusCodeSame(404);
    }

    public function testSansCompteWhatsappLeTexteSeModifieQuandMeme(): void
    {
        static::getContainer()->get(WhatsappSettings::class)->save('123456789', 'jeton-secret', 'rappel_planning', '');
        $this->client->request('GET', '/parametres/messages/remplacement');
        self::assertSelectorNotExists('#etat-whatsapp [data-url]');
        self::assertSelectorTextContains('#etat-whatsapp', 'renseignez l’identifiant du compte WhatsApp');

        $this->client->submitForm('Enregistrer pour tous les canaux', ['texte' => 'Bonjour {{1}}, {{2}} ne peut pas assurer {{3}} le {{4}}. Tu prends ?']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', 'à soumettre à Meta quand le compte WhatsApp sera relié');
        self::assertTrue($this->templates->isModified('remplacement'));
        self::assertSame([], $this->whatsapp->submitted);
    }

    public function testLaReponseAuxMessagesEcritsNAPasDeModeleMeta(): void
    {
        static::getContainer()->get(TelegramSettings::class)->save('1:abc', 'germ_test_bot', 'secret');
        $this->client->request('GET', '/parametres/messages/reponse_libre');
        self::assertSelectorNotExists('#apercu-email');
        self::assertSelectorTextContains('#apercu-telegram', 'Tes prochains services');
        self::assertSelectorTextContains('#etat-whatsapp', 'sans modèle à faire approuver');

        $this->client->submitForm('Enregistrer pour tous les canaux', ['texte' => 'Je ne lis pas les messages {{1}}.']);
        self::assertSelectorTextContains('.is-error', 'pas de variable');
        $this->client->submitForm('Enregistrer pour tous les canaux', ['texte' => 'Je suis un assistant : je ne lis pas les messages.']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', 'Telegram : utilisé dès maintenant.');
        self::assertSame([], $this->whatsapp->submitted);
    }

    public function testLeTexteDuRappelModifieAvantResteValable(): void
    {
        // Avant les messages communs, le texte du rappel était gardé pour WhatsApp seulement.
        static::getContainer()->get(Settings::class)->write('whatsapp_texte', self::NOUVEAU);
        self::assertSame(self::NOUVEAU, $this->templates->text('rappel'));
        $this->client->request('GET', '/parametres/whatsapp/modele');
        self::assertResponseRedirects(self::PAGE, 301);
        $this->client->request('GET', '/parametres/whatsapp/modeles/remplacement');
        self::assertResponseRedirects('/parametres/messages/remplacement', 301);
    }

    public function testLesReglesCommunes(): void
    {
        $reminder = $this->templates->template('rappel');
        self::assertNull(Templates::textError($reminder, Reminders::TEXT));
        foreach ([
            ' ' => 'Écrivez',
            'Bonjour {{1}}, le {{2}} merci' => 'une fois chacun',
            'Bonjour {{1}} {{1}}, le {{2}} pour {{3}} merci' => 'une fois chacun',
            'Bonjour {{1}}, le {{2}} pour {{3}} et {{4}} merci' => 'une fois chacun',
            'Bonjour {{1}}, le {{2}} pour {3} merci {{3}}' => 'accolades',
        ] as $text => $error) {
            self::assertStringContainsString($error, \App\Language\Translatable::inFrench(Templates::textError($reminder, $text)), $text);
        }
        self::assertNull(Templates::textError($this->templates->template('remplacement'), Replacements::TEXT));
    }

    private static function person(): \App\Entity\Person
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $person = new \App\Entity\Person('IRIS');
        $person->setPhone('+33600000001');
        $em->persist($person);
        $em->flush();

        return $person;
    }
}
