<?php

namespace App\Tests\Controller;

use App\Controller\Admin\PersonController;
use App\Entity\Person;
use App\Entity\Role;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** The people list: filter by name, by role, and pages. */
final class PeopleListTest extends WebTestCase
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

    /** @return list<string> the names on the page shown */
    private function names(string $address): array
    {
        return $this->client->request('GET', $address)->filter('tbody th a')->each(fn ($a) => $a->text());
    }

    private function role(string $label): Role
    {
        return Given::found($this->em->getRepository(Role::class)->findOneBy(['label' => $label]));
    }

    public function testFilterByNameAndByRole(): void
    {
        $soundDuty = $this->role('Sonorisation');
        $zoe = new Person('ZOÉ');
        $zoe->setAlias(['ZOZO']);
        $zoe->setRoles([$soundDuty]);
        $this->em->persist($zoe);
        $this->em->persist(new Person('NOAH'));
        $lea = new Person('LÉA');
        $lea->setRoles([$soundDuty]);
        $this->em->persist($lea);
        $this->em->flush();

        self::assertSame(['Léa', 'Noah', 'Zoé'], $this->names('/fr/personnes'));
        self::assertSelectorTextContains('#people-count', '3 personnes');
        // Ignoring case and accents; also by another spelling.
        self::assertSame(['Zoé'], $this->names('/fr/personnes?name=zoe'));
        self::assertSame(['Zoé'], $this->names('/fr/personnes?name=zozo'));
        self::assertSame(['Léa', 'Zoé'], $this->names('/fr/personnes?role='.$soundDuty->getId()));
        self::assertSame(['Léa'], $this->names('/fr/personnes?name=lea&role='.$soundDuty->getId()));
        self::assertSelectorTextContains('#people-count', '1 personne correspond');
        self::assertSelectorExists('#filters a[href="/fr/personnes"]');
        self::assertSame([], $this->names('/fr/personnes?name=%25'));
        self::assertSelectorTextContains('#people-count', 'Aucune personne ne correspond');
        // An unknown role filters nothing.
        self::assertCount(3, $this->names('/fr/personnes?role=999999'));
        // The form always sends its two fields, empty ones included ("All roles", empty name).
        self::assertSame(['Zoé'], $this->names('/fr/personnes?name=zo&role='));
        self::assertResponseIsSuccessful();
        self::assertSame(['Léa', 'Zoé'], $this->names('/fr/personnes?name=&role='.$soundDuty->getId()));
        $this->client->submitForm('Filtrer', ['name' => 'lé', 'role' => ''], 'GET');
        self::assertResponseIsSuccessful();
        self::assertSame(['Léa'], $this->client->getCrawler()->filter('tbody th a')->each(fn ($a) => $a->text()));
        // Tampered values do not end in an error.
        $this->names('/fr/personnes?role=abc&page=xyz');
        self::assertResponseIsSuccessful();
    }

    public function testTheListIsPaged(): void
    {
        $count = PersonController::PER_PAGE + 3;
        for ($i = 1; $i <= $count; ++$i) {
            $this->em->persist(new Person(sprintf('ANNE%02d', $i)));
        }
        $this->em->flush();

        self::assertCount(PersonController::PER_PAGE, $this->names('/fr/personnes'));
        self::assertSelectorTextContains('#people-count', 'page 1 sur 2');
        self::assertSelectorExists('.pagination a[rel="next"][href="/fr/personnes?page=2"]');
        self::assertCount(3, $this->names('/fr/personnes?page=2'));
        self::assertSelectorExists('.pagination [aria-current="page"]');
        // The filter follows from one page to the next.
        $this->names('/fr/personnes?name=anne');
        self::assertSelectorExists('.pagination a[href="/fr/personnes?name=anne&page=2"]');
        // A page past the last one brings back the last one.
        $this->client->request('GET', '/fr/personnes?page=9');
        self::assertResponseRedirects('/fr/personnes?page=2');
    }
}
