<?php

namespace App\Tests\Controller;

use App\Demo\DemoData;
use App\Entity\Assignment;
use App\Entity\Alert;
use App\Entity\SyncedCell;
use App\Entity\ReplacementRequest;
use App\Entity\ApiToken;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
use App\Tests\Support\BaseVide;
use App\Tests\Support\FauxSheets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** L'API v1 en écriture : jeton avec le droit d'écriture, mêmes règles que les pages. */
final class ApiEcritureTest extends WebTestCase
{
    use BaseVide;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    private function demo(): void
    {
        static::getContainer()->get(DemoData::class)->load(false);
        foreach ([DemoData::SUPER_ADMIN, DemoData::DEPARTMENT_ADMIN] as $email) {
            $this->personne(['email' => $email])->setPassword('empreinte-de-test');
        }
        $this->em->flush();
    }

    private function personne(array $critere): \App\Entity\Person
    {
        return $this->em->getRepository(\App\Entity\Person::class)->findOneBy($critere);
    }

    /** Un jeton en base directement : la page qui les crée est testée dans ApiTest. */
    private function jeton(string $email, bool $ecriture = true): string
    {
        $jeton = \App\Entity\ApiToken::PREFIX.bin2hex(random_bytes(16));
        $this->em->persist(new \App\Entity\ApiToken($this->personne(['email' => $email]), 'test', $jeton, new \DateTimeImmutable(), new \DateTimeImmutable('+1 day'), $ecriture));
        $this->em->flush();

        return $jeton;
    }

    private function envoyer(string $methode, string $adresse, string $jeton, ?array $corps = null): array
    {
        $this->client->request($methode, '/api/v1'.$adresse, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$jeton, 'CONTENT_TYPE' => 'application/json'], content: null === $corps ? null : json_encode($corps));

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function code(): int
    {
        return $this->client->getResponse()->getStatusCode();
    }

    /** Une place libre d'un poste, dans le trimestre de démo : [date, poste]. */
    private function placeLibre(): array
    {
        $trimestre = $this->em->getRepository(\App\Entity\Quarter::class)->findOneBy([]);
        foreach ($this->em->getRepository(\App\Entity\Duty::class)->findAll() as $poste) {
            foreach ($trimestre->getSaturdays() as $samedi) {
                $date = (new \DateTimeImmutable($samedi))->modify(sprintf('+%d days', $poste->getEvent()->getDayOffset()))->format('Y-m-d');
                if (\count($this->em->getRepository(\App\Entity\Assignment::class)->findBy(['date' => new \DateTimeImmutable($date), 'duty' => $poste])) < $poste->getPlaces()) {
                    return [$date, $poste];
                }
            }
        }
        self::fail('Aucune place libre dans la démo.');
    }

    public function testUnJetonEnLectureSeuleNEcritPas(): void
    {
        $this->demo();
        $jeton = $this->jeton(DemoData::SUPER_ADMIN, false);
        $place = $this->em->getRepository(\App\Entity\Assignment::class)->findOneBy([]);
        $reponse = $this->envoyer('PUT', '/schedule/assignments/'.$place->getId().'/status', $jeton, ['status' => 'confirmed']);
        self::assertSame(403, $this->code());
        self::assertStringContainsString('read only', $reponse['error']['message']);
        $this->envoyer('PATCH', '/people/'.$place->getPerson()?->getId(), $jeton, ['first_name' => 'X']);
        self::assertContains($this->code(), [403, 405]);
        // Une méthode inconnue sur une adresse en lecture.
        $this->envoyer('DELETE', '/duties', $jeton);
        self::assertSame(405, $this->code());
    }

    public function testPlacerUnePersonneSurUnePlaceLibre(): void
    {
        $this->demo();
        $jeton = $this->jeton(DemoData::SUPER_ADMIN);
        [$date, $poste] = $this->placeLibre();
        $sans = $this->personne(['name' => 'SACHA']); // aucun rôle
        $reponse = $this->envoyer('POST', '/schedule/assignments', $jeton, ['date' => $date, 'duty_id' => $poste->getId(), 'person_id' => $sans->getId()]);
        self::assertSame(422, $this->code());
        self::assertArrayHasKey('person_id', $reponse['error']['fields']);

        $qui = null;
        foreach ($this->em->getRepository(\App\Entity\Person::class)->findAll() as $p) {
            if ($p->canHold($poste) && null === $this->em->getRepository(\App\Entity\Assignment::class)->findOneBy(['date' => new \DateTimeImmutable($date), 'duty' => $poste, 'person' => $p])) {
                $qui = $p;
            }
        }
        $reponse = $this->envoyer('POST', '/schedule/assignments', $jeton, ['date' => $date, 'duty_id' => $poste->getId(), 'person_id' => $qui->getId()]);
        self::assertSame(201, $this->code(), json_encode($reponse));
        self::assertSame([$date, $poste->getId(), $qui->getId(), 'planned'], [$reponse['data']['date'], $reponse['data']['duty_id'], $reponse['data']['person']['id'], $reponse['data']['status']]);
        // Une deuxième fois : déjà placée.
        $this->envoyer('POST', '/schedule/assignments', $jeton, ['date' => $date, 'duty_id' => $poste->getId(), 'person_id' => $qui->getId()]);
        self::assertSame(409, $this->code());

        // Mauvais jour, mauvaise saisie.
        $lendemain = (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
        $this->envoyer('POST', '/schedule/assignments', $jeton, ['date' => $lendemain, 'duty_id' => $poste->getId(), 'person_id' => $qui->getId()]);
        self::assertSame(422, $this->code());
        $this->envoyer('POST', '/schedule/assignments', $jeton, ['date' => '9 janvier', 'duty_id' => '3']);
        self::assertSame(422, $this->code());
        $this->client->request('POST', '/api/v1/schedule/assignments', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$jeton], content: '{pas du json');
        self::assertSame(400, $this->code());
    }

