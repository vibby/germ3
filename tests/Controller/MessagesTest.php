<?php

namespace App\Tests\Controller;

use App\Entity\Person;
use App\Messaging\Templates\Templates;
use App\Settings\Settings;
use App\Telegram\TelegramSettings;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\FakeWhatsapp;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use App\Whatsapp\Reminders;
use App\Whatsapp\Replacements;
use App\Whatsapp\WhatsappSettings;
use App\Whatsapp\WhatsappTemplate;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** A single text per message, published on WhatsApp, e-mail and Telegram. */
final class MessagesTest extends WebTestCase
{
    use EmptyDatabase;
    use Login;

    private const PAGE = '/fr/parametres/messages/rappel';
    private const NOUVEAU = "Salut {{1}} !\nTu es prévu le {{2}} pour {{3}}, merci.";
    private const BOUTONS = ['Je confirme', 'Je ne suis plus disponible'];

    private KernelBrowser $client;
    private FakeWhatsapp $whatsapp;
    private Templates $templates;

    protected function setUp(): void
    {
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $c = static::getContainer();
        $this->emptyDatabase($c->get(EntityManagerInterface::class));
        $this->whatsapp = $c->get(FakeWhatsapp::class);
        $this->templates = $c->get(Templates::class);
        $c->get(WhatsappSettings::class)->save('123456789', 'jeton-secret', 'rappel_planning', '987654321');
    }

    private function whatsappState(string $page = self::PAGE): \Symfony\Component\DomCrawler\Crawler
    {
        $url = $this->client->request('GET', $page)->filter('#state-whatsapp [data-url]')->attr('data-url');

        return $this->client->request('GET', (string) $url);
    }

    public function testTheListShowsEachLanguageAtMetaAndSubmitsTheMissingOnes(): void
    {
        $this->whatsapp->byLanguage = true;
        $french = $this->templates->template('rappel');
        $this->whatsapp->templates = ['fr' => new WhatsappTemplate('1', 'APPROVED', 'UTILITY', $french->default, null, $french->buttons)];

        $url = $this->client->request('GET', '/fr/parametres/messages')->filter('.g-message[data-code="rappel"] [data-url]')->attr('data-url');
        $this->whatsapp->reads = 0;
        $crawler = $this->client->request('GET', (string) $url);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->whatsapp->reads, 'Meta gives the five languages in a single call.');
        self::assertSame(['Français · approuvé', 'English · pas encore soumis', 'Deutsch · pas encore soumis', 'Español · pas encore soumis', 'Português · pas encore soumis'],
            $crawler->filter('[data-language]')->each(fn ($n) => $n->text()));

        // One button submits the four missing languages; the French one, approved, is left alone.
        $this->client->submit($crawler->selectButton('Soumettre à Meta les langues manquantes')->form());
        self::assertSame(['en', 'de', 'es', 'pt_PT'], array_column($this->whatsapp->submitted, 2));
        self::assertSame('Ich bestätige', $this->whatsapp->submitted[1][5][0]);
        self::assertResponseRedirects('/fr/parametres/messages#message-rappel');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash, [role="status"], .alert, body', 'Deutsch : WhatsApp : soumis à Meta');

