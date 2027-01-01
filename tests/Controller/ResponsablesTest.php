<?php

namespace App\Tests\Controller;

use App\Entity\Department;
use App\Entity\Person;
use App\Security\Invitations;
use App\Security\AdminUser;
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
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
    }

    private function coordinator(string $name, ?\App\Entity\Department $department = null): \App\Entity\Person
    {
        $p = new \App\Entity\Person($name);
        $p->setAdmin(true);
        $p->setEmail(mb_strtolower($name).'@example.org');
        $p->setPassword('empreinte-de-test');
        $p->setDepartment($department);
        $this->em->persist($p);
        $this->em->flush();

        return $p;
    }

    public function testLaPageListeLesResponsablesEtInvite(): void
    {
        $sound = new \App\Entity\Department('Son');
        $this->em->persist($sound);
        $this->coordinator('PAULINE', $sound);
        $this->coordinator('MARC');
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
        $sound = new \App\Entity\Department('Son');
        $this->em->persist($sound);
        $pauline = $this->coordinator('PAULINE', $sound);
        // Sans mot de passe : elle n'a pas encore suivi son invitation.
        $pauline->setAdmin(false);
        $pauline->setAdmin(true);
        $this->em->flush();
        static::getContainer()->get(Invitations::class)->invite('pauline@example.org', $pauline, 'Marc', $sound);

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
        $sound = new \App\Entity\Department('Son');
        $this->em->persist($sound);
        $pauline = $this->coordinator('PAULINE', $sound);
        $marc = $this->coordinator('MARC', $sound);

        $this->client->request('POST', '/personnes/'.$marc->getId().'/declasser', ['_token' => 'faux']);
        self::assertResponseStatusCodeSame(403);

        // Un responsable de département ne déclasse personne.
        $this->client->loginUser(AdminUser::of($pauline), 'main');
        $this->client->request('POST', '/personnes/'.$marc->getId().'/declasser');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/personnes/responsables');
        self::assertResponseStatusCodeSame(403);
        $this->em->clear();
        self::assertTrue($this->em->find(\App\Entity\Person::class, $marc->getId())->isAdmin());
    }

    public function testUnSuperAdminNeSeDeclassePasLuiMeme(): void
    {
        $sound = new \App\Entity\Department('Son');
        $this->em->persist($sound);
        $marc = $this->coordinator('MARC');
        $this->coordinator('PAULINE', $sound);
        $zoe = new \App\Entity\Person('ZOÉ');
        $this->em->persist($zoe);
        $this->em->flush();
        $this->client->loginUser(AdminUser::of($marc), 'main');

        // La page des responsables ne lui propose pas de se déclasser.
        $crawler = $this->client->request('GET', '/personnes/responsables');
        $rows = $crawler->filter('[data-responsable]');
        self::assertCount(1, $rows->filter('[data-soi-meme]'));
        self::assertCount(1, $rows->filter('button'), 'Seule Pauline peut être déclassée.');
        $invitationToken = $crawler->filter('form[action="/personnes/inviter"] input[name="_token"]')->attr('value');

        // Ni par « Déclasser »…
        $this->client->request('POST', '/personnes/'.$marc->getId().'/declasser');
        self::assertResponseRedirects('/personnes/responsables#inviter');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash.is-error', 'Vous ne pouvez pas vous déclasser vous-même');

        // … ni en se rangeant dans un département depuis sa fiche…
        $crawler = $this->client->request('GET', '/personnes/'.$marc->getId());
        self::assertSelectorExists('[data-soi-meme]');
        self::assertSelectorNotExists('select[name="departement"]');
        self::assertSelectorNotExists('button[form="declasser"]');
        self::assertSelectorNotExists('form[action$="/supprimer"]');
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['nom_de_famille'] = 'Martin';
        $form['departement']->setValue((string) $sound->getId());
        $this->client->submit($form);
        self::assertSelectorTextContains('.g-flash.is-error', 'Vous ne pouvez pas changer votre propre département');

        // … ni en supprimant sa fiche (le jeton vient de la fiche de Zoé)…
        $crawler = $this->client->request('GET', '/personnes/'.$zoe->getId());
        $this->client->request('POST', '/personnes/'.$marc->getId().'/supprimer', ['_token' => $crawler->filter('form[action$="/supprimer"] input[name="_token"]')->attr('value')]);
        self::assertResponseRedirects('/personnes/'.$marc->getId());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash.is-error', 'Vous ne pouvez pas supprimer votre propre fiche');

        // … ni en s'invitant avec un département.
        $this->client->request('POST', '/personnes/inviter', ['_token' => $invitationToken, 'email' => 'marc@example.org', 'departement' => (string) $sound->getId()]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash.is-error', 'Vous ne pouvez pas vous inviter vous-même');

        $this->em->clear();
        $marc = $this->em->find(\App\Entity\Person::class, $marc->getId());
        self::assertTrue($marc->isAdmin());
        self::assertNull($marc->getDepartment(), 'Toujours super admin.');
        self::assertNotNull($marc->getPassword());
        self::assertSame([], static::getContainer()->get(Invitations::class)->pendingFor($marc));
    }
}