    public function testConfirmerDesisterEtDemanderUnRemplacant(): void
    {
        $this->demo();
        $jeton = $this->jeton(DemoData::SUPER_ADMIN);
        $aujourdhui = new \DateTimeImmutable('today');
        $place = null;
        foreach ($this->em->getRepository(\App\Entity\Assignment::class)->findBy([], ['date' => 'ASC']) as $a) {
            if (null !== $a->getPerson() && Status::Planned === $a->getStatus() && $a->getDate() >= $aujourdhui) {
                $place = $a;
                break;
            }
        }
        $id = $place->getId();
        self::assertSame('confirmed', $this->envoyer('PUT', "/schedule/assignments/$id/status", $jeton, ['status' => 'confirmed'])['data']['status']);
        $this->envoyer('PUT', "/schedule/assignments/$id/status", $jeton, ['status' => 'peut-être']);
        self::assertSame(422, $this->code());

        // Un désistement : comme la réponse de la personne, une alerte et une demande de remplacement.
        self::assertSame('refused', $this->envoyer('PUT', "/schedule/assignments/$id/status", $jeton, ['status' => 'refused'])['data']['status']);
        $this->em->clear();
        self::assertSame(1, $this->em->getRepository(\App\Entity\Alert::class)->count([]));
        // Le désistement a déjà demandé un remplaçant (ou personne n'était joignable) : pas de deuxième demande.
        $enCours = $this->em->getRepository(\App\Entity\ReplacementRequest::class)->count(['state' => \App\Entity\ReplacementRequest::OPEN]);
        $reponse = $this->envoyer('POST', "/schedule/assignments/$id/replacement", $jeton);
        self::assertSame(409, $this->code());
        self::assertStringContainsString($enCours > 0 ? 'already under way' : 'No request sent', $reponse['error']['message']);
        self::assertSame($enCours, $this->em->getRepository(\App\Entity\ReplacementRequest::class)->count(['state' => \App\Entity\ReplacementRequest::OPEN]));
        self::assertSame('planned', $this->envoyer('PUT', "/schedule/assignments/$id/status", $jeton, ['status' => 'planned'])['data']['status']);
    }

    public function testUnResponsableDeDepartementNEcritQueSesPostes(): void
    {
        $this->demo();
        $evenement = $this->em->getRepository(\App\Entity\Event::class)->findOneBy([]);
        $accueil = new \App\Entity\Duty($evenement, 'accueil', 'Accueil', 'ACCUEIL');
        $this->em->persist($accueil);
        $trimestre = $this->em->getRepository(\App\Entity\Quarter::class)->findOneBy([]);
        $hors = new \App\Entity\Assignment($trimestre, new \DateTimeImmutable($trimestre->getSaturdays()[0]), $accueil, 0);
        $hors->assign($this->personne(['name' => 'SACHA']), 'SACHA', \App\Entity\Assignment::BY_AGENT);
        $this->em->persist($hors);
        $this->em->flush();
        $jeton = $this->jeton(DemoData::DEPARTMENT_ADMIN);

        $this->envoyer('PUT', '/schedule/assignments/'.$hors->getId().'/status', $jeton, ['status' => 'confirmed']);
        self::assertSame(403, $this->code());
        $this->envoyer('POST', '/schedule/assignments', $jeton, ['date' => $trimestre->getSaturdays()[0], 'duty_id' => $accueil->getId(), 'person_id' => $this->personne(['name' => 'SACHA'])->getId()]);
        self::assertSame(403, $this->code());
        $this->envoyer('PATCH', '/people/'.$this->personne(['name' => 'SACHA'])->getId(), $jeton, ['first_name' => 'Sasha']);
        self::assertSame(403, $this->code());
    }

