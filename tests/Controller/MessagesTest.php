<?php

namespace App\Tests\Controller;

use App\Entity\SentMessage;
use App\Entity\Person;
use App\Messagerie\Modeles\Modeles;
use App\Reglages\Reglages;
use App\Telegram\ReglagesTelegram;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use App\Tests\Support\FauxTelegram;
use App\Tests\Support\FauxWhatsapp;
use App\Whatsapp\ModeleMessage;
use App\Whatsapp\Rappels;
use App\Whatsapp\ReglagesWhatsapp;
use App\Whatsapp\Remplacements;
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
    private Modeles $modeles;

    protected function setUp(): void
    {
        $this->client = self::connecter(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $c = static::getContainer();
        $this->viderLaBase($c->get(EntityManagerInterface::class));
        $this->whatsapp = $c->get(FauxWhatsapp::class);
        $this->modeles = $c->get(Modeles::class);
        $c->get(ReglagesWhatsapp::class)->enregistrer('123456789', 'jeton-secret', 'rappel_planning', '987654321');
    }

    private function etatWhatsapp(string $page = self::PAGE): \Symfony\Component\DomCrawler\Crawler
    {
        $url = $this->client->request('GET', $page)->filter('#etat-whatsapp [data-url]')->attr('data-url');

        return $this->client->request('GET', $url);
    }

    public function testLaListeMontreChaqueMessageEtSesCanaux(): void
    {
        $crawler = $this->client->request('GET', '/parametres/messages');
        self::assertResponseIsSuccessful();
        self::assertSame(['Rappel avant un service', 'Lien des disponibilités', 'Services du trimestre', 'Demande de remplacement', 'Réponse à un message écrit'],
            $crawler->filter('.g-message .g-carte__titre')->each(fn ($t) => $t->text()));
        self::assertSame(['WhatsApp', 'E-mail', 'Telegram'], $crawler->filter('#message-rappel ~ * .g-pastille, .g-message[data-code="rappel"] .g-pastille')->each(fn ($p) => $p->text()));
        self::assertSelectorTextContains('.g-message[data-code="rappel"] .g-citation', 'Petit rappel');
        // La réponse aux messages écrits ne part pas par e-mail : on n'écrit pas à l'assistant par e-mail.
        self::assertSame(['WhatsApp', 'Telegram'], $crawler->filter('.g-message[data-code="reponse_libre"] .g-pastille')->each(fn ($p) => $p->text()));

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
        self::assertSelectorTextContains('.is-succes', 'Texte enregistré. WhatsApp : soumis à Meta');
        self::assertSelectorTextContains('.is-succes', 'E-mail : utilisé dès maintenant.');
        self::assertSame([[null, 'rappel_planning', 'fr', self::NOUVEAU, Rappels::EXEMPLE, self::BOUTONS]], $this->whatsapp->soumis);
        self::assertSame(self::NOUVEAU, $this->modeles->texte('rappel'));
        self::assertSame("Salut Iris !\nTu es prévu le samedi 9 janv. pour son, merci.", $this->modeles->remplir('rappel', ['Iris', 'samedi 9 janv.', 'son']));

        $this->etatWhatsapp();
        self::assertSelectorTextContains('body', 'en cours de vérification');

        // Retour au texte de départ : rien n'est gardé, Meta reçoit l'ancien texte.
        $this->whatsapp->modele = new ModeleMessage('42', 'APPROVED', 'UTILITY', self::NOUVEAU, null, self::BOUTONS);
        $this->client->request('GET', self::PAGE);
        $this->client->submitForm('Rétablir le texte de départ');
        self::assertSame(Rappels::TEXTE, $this->modeles->texte('rappel'));
        self::assertFalse($this->modeles->estModifie('rappel'));
        self::assertSame(['42', Rappels::TEXTE], [$this->whatsapp->soumis[1][0], $this->whatsapp->soumis[1][3]]);
    }

    public function testLeTexteChangeAussiLesEnvoisParEmailEtTelegram(): void
    {
        $this->modeles->enregistrer('remplacement', 'Bonjour {{1}}, {{2}} ne peut pas assurer {{3}} le {{4}}. Tu prends ?');
        self::assertSame('Bonjour Iris, Marc ne peut pas assurer son le samedi 9 janv. Tu prends ?', $this->modeles->remplir('remplacement', ['Iris', 'Marc', 'son', 'samedi 9 janv']));
        $this->modeles->enregistrer('reponse_libre', 'Je suis un assistant : voici tes liens.');
        self::assertSame('Je suis un assistant : voici tes liens.', static::getContainer()->get(\App\Messagerie\EspacePersonnel::class)->reponse(self::personne())['texte']);
    }

    public function testUnTexteRefuseResteAffiche(): void
    {
        $this->client->request('GET', self::PAGE);
        $this->client->submitForm('Enregistrer pour tous les canaux', ['texte' => 'Bonjour {{1}} !']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-erreur', 'une fois chacun {{1}}, {{2}} et {{3}}');
        self::assertSelectorTextContains('textarea', 'Bonjour {{1}} !');

        // Une règle de Meta : refusé pour tous, puisque le texte est commun.
        $this->client->submitForm('Enregistrer pour tous les canaux', ['texte' => 'Bonjour {{1}}, le {{2}} pour {{3}}']);
        self::assertSelectorTextContains('.is-erreur', 'commence ou finit par une variable');
        self::assertSame([], $this->whatsapp->soumis);
        self::assertSame(Rappels::TEXTE, $this->modeles->texte('rappel'));
    }

    public function testPendantLaVerificationLeTexteEstGardeEtSoumisPlusTard(): void
    {
        $this->whatsapp->modele = new ModeleMessage('42', 'PENDING', 'UTILITY', Rappels::TEXTE, null, self::BOUTONS);
        $this->client->request('GET', self::PAGE);
        $this->client->submitForm('Enregistrer pour tous les canaux', ['texte' => self::NOUVEAU]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-erreur', 'WhatsApp : Meta n’accepte pas de modification');
        self::assertSame(self::NOUVEAU, $this->modeles->texte('rappel'));
        self::assertSame([], $this->whatsapp->soumis);

        $this->etatWhatsapp();
        self::assertSelectorTextContains('body', 'WhatsApp envoie encore l’ancien texte');
        self::assertSelectorTextContains('details', Rappels::TEXTE);
        self::assertSelectorNotExists('button');

        // Approuvé entre-temps : le texte de germ se soumet depuis l'état du canal.
        $this->whatsapp->modele = new ModeleMessage('42', 'APPROVED', 'UTILITY', Rappels::TEXTE, null, self::BOUTONS);
        $crawler = $this->etatWhatsapp();
        $this->client->submit($crawler->selectButton('Soumettre à Meta')->form());
        self::assertResponseRedirects(self::PAGE);
        self::assertSame(['42', self::NOUVEAU], [$this->whatsapp->soumis[0][0], $this->whatsapp->soumis[0][3]]);
    }

    public function testLesEtatsChezMeta(): void
    {
        $this->whatsapp->modele = new ModeleMessage('42', 'APPROVED', 'UTILITY', Rappels::TEXTE, null, self::BOUTONS);
        $this->etatWhatsapp();
        self::assertSelectorTextContains('body', 'approuvé. WhatsApp envoie ce texte.');
        self::assertSelectorExists('.g-pastille.is-ok');

        $this->whatsapp->modele = new ModeleMessage('42', 'REJECTED', 'MARKETING', Rappels::TEXTE, 'INVALID_FORMAT', self::BOUTONS);
        $this->etatWhatsapp();
        self::assertSelectorTextContains('body', 'refusé (motif : INVALID_FORMAT)');
        self::assertSelectorTextContains('body', 'catégorie MARKETING');
        self::assertSelectorTextContains('button', 'Soumettre de nouveau à Meta');

        // Les boutons ont changé dans germ : même texte, à soumettre de nouveau.
        $this->whatsapp->modele = new ModeleMessage('42', 'APPROVED', 'UTILITY', Rappels::TEXTE, null, ['Oui']);
        $this->etatWhatsapp();
        self::assertSelectorTextContains('body', 'les boutons ont changé');

        $this->whatsapp->modele = null;
        $this->etatWhatsapp();
        self::assertSelectorTextContains('body', 'n’existe pas encore');

        $this->client->request('GET', '/parametres/messages/rappel/etat/inconnu');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/parametres/messages/reponse_libre/etat/email');
        self::assertResponseStatusCodeSame(404);
    }

    public function testSansCompteWhatsappLeTexteSeModifieQuandMeme(): void
    {
        static::getContainer()->get(ReglagesWhatsapp::class)->enregistrer('123456789', 'jeton-secret', 'rappel_planning', '');
        $this->client->request('GET', '/parametres/messages/remplacement');
        self::assertSelectorNotExists('#etat-whatsapp [data-url]');
        self::assertSelectorTextContains('#etat-whatsapp', 'renseignez l’identifiant du compte WhatsApp');

        $this->client->submitForm('Enregistrer pour tous les canaux', ['texte' => 'Bonjour {{1}}, {{2}} ne peut pas assurer {{3}} le {{4}}. Tu prends ?']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-succes', 'à soumettre à Meta quand le compte WhatsApp sera relié');
        self::assertTrue($this->modeles->estModifie('remplacement'));
        self::assertSame([], $this->whatsapp->soumis);
    }

    public function testLaReponseAuxMessagesEcritsNAPasDeModeleMeta(): void
    {
        static::getContainer()->get(ReglagesTelegram::class)->enregistrer('1:abc', 'germ_test_bot', 'secret');
        $this->client->request('GET', '/parametres/messages/reponse_libre');
        self::assertSelectorNotExists('#apercu-email');
        self::assertSelectorTextContains('#apercu-telegram', 'Tes prochains services');
        self::assertSelectorTextContains('#etat-whatsapp', 'sans modèle à faire approuver');

        $this->client->submitForm('Enregistrer pour tous les canaux', ['texte' => 'Je ne lis pas les messages {{1}}.']);
        self::assertSelectorTextContains('.is-erreur', 'pas de variable');
        $this->client->submitForm('Enregistrer pour tous les canaux', ['texte' => 'Je suis un assistant : je ne lis pas les messages.']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-succes', 'Telegram : utilisé dès maintenant.');
        self::assertSame([], $this->whatsapp->soumis);
    }

    public function testLeTexteDuRappelModifieAvantResteValable(): void
    {
        // Avant les messages communs, le texte du rappel était gardé pour WhatsApp seulement.
        static::getContainer()->get(Reglages::class)->ecrire('whatsapp_texte', self::NOUVEAU);
        self::assertSame(self::NOUVEAU, $this->modeles->texte('rappel'));
        $this->client->request('GET', '/parametres/whatsapp/modele');
        self::assertResponseRedirects(self::PAGE, 301);
        $this->client->request('GET', '/parametres/whatsapp/modeles/remplacement');
        self::assertResponseRedirects('/parametres/messages/remplacement', 301);
    }

    public function testLesReglesCommunes(): void
    {
        $rappel = $this->modeles->modele('rappel');
        self::assertNull(Modeles::erreurDeTexte($rappel, Rappels::TEXTE));
        foreach ([
            ' ' => 'Écrivez',
            'Bonjour {{1}}, le {{2}} merci' => 'une fois chacun',
            'Bonjour {{1}} {{1}}, le {{2}} pour {{3}} merci' => 'une fois chacun',
            'Bonjour {{1}}, le {{2}} pour {{3}} et {{4}} merci' => 'une fois chacun',
            'Bonjour {{1}}, le {{2}} pour {3} merci {{3}}' => 'accolades',
        ] as $texte => $erreur) {
            self::assertStringContainsString($erreur, \App\Langue\Traduisible::enFrancais(Modeles::erreurDeTexte($rappel, $texte)), $texte);
        }
        self::assertNull(Modeles::erreurDeTexte($this->modeles->modele('remplacement'), Remplacements::TEXTE));
    }

    private static function personne(): \App\Entity\Person
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $personne = new \App\Entity\Person('IRIS');
        $personne->setPhone('+33600000001');
        $em->persist($personne);
        $em->flush();

        return $personne;
    }
}
