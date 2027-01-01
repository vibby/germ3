<?php

namespace App\Tests\Controller;

use App\Controller\PersonController;
use App\Entity\Person;
use App\Entity\Role;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** La liste des personnes : filtre par nom, par rôle, et pages. */
final class ListePersonnesTest extends WebTestCase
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

    /** @return list<string> les noms de la page affichée */
    private function names(string $address): array
    {
        return $this->client->request('GET', $address)->filter('tbody th a')->each(fn ($a) => $a->text());
    }

    private function role(string $label): Role
    {
        return $this->em->getRepository(Role::class)->findOneBy(['label' => $label]);
    }

    public function testFiltrerParNomEtParRole(): void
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
        // Sans tenir compte des majuscules ni des accents ; aussi par une autre orthographe.
        self::assertSame(['Zoé'], $this->names('/personnes?name=zoe'));
        self::assertSame(['Zoé'], $this->names('/personnes?name=zozo'));
        self::assertSame(['Léa', 'Zoé'], $this->names('/personnes?role='.$soundDuty->getId()));
        self::assertSame(['Léa'], $this->names('/personnes?name=lea&role='.$soundDuty->getId()));
        self::assertSelectorTextContains('#compte-personnes', '1 personne correspond');
        self::assertSelectorExists('#filtres a[href="/personnes"]');
        self::assertSame([], $this->names('/personnes?name=%25'));
        self::assertSelectorTextContains('#compte-personnes', 'Aucune personne ne correspond');
        // Un rôle inconnu ne filtre rien.
        self::assertCount(3, $this->names('/personnes?role=999999'));
        // Le formulaire envoie toujours ses deux champs, vides compris (« Tous les rôles », nom vide).
        self::assertSame(['Zoé'], $this->names('/personnes?name=zo&role='));
        self::assertResponseIsSuccessful();
        self::assertSame(['Léa', 'Zoé'], $this->names('/personnes?name=&role='.$soundDuty->getId()));
        $this->client->submitForm('Filtrer', ['name' => 'lé', 'role' => ''], 'GET');
        self::assertResponseIsSuccessful();
        self::assertSame(['Léa'], $this->client->getCrawler()->filter('tbody th a')->each(fn ($a) => $a->text()));
        // Des valeurs bricolées n'aboutissent pas à une erreur.
        $this->names('/personnes?role=abc&page=xyz');
        self::assertResponseIsSuccessful();
    }

    public function testLaListeEstEnPages(): void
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
        // Le filtre suit d'une page à l'autre.
        $this->names('/personnes?name=anne');
        self::assertSelectorExists('.pagination a[href="/personnes?name=anne&page=2"]');
        // Une page au-delà de la dernière ramène à la dernière.
        $this->client->request('GET', '/personnes?page=9');
        self::assertResponseRedirects('/personnes?page=2');
    }
}
