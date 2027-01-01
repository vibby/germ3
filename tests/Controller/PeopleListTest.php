<?php

namespace App\Tests\Controller;

use App\Controller\PersonController;
use App\Entity\Person;
use App\Entity\Role;
use App\Tests\Support\EmptyDatabase;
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
        return $this->em->getRepository(Role::class)->findOneBy(['label' => $label]);
    }

    public function testFilterByNameAndByRole(): void
    {
        $soundDuty = $this->role('Sonorisation');
        $zoe = new \App\Entity\Person('ZOÉ');
        $zoe->setAlias(['ZOZO']);
        $zoe->setRoles([$soundDuty]);
        $this->em->persist($zoe);
        $this->em->persist(new \App\Entity\Person('NOAH'));
        $lea = new \App\Entity\Person('LÉA');
        $lea->setRoles([$soundDuty]);
        $this->em->persist($lea);
        $this->em->flush();

        self::assertSame(['Léa', 'Noah', 'Zoé'], $this->names('/personnes'));
        self::assertSelectorTextContains('#compte-personnes', '3 personnes');
        // Ignoring case and accents; also by another spelling.
        self::assertSame(['Zoé'], $this->names('/personnes?name=zoe'));
        self::assertSame(['Zoé'], $this->names('/personnes?name=zozo'));
        self::assertSame(['Léa', 'Zoé'], $this->names('/personnes?role='.$soundDuty->getId()));
        self::assertSame(['Léa'], $this->names('/personnes?name=lea&role='.$soundDuty->getId()));
        self::assertSelectorTextContains('#compte-personnes', '1 personne correspond');
        self::assertSelectorExists('#filtres a[href="/personnes"]');
        self::assertSame([], $this->names('/personnes?name=%25'));
        self::assertSelectorTextContains('#compte-personnes', 'Aucune personne ne correspond');
        // An unknown role filters nothing.
        self::assertCount(3, $this->names('/personnes?role=999999'));
        // The form always sends its two fields, empty ones included ("All roles", empty name).
        self::assertSame(['Zoé'], $this->names('/personnes?name=zo&role='));
        self::assertResponseIsSuccessful();
        self::assertSame(['Léa', 'Zoé'], $this->names('/personnes?name=&role='.$soundDuty->getId()));
        $this->client->submitForm('Filtrer', ['name' => 'lé', 'role' => ''], 'GET');
        self::assertResponseIsSuccessful();
        self::assertSame(['Léa'], $this->client->getCrawler()->filter('tbody th a')->each(fn ($a) => $a->text()));
        // Tampered values do not end in an error.
        $this->names('/personnes?role=abc&page=xyz');
        self::assertResponseIsSuccessful();
    }

    public function testTheListIsPaged(): void
    {
        $count = PersonController::PER_PAGE + 3;
        for ($i = 1; $i <= $count; ++$i) {
            $this->em->persist(new \App\Entity\Person(sprintf('ANNE%02d', $i)));
        }
        $this->em->flush();

        self::assertCount(PersonController::PER_PAGE, $this->names('/personnes'));
        self::assertSelectorTextContains('#compte-personnes', 'page 1 sur 2');
        self::assertSelectorExists('.pagination a[rel="next"][href="/personnes?page=2"]');
        self::assertCount(3, $this->names('/personnes?page=2'));
        self::assertSelectorExists('.pagination [aria-current="page"]');
        // The filter follows from one page to the next.
        $this->names('/personnes?name=anne');
        self::assertSelectorExists('.pagination a[href="/personnes?name=anne&page=2"]');
        // A page past the last one brings back the last one.
        $this->client->request('GET', '/personnes?page=9');
        self::assertResponseRedirects('/personnes?page=2');
    }
}
