<?php

namespace App\Tests\Controller;

use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use App\Tests\Support\FauxWhatsapp;
use App\Whatsapp\ModeleMessage;
use App\Whatsapp\NumeroWhatsapp;
use App\Whatsapp\Rappels;
use App\Whatsapp\ReglagesWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ModeleWhatsappTest extends WebTestCase
{
    use BaseVide;
    use Connexion;

    private const PAGE = '/parametres/whatsapp/modele';
    private const NOUVEAU = "Salut {{1}} !\nTu es prévu le {{2}} pour {{3}}, merci.";

    private KernelBrowser $client;
    private FauxWhatsapp $whatsapp;
    private ReglagesWhatsapp $reglages;

    protected function setUp(): void
    {
        $this->client = self::connecter(static::createClient());
        $this->client->disableReboot();
        $c = static::getContainer();
        $this->viderLaBase($c->get(EntityManagerInterface::class));
        $this->whatsapp = $c->get(FauxWhatsapp::class);
        $this->reglages = $c->get(ReglagesWhatsapp::class);
        $this->reglages->enregistrer('123456789', 'jeton-secret', 'rappel_planning', '987654321');
    }

    public function testSansIdentifiantDeCompte(): void
    {
        $crawler = $this->client->request('GET', '/parametres');
        $this->client->submit($crawler->selectButton('Enregistrer WhatsApp')->form(['id_compte' => '']));
        $this->client->followRedirect();
        $this->client->request('GET', self::PAGE);

        self::assertSelectorTextContains('.g-flash', 'identifiant du compte');
        self::assertSelectorNotExists('textarea');
    }

    public function testCreeLeModeleAbsent(): void
    {
        $this->client->request('GET', self::PAGE);
        self::assertSelectorTextContains('.u-padding.u-border', 'n’existe pas encore');

        $this->client->submitForm('Soumettre à Meta');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.is-succes', 'soumis à Meta');
        self::assertSame([[null, 'rappel_planning', 'fr', Rappels::TEXTE, Rappels::EXEMPLE, ['Je confirme', 'Je ne suis plus disponible']]], $this->whatsapp->soumis);
        self::assertSelectorTextContains('.u-padding.u-border', 'en cours de vérification');
        self::assertSelectorExists('button[disabled]');
    }

    public function testModifieUnModeleApprouve(): void
    {
        $this->whatsapp->modele = new ModeleMessage('42', 'APPROVED', 'UTILITY', Rappels::TEXTE);
        $this->client->request('GET', self::PAGE);
        $this->client->submitForm('Soumettre à Meta', ['texte' => str_replace("\n", "\r\n", self::NOUVEAU)]);

        self::assertResponseRedirects(self::PAGE);
        self::assertSame(['42', self::NOUVEAU], [$this->whatsapp->soumis[0][0], $this->whatsapp->soumis[0][3]]);
        self::assertSame(self::NOUVEAU, $this->reglages->texte());
    }

    public function testUnTexteRefuseResteAffiche(): void
    {
        $this->whatsapp->modele = new ModeleMessage('42', 'REJECTED', 'UTILITY', Rappels::TEXTE, 'INVALID_FORMAT');
        $this->client->request('GET', self::PAGE);
        self::assertSelectorTextContains('.u-padding.u-border', 'INVALID_FORMAT');
        $this->client->submitForm('Soumettre à Meta', ['texte' => 'Bonjour {{1}} !']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.is-erreur', 'une fois chacun');
        self::assertSelectorTextContains('textarea', 'Bonjour {{1}} !');
        self::assertSame([], $this->whatsapp->soumis);
    }

    public function testPasDeModificationPendantLaVerification(): void
    {
        $this->whatsapp->modele = new ModeleMessage('42', 'APPROVED', 'UTILITY', Rappels::TEXTE);
        $formulaire = $this->client->request('GET', self::PAGE)->selectButton('Soumettre à Meta')->form(['texte' => self::NOUVEAU]);
        $this->whatsapp->modele = new ModeleMessage('42', 'PENDING', 'UTILITY', Rappels::TEXTE);
        $this->client->submit($formulaire);

        self::assertSelectorTextContains('.is-erreur', 'ne peut pas être modifié');
        self::assertSame([], $this->whatsapp->soumis);
    }

    public function testReprendLeTexteChangeChezMeta(): void
    {
        $this->whatsapp->modele = new ModeleMessage('42', 'APPROVED', 'UTILITY', self::NOUVEAU);
        $this->client->request('GET', self::PAGE);
        self::assertSame(self::NOUVEAU, $this->reglages->texte());

        // Un autre modèle a un autre texte.
        $this->reglages->enregistrer('123456789', '', 'autre_modele', '987654321');
        self::assertSame(Rappels::TEXTE, $this->reglages->texte());
    }

    public function testLesParametresMontrentLEtat(): void
    {
        $this->whatsapp->modele = new ModeleMessage('42', 'PENDING', 'UTILITY', Rappels::TEXTE);
        $url = $this->client->request('GET', '/parametres')->filter('#etat-modele')->attr('data-url');
        $this->client->request('GET', $url);
        self::assertSelectorTextContains('body', 'en cours de vérification');
        self::assertSelectorTextContains('body', 'seront refusés');

        $this->whatsapp->modele = new ModeleMessage('42', 'APPROVED', 'UTILITY', Rappels::TEXTE);
        $this->client->request('GET', $url);
        self::assertSelectorTextContains('body', 'approuvé');
        self::assertSelectorTextNotContains('body', 'refusés');

        $this->whatsapp->modele = null;
        $this->client->request('GET', $url);
        self::assertSelectorTextContains('body', 'n’existe pas chez Meta');
    }

    public function testVerifierLeNomAffiche(): void
    {
        $verifier = function (): void {
            $crawler = $this->client->request('GET', '/parametres');
            $this->client->submit($crawler->selectButton('Vérifier le nom affiché auprès de Meta')->form());
            $this->client->followRedirect();
        };

        $this->whatsapp->numero = new NumeroWhatsapp('+1 555-000-0000', 'Église de test', 'NONE');
        $verifier();
        self::assertSelectorTextContains('.is-erreur', 'nom affiché « Église de test » : jamais soumis à Meta');
        self::assertSelectorTextContains('.is-erreur', 'code 131037');

        // Ce que Meta renvoie avant la première approbation, en minuscules.
        $this->whatsapp->numero = new NumeroWhatsapp('+1 555-000-0000', 'Église de test', 'non_exists', 'PENDING_REVIEW');
        $verifier();
        self::assertSelectorTextContains('.is-erreur', '« Église de test » : aucun nom encore approuvé pour ce numéro. Changement de nom demandé : en cours d’examen par Meta.');

        $this->whatsapp->numero = new NumeroWhatsapp('+1 555-000-0000', 'Église de test', 'APPROVED', 'PENDING_REVIEW');
        $verifier();
        self::assertSelectorTextContains('.is-succes', 'approuvé. Changement de nom demandé : en cours d’examen par Meta.');

        $this->whatsapp->refuse = 'Refusé par WhatsApp : jeton expiré (code 190).';
        $verifier();
        self::assertSelectorTextContains('.is-erreur', 'jeton expiré');
    }

    public function testSansCompteLesParametresNInterrogentPasMeta(): void
    {
        $this->reglages->enregistrer('123456789', '', 'rappel_planning');
        $this->client->request('GET', '/parametres');
        self::assertSelectorNotExists('#etat-modele');
        $this->client->request('GET', '/parametres/whatsapp/etat');
        self::assertResponseStatusCodeSame(404);
    }

    public function testChaqueModeleASonAccordeonEtSonEtat(): void
    {
        $crawler = $this->client->request('GET', '/parametres');
        self::assertSame(['Message de rappel', 'Message du lien des disponibilités', 'Message des services du trimestre', 'Message de demande de remplacement'],
            $crawler->filter('#rappel > summary, [id^="modele-"] > summary')->each(fn ($s) => $s->text()));
        self::assertSelectorTextContains('#modele-services', 'Tout est bon');
        self::assertSelectorTextContains('#modele-services', 'services_du_trimestre');

        $this->whatsapp->modele = new ModeleMessage('7', 'PENDING', 'UTILITY', 'x');
        $this->client->request('GET', '/parametres/whatsapp/etat/services');
        self::assertSelectorTextContains('body', 'en cours de vérification');
        self::assertSelectorTextContains('body', 'Ces messages seront refusés');
        $this->client->request('GET', '/parametres/whatsapp/etat/inconnu');
        self::assertResponseStatusCodeSame(404);
    }
}
