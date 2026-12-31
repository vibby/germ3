<?php

namespace App\Tests\Controller;

use App\Entity\Department;
use App\Entity\Person;
use App\Security\Invitations;
use App\Security\Responsable;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** La page des responsables, et le déclassement en simple membre. */
final class ResponsablesTest extends WebTestCase
{
    use BaseVide;
    use Connexion;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = self::connecter(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
    }

    private function responsable(string $nom, ?\App\Entity\Department $departement = null): \App\Entity\Person
    {
        $p = new \App\Entity\Person($nom);
        $p->setAdmin(true);
        $p->setEmail(mb_strtolower($nom).'@example.org');
        $p->setPassword('empreinte-de-test');
        $p->setDepartment($departement);
        $this->em->persist($p);
        $this->em->flush();

        return $p;
    }

    public function testLaPageListeLesResponsablesEtInvite(): void
    {
        $son = new \App\Entity\Department('Son');
        $this->em->persist($son);
        $this->responsable('PAULINE', $son);
        $this->responsable('MARC');
        $this->em->persist(new \App\Entity\Person('ZOÉ'));
        $this->em->flush();

        $crawler = $this->client->request('GET', '/personnes');
        self::assertSelectorNotExists('section[aria-labelledby="inviter"]');
        $this->client->click($crawler->selectLink('Responsables')->link());
        self::assertResponseIsSuccessful();
        self::assertSame(['Marc · super admin', 'Pauline · département Son'], $this->client->getCrawler()->filter('[data-responsable] > span')->each(fn ($s) => preg_replace('/ · \S+@example\.org$/', '', trim(preg_replace('/\s+/', ' ', $s->text())))));
        // On invite pour une fiche sans compte.
        self::assertSame(['', (string) $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'ZOÉ'])->getId()], $this->client->getCrawler()->filter('select[name="personne"] option')->each(fn ($o) => $o->attr('value')));
    }

    public function testDeclasserEnSimpleMembre(): void
    {
        $son = new \App\Entity\Department('Son');
        $this->em->persist($son);
        $pauline = $this->responsable('PAULINE', $son);
        // Sans mot de passe : elle n'a pas encore suivi son invitation.
        $pauline->setAdmin(false);
        $pauline->setAdmin(true);
        $this->em->flush();
        static::getContainer()->get(Invitations::class)->inviter('pauline@example.org', $pauline, 'Marc', $son);

        $crawler = $this->client->request('GET', '/personnes/responsables');
        $this->client->submit($crawler->filter('[data-responsable]')->selectButton('Déclasser en simple membre')->form());
        self::assertResponseRedirects('/personnes/responsables#inviter');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash', 'Pauline n’est plus responsable');
        self::assertSelectorNotExists('[data-responsable]');
        // Son invitation en attente ne la remettrait pas au groupe.
        self::assertSelectorNotExists('[data-invitation]');

        $this->em->clear();
        $pauline = $this->em->find(\App\Entity\Person::class, $pauline->getId());
        self::assertFalse($pauline->isAdmin());
        self::assertNull($pauline->getDepartment());
        self::assertNull($pauline->getPassword());
        self::assertSame('pauline@example.org', $pauline->getEmail(), 'La fiche reste, e-mail compris.');
    }

    public function testDeclasserDemandeUnJetonEtUnSuperAdmin(): void
    {
        $son = new \App\Entity\Department('Son');
        $this->em->persist($son);
        $pauline = $this->responsable('PAULINE', $son);
        $marc = $this->responsable('MARC', $son);

        $this->client->request('POST', '/personnes/'.$marc->getId().'/declasser', ['_token' => 'faux']);
        self::assertResponseStatusCodeSame(403);

        // Un responsable de département ne déclasse personne.
        $this->client->loginUser(Responsable::de($pauline), 'main');
        $this->client->request('POST', '/personnes/'.$marc->getId().'/declasser');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/personnes/responsables');
        self::assertResponseStatusCodeSame(403);
        $this->em->clear();
        self::assertTrue($this->em->find(\App\Entity\Person::class, $marc->getId())->isAdmin());
    }

    public function testUnSuperAdminNeSeDeclassePasLuiMeme(): void
    {
        $son = new \App\Entity\Department('Son');
        $this->em->persist($son);
        $marc = $this->responsable('MARC');
        $this->responsable('PAULINE', $son);
        $zoe = new \App\Entity\Person('ZOÉ');
        $this->em->persist($zoe);
        $this->em->flush();
        $this->client->loginUser(Responsable::de($marc), 'main');

        // La page des responsables ne lui propose pas de se déclasser.
        $crawler = $this->client->request('GET', '/personnes/responsables');
        $lignes = $crawler->filter('[data-responsable]');
        self::assertCount(1, $lignes->filter('[data-soi-meme]'));
        self::assertCount(1, $lignes->filter('button'), 'Seule Pauline peut être déclassée.');
        $jetonInvitation = $crawler->filter('form[action="/personnes/inviter"] input[name="_token"]')->attr('value');

        // Ni par « Déclasser »…
        $this->client->request('POST', '/personnes/'.$marc->getId().'/declasser');
        self::assertResponseRedirects('/personnes/responsables#inviter');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash.is-erreur', 'Vous ne pouvez pas vous déclasser vous-même');

        // … ni en se rangeant dans un département depuis sa fiche…
        $crawler = $this->client->request('GET', '/personnes/'.$marc->getId());
        self::assertSelectorExists('[data-soi-meme]');
        self::assertSelectorNotExists('select[name="departement"]');
        self::assertSelectorNotExists('button[form="declasser"]');
        self::assertSelectorNotExists('form[action$="/supprimer"]');
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['nom_de_famille'] = 'Martin';
        $form['departement']->setValue((string) $son->getId());
        $this->client->submit($form);
        self::assertSelectorTextContains('.g-flash.is-erreur', 'Vous ne pouvez pas changer votre propre département');

        // … ni en supprimant sa fiche (le jeton vient de la fiche de Zoé)…
        $crawler = $this->client->request('GET', '/personnes/'.$zoe->getId());
        $this->client->request('POST', '/personnes/'.$marc->getId().'/supprimer', ['_token' => $crawler->filter('form[action$="/supprimer"] input[name="_token"]')->attr('value')]);
        self::assertResponseRedirects('/personnes/'.$marc->getId());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash.is-erreur', 'Vous ne pouvez pas supprimer votre propre fiche');

        // … ni en s'invitant avec un département.
        $this->client->request('POST', '/personnes/inviter', ['_token' => $jetonInvitation, 'email' => 'marc@example.org', 'departement' => (string) $son->getId()]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash.is-erreur', 'Vous ne pouvez pas vous inviter vous-même');

        $this->em->clear();
        $marc = $this->em->find(\App\Entity\Person::class, $marc->getId());
        self::assertTrue($marc->isAdmin());
        self::assertNull($marc->getDepartment(), 'Toujours super admin.');
        self::assertNotNull($marc->getPassword());
        self::assertSame([], static::getContainer()->get(Invitations::class)->enAttentePour($marc));
    }
}
