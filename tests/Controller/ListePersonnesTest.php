<?php

namespace App\Tests\Controller;

use App\Controller\PersonneController;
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
        $this->client = self::connecter(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
    }

    /** @return list<string> les noms de la page affichée */
    private function noms(string $adresse): array
    {
        return $this->client->request('GET', $adresse)->filter('tbody th a')->each(fn ($a) => $a->text());
    }

    private function role(string $libelle): Role
    {
        return $this->em->getRepository(Role::class)->findOneBy(['label' => $libelle]);
    }

    public function testFiltrerParNomEtParRole(): void
    {
        $sono = $this->role('Sonorisation');
        $zoe = new \App\Entity\Person('ZOÉ');
        $zoe->setAlias(['ZOZO']);
        $zoe->setRoles([$sono]);
        $this->em->persist($zoe);
        $this->em->persist(new \App\Entity\Person('NOAH'));
        $lea = new \App\Entity\Person('LÉA');
        $lea->setRoles([$sono]);
        $this->em->persist($lea);
        $this->em->flush();

        self::assertSame(['Léa', 'Noah', 'Zoé'], $this->noms('/personnes'));
        self::assertSelectorTextContains('#compte-personnes', '3 personnes');
        // Sans tenir compte des majuscules ni des accents ; aussi par une autre orthographe.
        self::assertSame(['Zoé'], $this->noms('/personnes?nom=zoe'));
        self::assertSame(['Zoé'], $this->noms('/personnes?nom=zozo'));
        self::assertSame(['Léa', 'Zoé'], $this->noms('/personnes?role='.$sono->getId()));
        self::assertSame(['Léa'], $this->noms('/personnes?nom=lea&role='.$sono->getId()));
        self::assertSelectorTextContains('#compte-personnes', '1 personne correspond');
        self::assertSelectorExists('#filtres a[href="/personnes"]');
        self::assertSame([], $this->noms('/personnes?nom=%25'));
        self::assertSelectorTextContains('#compte-personnes', 'Aucune personne ne correspond');
        // Un rôle inconnu ne filtre rien.
        self::assertCount(3, $this->noms('/personnes?role=999999'));
        // Le formulaire envoie toujours ses deux champs, vides compris (« Tous les rôles », nom vide).
        self::assertSame(['Zoé'], $this->noms('/personnes?nom=zo&role='));
        self::assertResponseIsSuccessful();
        self::assertSame(['Léa', 'Zoé'], $this->noms('/personnes?nom=&role='.$sono->getId()));
        $this->client->submitForm('Filtrer', ['nom' => 'lé', 'role' => ''], 'GET');
        self::assertResponseIsSuccessful();
        self::assertSame(['Léa'], $this->client->getCrawler()->filter('tbody th a')->each(fn ($a) => $a->text()));
        // Des valeurs bricolées n'aboutissent pas à une erreur.
        $this->noms('/personnes?role=abc&page=xyz');
        self::assertResponseIsSuccessful();
    }

    public function testLaListeEstEnPages(): void
    {
        $nombre = PersonneController::PAR_PAGE + 3;
        for ($i = 1; $i <= $nombre; ++$i) {
            $this->em->persist(new \App\Entity\Person(sprintf('ANNE%02d', $i)));
        }
        $this->em->flush();

        self::assertCount(PersonneController::PAR_PAGE, $this->noms('/personnes'));
        self::assertSelectorTextContains('#compte-personnes', 'page 1 sur 2');
        self::assertSelectorExists('.pagination a[rel="next"][href="/personnes?page=2"]');
        self::assertCount(3, $this->noms('/personnes?page=2'));
        self::assertSelectorExists('.pagination [aria-current="page"]');
        // Le filtre suit d'une page à l'autre.
        $this->noms('/personnes?nom=anne');
        self::assertSelectorExists('.pagination a[href="/personnes?nom=anne&page=2"]');
        // Une page au-delà de la dernière ramène à la dernière.
        $this->client->request('GET', '/personnes?page=9');
        self::assertResponseRedirects('/personnes?page=2');
    }
}