        $crawler = $this->client->request('GET', (string) $url);
        self::assertSame('Deutsch · en cours de vérification', $crawler->filter('[data-language="de"]')->text());
        self::assertCount(0, $crawler->selectButton('Soumettre à Meta les langues manquantes'));
    }

    public function testTheTranslationsCanBeReviewedSideBySide(): void
    {
        $this->templates->save('rappel', 'Hallo {{1}}, kurze Erinnerung an den {{2}} für {{3}}. Danke!', 'de');

        $crawler = $this->client->request('GET', '/fr/parametres/relecture-des-messages?language=de');
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('Deutsch', $crawler->filter('#languages [aria-current="page"]')->text());
        self::assertSame(['Texte', 'Bouton', 'Bouton'], $crawler->filter('[aria-labelledby="review-rappel"] tbody th')->each(fn ($n) => $n->text()));
        self::assertStringContainsString('Hallo {{1}}, kurze Erinnerung', $crawler->filter('[aria-labelledby="review-rappel"] tbody td[lang="de"]')->first()->text());
        self::assertSame('Ich bestätige', $crawler->filter('[aria-labelledby="review-rappel"] tbody td[lang="de"]')->eq(1)->text());
        self::assertStringContainsString('Danke, es ist bestätigt!', $crawler->filter('[aria-labelledby="review-sentences"]')->text());

        $this->client->request('GET', '/fr/parametres/relecture-des-messages?language=de&format=csv');
        self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=utf-8');
        $rows = array_map(str_getcsv(...), array_filter(preg_split('/\R(?=(?:[^"]*"[^"]*")*[^"]*$)/', ltrim((string) $this->client->getResponse()->getContent(), "\u{FEFF}")) ?: []));
        self::assertSame(['Message', 'Élément', 'Français', 'Deutsch', 'Correction'], $rows[0]);
        self::assertSame(['Rappel avant un service', 'Bouton', 'Je confirme', 'Ich bestätige', ''], $rows[2]);
        self::assertContains(['Phrases courtes envoyées aux personnes', 'Phrase', 'Merci, c’est confirmé !', 'Danke, es ist bestätigt!', ''], $rows);
    }

    public function testAPersonReviewsALanguageOnlineThroughALink(): void
    {
        $crawler = $this->client->request('GET', '/fr/parametres/relecture-des-messages?language=de');
        $crawler = $this->client->submit($crawler->filter('[aria-labelledby="review-links"] form')->form(['label' => 'Carla']));
        $link = (string) $crawler->filter('#new-review-link')->attr('value');
        self::assertMatchesRegularExpression('#^http://localhost/de/pruefung/[A-Za-z0-9_-]{32}$#', $link);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        // Shown once: the list gives only who it is for.
        $crawler = $this->client->request('GET', '/fr/parametres/relecture-des-messages?language=de');
        self::assertCount(0, $crawler->filter('#new-review-link'));
        self::assertStringContainsString('Carla', $crawler->filter('[aria-labelledby="review-links"] ul')->text());

        // The reviewer has no account: the page is in their language.
        $this->client->getCookieJar()->clear();
        $this->client->restart();
        $crawler = $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Prüfung der Übersetzungen');
        $sentence = \App\Messaging\TranslationReview::field(\App\Entity\TranslationProposal::SENTENCE, 'Thank you, it’s confirmed!');
        $form = $crawler->filter('#review-form')->form();
        $form['text[m_rappel]'] = 'Hallo {{1}}, nur eine Erinnerung an den {{2}} für {{3}}. Danke!';
        $form['text['.$sentence.']'] = 'Danke, ist bestätigt!';
        $form['comment['.$sentence.']'] = 'kürzer';
        // Unchanged texts are not proposals.
        $crawler = $this->client->submit($form);
        self::assertSelectorTextContains('#sent', 'Danke: 2 Korrekturen gesendet.');
        // Nothing is changed before a coordinator accepts.
        self::assertStringNotContainsString('nur eine Erinnerung', $this->templates->text('rappel', 'de'));

        self::connect($this->client);
        $crawler = $this->client->request('GET', '/fr/parametres/relecture-des-messages?language=de');
        $proposals = $crawler->filter('[aria-labelledby="review-proposals"] .g-proposal');
        self::assertCount(2, $proposals);
        self::assertStringContainsString('Commentaire : kürzer', $proposals->eq(1)->text());
        $this->client->submit($proposals->eq(0)->selectButton('Accepter')->form());
        self::assertSame('Hallo {{1}}, nur eine Erinnerung an den {{2}} für {{3}}. Danke!', $this->templates->text('rappel', 'de'));
        // Accepting publishes it, like a text typed in its language tab: Meta reviews it.
        self::assertSame('de', $this->whatsapp->submitted[array_key_last($this->whatsapp->submitted)][2] ?? null);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash, [role="status"], .alert, body', 'Proposition acceptée.');
        $this->client->submit($crawler->filter('[aria-labelledby="review-proposals"] .g-proposal')->eq(0)->selectButton('Accepter')->form());
        self::assertSame('Danke, ist bestätigt!', static::getContainer()->get(\App\Messaging\Outgoing::class)->text('Thank you, it’s confirmed!', 'de'));
        $crawler = $this->client->followRedirect();
        self::assertCount(0, $crawler->filter('[aria-labelledby="review-proposals"]'));

        // Withdrawn, the link no longer opens anything.
        $this->client->submit($crawler->filter('[aria-labelledby="review-links"] ul')->selectButton('Retirer')->form());
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $link);
        self::assertResponseStatusCodeSame(410);
    }

    public function testAProposalThatBreaksTheValuesIsNotAccepted(): void
    {
        $review = static::getContainer()->get(\App\Messaging\TranslationReview::class);
        [$link] = $review->createLink('es', 'Elsa');
        $key = Given::first(array_filter(\App\Messaging\Outgoing::SENTENCES, static fn (string $k) => str_contains($k, '%')));
        self::assertSame(1, $review->propose($link, [\App\Messaging\TranslationReview::field(\App\Entity\TranslationProposal::SENTENCE, $key) => 'Sin valores'], []));
        $crawler = $this->client->request('GET', '/fr/parametres/relecture-des-messages?language=es');
        $this->client->submit($crawler->filter('[aria-labelledby="review-proposals"]')->selectButton('Accepter')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Cette proposition ne peut pas être acceptée telle quelle : Gardez les mêmes valeurs %…% que la phrase d’origine.');
        self::assertFalse(static::getContainer()->get(\App\Messaging\Outgoing::class)->isModified($key, 'es'));
    }

    /** Every sentence sent through Outgoing is on the review page. */
    public function testTheReviewListsEverySentenceSentToPeople(): void
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 2).'/src')) as $file) {
            \assert($file instanceof \SplFileInfo);
            if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
                preg_match_all('/(?:outgoing->to|\$say)\(\$[\w>()-]+, \'((?:[^\'\\\\]|\\\\.)*)\'/', (string) file_get_contents($file->getPathname()), $m);
                array_push($found, ...$m[1]);
            }
        }
        self::assertNotEmpty($found);
        self::assertSame([], array_values(array_diff(array_unique($found), \App\Messaging\Outgoing::SENTENCES)));
    }

    public function testTheLanguagesOfThePeopleAreCounted(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $role = new \App\Entity\Role('Son');
        $em->persist($role);
        foreach (['Ana' => null, 'Basile' => 'fr', 'Carla' => 'de', 'Dieter' => 'de', 'Elsa' => 'es', 'Sans rôle' => 'pt'] as $name => $language) {
            $person = new Person($name);
            $person->setLanguage($language);
            if ('Sans rôle' !== $name) {
                $person->addRole($role);
            }
            $em->persist($person);
        }
        $em->flush();

        $this->client->request('GET', '/fr/parametres/messages');
        self::assertSelectorTextSame('#readers', 'Personnes qui reçoivent les messages, par langue : français : 2, allemand : 2, espagnol : 1.');
        $crawler = $this->client->request('GET', '/fr/parametres/relecture-des-messages?language=de');
        self::assertSame(["English ·\u{a0}aucune personne", "Deutsch ·\u{a0}2 personnes", "Español ·\u{a0}1 personne", "Português ·\u{a0}aucune personne"], $crawler->filter('#languages a')->each(fn ($n) => $n->text()));
    }

    public function testTheListShowsEachMessageAndItsChannels(): void
    {
        $crawler = $this->client->request('GET', '/fr/parametres/messages');
        self::assertResponseIsSuccessful();
        self::assertSame(['Rappel avant un service', 'Lien des disponibilités', 'Services du trimestre', 'Demande de remplacement', 'Échange de services', 'Merci du trimestre', 'Réponse à un message écrit'],
            $crawler->filter('.g-message .g-card__title')->each(fn ($t) => $t->text()));
        self::assertSame(['WhatsApp', 'E-mail', 'Telegram'], $crawler->filter('#message-rappel ~ * .g-pill, .g-message[data-code="rappel"] .g-pill')->each(fn ($p) => $p->text()));
        self::assertSelectorTextContains('.g-message[data-code="rappel"] .g-quote', 'Petit rappel');
        // The reply to written messages does not go out by e-mail: nobody writes to the assistant by e-mail.
        self::assertSame(['WhatsApp', 'Telegram'], $crawler->filter('.g-message[data-code="reponse_libre"] .g-pill')->each(fn ($p) => $p->text()));

        $this->client->request('GET', '/fr/parametres');
        self::assertSelectorExists('#messages + * a[href="/fr/parametres/messages"], a[href="/fr/parametres/messages"]');
    }

    public function testAnEditedTextServesAllChannelsAndIsSubmittedToMeta(): void
    {
        $this->client->request('GET', self::PAGE);
        self::assertSame(['whatsapp', 'email', 'telegram'], $this->client->getCrawler()->filter('[id^="preview-"]')->each(fn ($a) => substr((string) $a->attr('id'), 8)));
        self::assertSelectorTextContains('#preview-email', 'Camille');
        self::assertSelectorTextContains('#preview-telegram', 'Je confirme');

        $this->client->submitForm('Enregistrer pour tous les canaux', ['text' => str_replace("\n", "\r\n", self::NOUVEAU)]);
        self::assertResponseRedirects(self::PAGE);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', 'Texte enregistré. WhatsApp : soumis à Meta');
        self::assertSelectorTextContains('.is-success', 'E-mail : utilisé dès maintenant.');
        self::assertSame([[null, 'rappel_planning', 'fr', self::NOUVEAU, Reminders::EXAMPLE, self::BOUTONS]], $this->whatsapp->submitted);
        self::assertSame(self::NOUVEAU, $this->templates->text('rappel'));
        self::assertSame("Salut Iris !\nTu es prévu le samedi 9 janv. pour son, merci.", $this->templates->fill('rappel', ['Iris', 'samedi 9 janv.', 'son']));

        $this->whatsappState();
        self::assertSelectorTextContains('body', 'en cours de vérification');

        // Back to the original text: nothing is kept, Meta receives the old text.
        $this->whatsapp->template = new WhatsappTemplate('42', 'APPROVED', 'UTILITY', self::NOUVEAU, null, self::BOUTONS);
        $this->client->request('GET', self::PAGE);
        $this->client->submitForm('Rétablir le texte de départ');
        self::assertSame(Reminders::TEXT, $this->templates->text('rappel'));
        self::assertFalse($this->templates->isModified('rappel'));
        self::assertSame(['42', Reminders::TEXT], [$this->submission(1)[0], $this->submission(1)[3]]);
    }

    public function testEachLanguageHasItsOwnTextAndItsVersionAtMeta(): void
    {
        $this->client->request('GET', self::PAGE.'?language=de');
        self::assertSelectorTextContains('#languages [aria-current="page"]', 'Deutsch');
        // The original text and the buttons, in German.
        self::assertSelectorTextContains('textarea', 'Hallo {{1}}, hier ist Onésime');
        self::assertSelectorTextContains('#preview-telegram', 'Ich bestätige');

        $german = 'Hallo {{1}}! Du bist am {{2}} für {{3}} eingeteilt, danke.';
        $this->client->submitForm('Enregistrer pour tous les canaux', ['text' => $german]);
        self::assertResponseRedirects(self::PAGE.'?language=de');
        // Submitted to Meta as the German version of the same template, with its buttons in German.
        self::assertSame([[null, 'rappel_planning', 'de', $german, ['Camille', 'Samstag, 2. Jan.', 'Ton'], ['Ich bestätige', 'Ich bin nicht mehr verfügbar']]], $this->whatsapp->submitted);
        self::assertSame($german, $this->templates->text('rappel', 'de'));
        self::assertTrue($this->templates->isModified('rappel', 'de'));
        // The French text has not moved.
        self::assertSame(Reminders::TEXT, $this->templates->text('rappel'));
        self::assertFalse($this->templates->isModified('rappel'));

        $this->client->request('GET', '/fr/parametres/messages');
        self::assertSelectorTextContains('[data-code="rappel"]', 'texte modifié : allemand');
    }

    public function testTheTextAlsoChangesEmailAndTelegramSends(): void
    {
        $this->templates->save('remplacement', 'Bonjour {{1}}, {{2}} ne peut pas assurer {{3}} le {{4}}. Tu prends ?');
        self::assertSame('Bonjour Iris, Marc ne peut pas assurer son le samedi 9 janv. Tu prends ?', $this->templates->fill('remplacement', ['Iris', 'Marc', 'son', 'samedi 9 janv']));
        $this->templates->save('reponse_libre', 'Je suis un assistant : voici tes liens.');
        self::assertSame('Je suis un assistant : voici tes liens.', Given::found(static::getContainer()->get(\App\Messaging\PersonalSpace::class)->response(self::person()))['text']);
    }

    public function testARefusedTextStaysShown(): void
    {
        $this->client->request('GET', self::PAGE);
        $this->client->submitForm('Enregistrer pour tous les canaux', ['text' => 'Bonjour {{1}} !']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-error', 'une fois chacun {{1}}, {{2}} et {{3}}');
        self::assertSelectorTextContains('textarea', 'Bonjour {{1}} !');

        // A Meta rule: refused for all, since the text is shared.
        $this->client->submitForm('Enregistrer pour tous les canaux', ['text' => 'Bonjour {{1}}, le {{2}} pour {{3}}']);
        self::assertSelectorTextContains('.is-error', 'commence ou finit par une variable');
        self::assertSame([], $this->whatsapp->submitted);
        self::assertSame(Reminders::TEXT, $this->templates->text('rappel'));
    }

    public function testDuringReviewTheTextIsKeptAndSubmittedLater(): void
    {
        $this->whatsapp->template = new WhatsappTemplate('42', 'PENDING', 'UTILITY', Reminders::TEXT, null, self::BOUTONS);
        $this->client->request('GET', self::PAGE);
        $this->client->submitForm('Enregistrer pour tous les canaux', ['text' => self::NOUVEAU]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-error', 'WhatsApp : Meta n’accepte pas de modification');
        self::assertSame(self::NOUVEAU, $this->templates->text('rappel'));
        self::assertSame([], $this->whatsapp->submitted);

        $this->whatsappState();
        self::assertSelectorTextContains('body', 'WhatsApp envoie encore l’ancien texte');
        self::assertSelectorTextContains('details', Reminders::TEXT);
        self::assertSelectorNotExists('button');

        // Approved in the meantime: germ's text is submitted from the channel's state.
        $this->whatsapp->template = new WhatsappTemplate('42', 'APPROVED', 'UTILITY', Reminders::TEXT, null, self::BOUTONS);
        $crawler = $this->whatsappState();
        $this->client->submit($crawler->selectButton('Soumettre à Meta')->form());
        self::assertResponseRedirects(self::PAGE);
        self::assertSame(['42', self::NOUVEAU], [$this->submission(0)[0], $this->submission(0)[3]]);
    }

    public function testStatesAtMeta(): void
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

        // The buttons changed in germ: same text, to submit again.
        $this->whatsapp->template = new WhatsappTemplate('42', 'APPROVED', 'UTILITY', Reminders::TEXT, null, ['Oui']);
        $this->whatsappState();
        self::assertSelectorTextContains('body', 'les boutons ont changé');

        $this->whatsapp->template = null;
        $this->whatsappState();
        self::assertSelectorTextContains('body', 'n’existe pas encore');

        $this->client->request('GET', '/fr/parametres/messages/rappel/etat/inconnu');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/fr/parametres/messages/reponse_libre/etat/email');
        self::assertResponseStatusCodeSame(404);
    }

    public function testWithoutAWhatsappAccountTheTextCanStillBeEdited(): void
    {
        static::getContainer()->get(WhatsappSettings::class)->save('123456789', 'jeton-secret', 'rappel_planning', '');
        $this->client->request('GET', '/fr/parametres/messages/remplacement');
        self::assertSelectorNotExists('#state-whatsapp [data-url]');
        self::assertSelectorTextContains('#state-whatsapp', 'renseignez l’identifiant du compte WhatsApp');

        $this->client->submitForm('Enregistrer pour tous les canaux', ['text' => 'Bonjour {{1}}, {{2}} ne peut pas assurer {{3}} le {{4}}. Tu prends ?']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', 'à soumettre à Meta quand le compte WhatsApp sera relié');
        self::assertTrue($this->templates->isModified('remplacement'));
        self::assertSame([], $this->whatsapp->submitted);
    }

    public function testTheReplyToWrittenMessagesHasNoMetaTemplate(): void
    {
        static::getContainer()->get(TelegramSettings::class)->save('1:abc', 'germ_test_bot', 'secret');
        $this->client->request('GET', '/fr/parametres/messages/reponse_libre');
        self::assertSelectorNotExists('#preview-email');
        self::assertSelectorTextContains('#preview-telegram', 'Tes prochains services');
        self::assertSelectorTextContains('#state-whatsapp', 'sans modèle à faire approuver');

        $this->client->submitForm('Enregistrer pour tous les canaux', ['text' => 'Je ne lis pas les messages {{1}}.']);
        self::assertSelectorTextContains('.is-error', 'pas de variable');
        $this->client->submitForm('Enregistrer pour tous les canaux', ['text' => 'Je suis un assistant : je ne lis pas les messages.']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-success', 'Telegram : utilisé dès maintenant.');
        self::assertSame([], $this->whatsapp->submitted);
    }

    public function testTheReminderTextEditedBeforeStaysValid(): void
    {
        // Before shared messages, the reminder's text was kept for WhatsApp only.
        static::getContainer()->get(Settings::class)->write('whatsapp_texte', self::NOUVEAU);
        self::assertSame(self::NOUVEAU, $this->templates->text('rappel'));
        $this->client->request('GET', '/fr/parametres/whatsapp/modele');
        self::assertResponseRedirects(self::PAGE, 301);
        $this->client->request('GET', '/fr/parametres/whatsapp/modeles/remplacement');
        self::assertResponseRedirects('/fr/parametres/messages/remplacement', 301);
    }

    public function testTheSharedRules(): void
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

    private static function person(): Person
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $person = new Person('IRIS');
        $person->setPhone('+33600000001');
        $em->persist($person);
        $em->flush();

        return $person;
    }

    /**
     * A template submitted to Meta, in the order of submission.
     *
     * @return array{?string, string, string, string, list<string>, list<string>}
     */
    private function submission(int $index): array
    {
        self::assertArrayHasKey($index, $this->whatsapp->submitted);

        return $this->whatsapp->submitted[$index];
    }
}