    public function testModifierUneFiche(): void
    {
        $this->demo();
        $jeton = $this->jeton(DemoData::SUPER_ADMIN);
        $sacha = $this->personne(['name' => 'SACHA']);
        $id = $sacha->getId();
        $son = $this->em->getRepository(\App\Entity\Role::class)->findOneBy(['label' => 'Sonorisation']);
        $brouzils = $this->em->getRepository(\App\Entity\Venue::class)->findOneBy(['name' => 'Les Brouzils']);
        self::assertNotNull($sacha->getWhatsappConsentAt());

        $reponse = $this->envoyer('PATCH', "/people/$id", $jeton, ['last_name' => 'roussel', 'phone' => '06 39 98 00 77', 'roles' => [$son->getId()], 'venue_id' => $brouzils->getId(), 'address' => ['street' => '', 'postcode' => '', 'town' => '']]);
        self::assertSame(200, $this->code(), json_encode($reponse));
        $donnees = $reponse['data'];
        self::assertSame(['SACHA', 'Sacha Roussel', '+33639980077', ['Sonorisation'], 'Les Brouzils'], [$donnees['name'], $donnees['full_name'], $donnees['contact']['phone'], array_column($donnees['roles'], 'label'), $donnees['venue']['name']]);
        $this->em->clear();
        self::assertNull($this->em->find(\App\Entity\Person::class, $id)->getWhatsappConsentAt(), 'un nouveau numéro demande un nouvel accord');

        // Le prénom change : le nom du planning suit, l'ancien reste reconnu.
        $donnees = $this->envoyer('PATCH', "/people/$id", $jeton, ['first_name' => 'Sasha', 'whatsapp_consent' => true])['data'];
        self::assertSame(['SASHA', ['SACHA']], [$donnees['name'], $donnees['aliases']]);

        $reponse = $this->envoyer('PATCH', "/people/$id", $jeton, ['first_name' => '', 'email' => 'claire@example.org', 'phone' => '12', 'channel' => 'pigeon', 'roles' => [999999], 'admin' => true]);
        self::assertSame(422, $this->code());
        self::assertSame(['admin'], array_keys($reponse['error']['fields']), 'un champ non modifiable est refusé d’abord');
        $reponse = $this->envoyer('PATCH', "/people/$id", $jeton, ['first_name' => '', 'email' => 'claire@example.org', 'phone' => '12', 'channel' => 'pigeon', 'roles' => [999999]]);
        self::assertEqualsCanonicalizing(['first_name', 'email', 'phone', 'channel', 'roles'], array_keys($reponse['error']['fields']));
        $this->em->clear();
        self::assertSame('Sasha', $this->em->find(\App\Entity\Person::class, $id)->getEnteredFirstName(), 'rien n’est enregistré');
        self::assertSame(404, $this->envoyer('PATCH', '/people/999999', $jeton, ['first_name' => 'X'])['error']['code']);
    }

    public function testLeGoogleSheetEstEcritEtUneModificationDuSheetGagne(): void
    {
        $sheets = static::getContainer()->get(FauxSheets::class);
        $sheets->fichiers['sheet-api-0000000000'] = FauxSheets::planning();
        $trimestre = new \App\Entity\Quarter('T1', 'sheet-api-0000000000');
        $this->em->persist($trimestre);
        $this->connaitreLesBenevoles($this->em);
        $admin = new \App\Entity\Person('ALEX');
        $admin->identify('Alex', 'Bertin');
        $admin->setAdmin(true);
        $admin->setEmail('alex@example.org');
        $admin->setPassword('empreinte-de-test');
        $this->em->persist($admin);
        $this->em->flush();
        static::getContainer()->get(Synchronizer::class)->pull($trimestre);
        $jeton = $this->jeton('alex@example.org');

        $place = null;
        foreach ($this->em->getRepository(\App\Entity\Assignment::class)->findBy(['quarter' => $trimestre], ['date' => 'ASC', 'id' => 'ASC']) as $a) {
            if (null !== $a->getPerson()) {
                $place = $a;
                break;
            }
        }
        $remplacant = $this->personne(['name' => 'ARTHUR']);
        $remplacant->setRoles([...$remplacant->getRoles(), $place->getDuty()->getRole()]);
        $this->em->flush();
        $sheets->ecritures = [];

        $reponse = $this->envoyer('PUT', '/schedule/assignments/'.$place->getId().'/person', $jeton, ['person_id' => $remplacant->getId(), 'status' => 'confirmed']);
        self::assertSame(200, $this->code(), json_encode($reponse));
        self::assertSame(['ARTHUR', 'confirmed'], [$reponse['data']['person']['name'], $reponse['data']['status']]);
        self::assertNotEmpty($sheets->ecritures, 'le Google Sheet est écrit');
        self::assertStringContainsString('ARTHUR', json_encode($sheets->ecritures));

        // Quelqu'un a modifié la case dans le Sheet entre-temps : rien n'est écrit.
        $this->em->createQuery('UPDATE '.\App\Entity\SyncedCell::class.' c SET c.value = :autre')->setParameter('autre', 'modifié à la main')->execute();
        $sheets->ecritures = [];
        $this->em->clear();
        $hugo = $this->personne(['name' => 'HUGO']);
        $hugo->setRoles([...$hugo->getRoles(), $this->em->find(\App\Entity\Assignment::class, $place->getId())->getDuty()->getRole()]);
        $this->em->flush();
        $reponse = $this->envoyer('PUT', '/schedule/assignments/'.$place->getId().'/person', $jeton, ['person_id' => $hugo->getId()]);
        self::assertSame(409, $this->code(), json_encode($reponse));
        self::assertSame([], $sheets->ecritures);
    }
}
