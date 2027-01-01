<?php

namespace App\Tests\Controller;

use App\Entity\Department;
use App\Entity\Person;
use App\Security\Invitations;
use App\Security\AdminUser;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\Login;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** The coordinators page, and demotion to plain member. */
final class CoordinatorsTest extends WebTestCase
{
    use EmptyDatabase;
    use Login;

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

    public function testThePageListsCoordinatorsAndInvites(): void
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
        self::assertSame(['Marc · super admin', 'Pauline · département Son'], $this->client->getCrawler()->filter('[data-coordinator] > span')->each(fn ($s) => preg_replace('/ · \S+@example\.org$/', '', trim(preg_replace('/\s+/', ' ', $s->text())))));
        // We invite for a record without an account.
        self::assertSame(['', (string) $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => 'ZOÉ'])->getId()], $this->client->getCrawler()->filter('select[name="person"] option')->each(fn ($o) => $o->attr('value')));
    }

    public function testDemoteToPlainMember(): void
    {
        $sound = new \App\Entity\Department('Son');
        $this->em->persist($sound);
        $pauline = $this->coordinator('PAULINE', $sound);
        // Without a password: she has not followed her invitation yet.
        $pauline->setAdmin(false);
        $pauline->setAdmin(true);
        $this->em->flush();
        static::getContainer()->get(Invitations::class)->invite('pauline@example.org', $pauline, 'Marc', $sound);

        $crawler = $this->client->request('GET', '/personnes/responsables');
        $this->client->submit($crawler->filter('[data-coordinator]')->selectButton('Déclasser en simple membre')->form());
        self::assertResponseRedirects('/personnes/responsables#inviter');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash', 'Pauline n’est plus responsable');
        self::assertSelectorNotExists('[data-coordinator]');
        // Her pending invitation would not put her back in the group.
        self::assertSelectorNotExists('[data-invitation]');

        $this->em->clear();
        $pauline = $this->em->find(\App\Entity\Person::class, $pauline->getId());
        self::assertFalse($pauline->isAdmin());
        self::assertNull($pauline->getDepartment());
        self::assertNull($pauline->getPassword());
        self::assertSame('pauline@example.org', $pauline->getEmail(), 'La fiche reste, e-mail compris.');
    }

    public function testDemotingNeedsATokenAndASuperAdmin(): void
    {
        $sound = new \App\Entity\Department('Son');
        $this->em->persist($sound);
        $pauline = $this->coordinator('PAULINE', $sound);
        $marc = $this->coordinator('MARC', $sound);

        $this->client->request('POST', '/personnes/'.$marc->getId().'/declasser', ['_token' => 'faux']);
        self::assertResponseStatusCodeSame(403);

        // A department coordinator demotes nobody.
        $this->client->loginUser(AdminUser::of($pauline), 'main');
        $this->client->request('POST', '/personnes/'.$marc->getId().'/declasser');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/personnes/responsables');
        self::assertResponseStatusCodeSame(403);
        $this->em->clear();
        self::assertTrue($this->em->find(\App\Entity\Person::class, $marc->getId())->isAdmin());
    }

    public function testASuperAdminDoesNotDemoteThemself(): void
    {
        $sound = new \App\Entity\Department('Son');
        $this->em->persist($sound);
        $marc = $this->coordinator('MARC');
        $this->coordinator('PAULINE', $sound);
        $zoe = new \App\Entity\Person('ZOÉ');
        $this->em->persist($zoe);
        $this->em->flush();
        $this->client->loginUser(AdminUser::of($marc), 'main');

        // The coordinators page does not offer her to demote herself.
        $crawler = $this->client->request('GET', '/personnes/responsables');
        $rows = $crawler->filter('[data-coordinator]');
        self::assertCount(1, $rows->filter('[data-self]'));
        self::assertCount(1, $rows->filter('button'), 'Seule Pauline peut être déclassée.');
        $invitationToken = $crawler->filter('form[action="/personnes/inviter"] input[name="_token"]')->attr('value');

        // Neither through "Demote"…
        $this->client->request('POST', '/personnes/'.$marc->getId().'/declasser');
        self::assertResponseRedirects('/personnes/responsables#inviter');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash.is-error', 'Vous ne pouvez pas vous déclasser vous-même');

        // … nor by putting herself in a department from her record…
        $crawler = $this->client->request('GET', '/personnes/'.$marc->getId());
        self::assertSelectorExists('[data-self]');
        self::assertSelectorNotExists('select[name="department"]');
        self::assertSelectorNotExists('button[form="declasser"]');
        self::assertSelectorNotExists('form[action$="/supprimer"]');
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['last_name'] = 'Martin';
        $form['department']->setValue((string) $sound->getId());
        $this->client->submit($form);
        self::assertSelectorTextContains('.g-flash.is-error', 'Vous ne pouvez pas changer votre propre département');

        // … nor by deleting her record (the token comes from Zoé's record)…
        $crawler = $this->client->request('GET', '/personnes/'.$zoe->getId());
        $this->client->request('POST', '/personnes/'.$marc->getId().'/supprimer', ['_token' => $crawler->filter('form[action$="/supprimer"] input[name="_token"]')->attr('value')]);
        self::assertResponseRedirects('/personnes/'.$marc->getId());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash.is-error', 'Vous ne pouvez pas supprimer votre propre fiche');

        // … nor by inviting herself with a department.
        $this->client->request('POST', '/personnes/inviter', ['_token' => $invitationToken, 'email' => 'marc@example.org', 'department' => (string) $sound->getId()]);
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
