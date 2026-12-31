<?php

namespace App\Tests\Controller;

use App\Demo\DonneesDeDemo;
use App\Entity\Affectation;
use App\Entity\Alerte;
use App\Entity\CelluleSynchronisee;
use App\Entity\DemandeRemplacement;
use App\Entity\JetonApi;
use App\Entity\Personne;
use App\Entity\Poste;
use App\Entity\Trimestre;
use App\Planning\Statut;
use App\Planning\Synchronisation\Synchroniseur;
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
        static::getContainer()->get(DonneesDeDemo::class)->charger(false);
        foreach ([DonneesDeDemo::SUPER_ADMIN, DonneesDeDemo::RESPONSABLE] as $email) {
            $this->personne(['email' => $email])->definirMotDePasse('empreinte-de-test');
        }
        $this->em->flush();
    }

    private function personne(array $critere): Personne
    {
        return $this->em->getRepository(Personne::class)->findOneBy($critere);
    }

    /** Un jeton en base directement : la page qui les crée est testée dans ApiTest. */
    private function jeton(string $email, bool $ecriture = true): string
    {
        $jeton = JetonApi::PREFIXE.bin2hex(random_bytes(16));
        $this->em->persist(new JetonApi($this->personne(['email' => $email]), 'test', $jeton, new \DateTimeImmutable(), new \DateTimeImmutable('+1 day'), $ecriture));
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
        $trimestre = $this->em->getRepository(Trimestre::class)->findOneBy([]);
        foreach ($this->em->getRepository(Poste::class)->findAll() as $poste) {
            foreach ($trimestre->getSamedis() as $samedi) {
                $date = (new \DateTimeImmutable($samedi))->modify(sprintf('+%d days', $poste->getEvenement()->getDecalage()))->format('Y-m-d');
                if (\count($this->em->getRepository(Affectation::class)->findBy(['date' => new \DateTimeImmutable($date), 'poste' => $poste])) < $poste->getPlaces()) {
                    return [$date, $poste];
                }
            }
        }
        self::fail('Aucune place libre dans la démo.');
    }

    public function testUnJetonEnLectureSeuleNEcritPas(): void
    {
        $this->demo();
        $jeton = $this->jeton(DonneesDeDemo::SUPER_ADMIN, false);
        $place = $this->em->getRepository(Affectation::class)->findOneBy([]);
        $reponse = $this->envoyer('PUT', '/planning/affectations/'.$place->getId().'/statut', $jeton, ['statut' => 'confirme']);
        self::assertSame(403, $this->code());
        self::assertStringContainsString('lecture seule', $reponse['erreur']['message']);
        $this->envoyer('PATCH', '/personnes/'.$place->getPersonne()?->getId(), $jeton, ['prenom' => 'X']);
        self::assertContains($this->code(), [403, 405]);
        // Une méthode inconnue sur une adresse en lecture.
        $this->envoyer('DELETE', '/postes', $jeton);
        self::assertSame(405, $this->code());
    }

    public function testPlacerUnePersonneSurUnePlaceLibre(): void
    {
        $this->demo();
        $jeton = $this->jeton(DonneesDeDemo::SUPER_ADMIN);
        [$date, $poste] = $this->placeLibre();
        $sans = $this->personne(['nom' => 'SACHA']); // aucun rôle
        $reponse = $this->envoyer('POST', '/planning/places', $jeton, ['date' => $date, 'poste_id' => $poste->getId(), 'personne_id' => $sans->getId()]);
        self::assertSame(422, $this->code());
        self::assertArrayHasKey('personne_id', $reponse['erreur']['champs']);

        $qui = null;
        foreach ($this->em->getRepository(Personne::class)->findAll() as $p) {
            if ($p->peutTenir($poste) && null === $this->em->getRepository(Affectation::class)->findOneBy(['date' => new \DateTimeImmutable($date), 'poste' => $poste, 'personne' => $p])) {
                $qui = $p;
            }
        }
        $reponse = $this->envoyer('POST', '/planning/places', $jeton, ['date' => $date, 'poste_id' => $poste->getId(), 'personne_id' => $qui->getId()]);
        self::assertSame(201, $this->code(), json_encode($reponse));
        self::assertSame([$date, $poste->getId(), $qui->getId(), 'planifie'], [$reponse['donnees']['date'], $reponse['donnees']['poste_id'], $reponse['donnees']['personne']['id'], $reponse['donnees']['statut']]);
        // Une deuxième fois : déjà placée.
        $this->envoyer('POST', '/planning/places', $jeton, ['date' => $date, 'poste_id' => $poste->getId(), 'personne_id' => $qui->getId()]);
        self::assertSame(409, $this->code());

        // Mauvais jour, mauvaise saisie.
        $lendemain = (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
        $this->envoyer('POST', '/planning/places', $jeton, ['date' => $lendemain, 'poste_id' => $poste->getId(), 'personne_id' => $qui->getId()]);
        self::assertSame(422, $this->code());
        $this->envoyer('POST', '/planning/places', $jeton, ['date' => '9 janvier', 'poste_id' => '3']);
        self::assertSame(422, $this->code());
        $this->client->request('POST', '/api/v1/planning/places', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$jeton], content: '{pas du json');
        self::assertSame(400, $this->code());
    }

    public function testConfirmerDesisterEtDemanderUnRemplacant(): void
    {
        $this->demo();
        $jeton = $this->jeton(DonneesDeDemo::SUPER_ADMIN);
        $aujourdhui = new \DateTimeImmutable('today');
        $place = null;
        foreach ($this->em->getRepository(Affectation::class)->findBy([], ['date' => 'ASC']) as $a) {
            if (null !== $a->getPersonne() && Statut::Planifie === $a->getStatut() && $a->getDate() >= $aujourdhui) {
                $place = $a;
                break;
            }
        }
        $id = $place->getId();
        self::assertSame('confirme', $this->envoyer('PUT', "/planning/affectations/$id/statut", $jeton, ['statut' => 'confirme'])['donnees']['statut']);
        $this->envoyer('PUT', "/planning/affectations/$id/statut", $jeton, ['statut' => 'peut-être']);
        self::assertSame(422, $this->code());

        // Un désistement : comme la réponse de la personne, une alerte et une demande de remplacement.
        self::assertSame('refuse', $this->envoyer('PUT', "/planning/affectations/$id/statut", $jeton, ['statut' => 'refuse'])['donnees']['statut']);
        $this->em->clear();
        self::assertSame(1, $this->em->getRepository(Alerte::class)->count([]));
        // Le désistement a déjà demandé un remplaçant (ou personne n'était joignable) : pas de deuxième demande.
        $enCours = $this->em->getRepository(DemandeRemplacement::class)->count(['etat' => DemandeRemplacement::EN_COURS]);
        $reponse = $this->envoyer('POST', "/planning/affectations/$id/remplacement", $jeton);
        self::assertSame(409, $this->code());
        self::assertStringContainsString($enCours > 0 ? 'déjà en cours' : 'Aucune demande envoyée', $reponse['erreur']['message']);
        self::assertSame($enCours, $this->em->getRepository(DemandeRemplacement::class)->count(['etat' => DemandeRemplacement::EN_COURS]));
        self::assertSame('planifie', $this->envoyer('PUT', "/planning/affectations/$id/statut", $jeton, ['statut' => 'planifie'])['donnees']['statut']);
    }

    public function testUnResponsableDeDepartementNEcritQueSesPostes(): void
    {
        $this->demo();
        $evenement = $this->em->getRepository(\App\Entity\Evenement::class)->findOneBy([]);
        $accueil = new Poste($evenement, 'accueil', 'Accueil', 'ACCUEIL');
        $this->em->persist($accueil);
        $trimestre = $this->em->getRepository(Trimestre::class)->findOneBy([]);
        $hors = new Affectation($trimestre, new \DateTimeImmutable($trimestre->getSamedis()[0]), $accueil, 0);
        $hors->placer($this->personne(['nom' => 'SACHA']), 'SACHA', Affectation::PAR_AGENT);
        $this->em->persist($hors);
        $this->em->flush();
        $jeton = $this->jeton(DonneesDeDemo::RESPONSABLE);

        $this->envoyer('PUT', '/planning/affectations/'.$hors->getId().'/statut', $jeton, ['statut' => 'confirme']);
        self::assertSame(403, $this->code());
        $this->envoyer('POST', '/planning/places', $jeton, ['date' => $trimestre->getSamedis()[0], 'poste_id' => $accueil->getId(), 'personne_id' => $this->personne(['nom' => 'SACHA'])->getId()]);
        self::assertSame(403, $this->code());
        $this->envoyer('PATCH', '/personnes/'.$this->personne(['nom' => 'SACHA'])->getId(), $jeton, ['prenom' => 'Sasha']);
        self::assertSame(403, $this->code());
    }

    public function testModifierUneFiche(): void
    {
        $this->demo();
        $jeton = $this->jeton(DonneesDeDemo::SUPER_ADMIN);
        $sacha = $this->personne(['nom' => 'SACHA']);
        $id = $sacha->getId();
        $son = $this->em->getRepository(\App\Entity\Role::class)->findOneBy(['libelle' => 'Sonorisation']);
        $brouzils = $this->em->getRepository(\App\Entity\Lieu::class)->findOneBy(['nom' => 'Les Brouzils']);
        self::assertNotNull($sacha->getAccordWhatsappLe());

        $reponse = $this->envoyer('PATCH', "/personnes/$id", $jeton, ['nom_de_famille' => 'roussel', 'telephone' => '06 39 98 00 77', 'roles' => [$son->getId()], 'lieu_id' => $brouzils->getId(), 'adresse' => ['rue' => '', 'code_postal' => '', 'commune' => '']]);
        self::assertSame(200, $this->code(), json_encode($reponse));
        $donnees = $reponse['donnees'];
        self::assertSame(['SACHA', 'Sacha Roussel', '+33639980077', ['Sonorisation'], 'Les Brouzils'], [$donnees['nom'], $donnees['nom_complet'], $donnees['contact']['telephone'], array_column($donnees['roles'], 'libelle'), $donnees['lieu']['nom']]);
        $this->em->clear();
        self::assertNull($this->em->find(Personne::class, $id)->getAccordWhatsappLe(), 'un nouveau numéro demande un nouvel accord');

        // Le prénom change : le nom du planning suit, l'ancien reste reconnu.
        $donnees = $this->envoyer('PATCH', "/personnes/$id", $jeton, ['prenom' => 'Sasha', 'accord_whatsapp' => true])['donnees'];
        self::assertSame(['SASHA', ['SACHA']], [$donnees['nom'], $donnees['autres_orthographes']]);

        $reponse = $this->envoyer('PATCH', "/personnes/$id", $jeton, ['prenom' => '', 'email' => 'claire@example.org', 'telephone' => '12', 'canal' => 'pigeon', 'roles' => [999999], 'admin' => true]);
        self::assertSame(422, $this->code());
        self::assertSame(['admin'], array_keys($reponse['erreur']['champs']), 'un champ non modifiable est refusé d’abord');
        $reponse = $this->envoyer('PATCH', "/personnes/$id", $jeton, ['prenom' => '', 'email' => 'claire@example.org', 'telephone' => '12', 'canal' => 'pigeon', 'roles' => [999999]]);
        self::assertEqualsCanonicalizing(['prenom', 'email', 'telephone', 'canal', 'roles'], array_keys($reponse['erreur']['champs']));
        $this->em->clear();
        self::assertSame('Sasha', $this->em->find(Personne::class, $id)->getPrenomSaisi(), 'rien n’est enregistré');
        self::assertSame(404, $this->envoyer('PATCH', '/personnes/999999', $jeton, ['prenom' => 'X'])['erreur']['code']);
    }

    public function testLeGoogleSheetEstEcritEtUneModificationDuSheetGagne(): void
    {
        $sheets = static::getContainer()->get(FauxSheets::class);
        $sheets->fichiers['sheet-api-0000000000'] = FauxSheets::planning();
        $trimestre = new Trimestre('T1', 'sheet-api-0000000000');
        $this->em->persist($trimestre);
        $this->connaitreLesBenevoles($this->em);
        $admin = new Personne('ALEX');
        $admin->identifier('Alex', 'Bertin');
        $admin->setAdmin(true);
        $admin->setEmail('alex@example.org');
        $admin->definirMotDePasse('empreinte-de-test');
        $this->em->persist($admin);
        $this->em->flush();
        static::getContainer()->get(Synchroniseur::class)->tirer($trimestre);
        $jeton = $this->jeton('alex@example.org');

        $place = null;
        foreach ($this->em->getRepository(Affectation::class)->findBy(['trimestre' => $trimestre], ['date' => 'ASC', 'id' => 'ASC']) as $a) {
            if (null !== $a->getPersonne()) {
                $place = $a;
                break;
            }
        }
        $remplacant = $this->personne(['nom' => 'ARTHUR']);
        $remplacant->setRoles([...$remplacant->getRoles(), $place->getPoste()->getRole()]);
        $this->em->flush();
        $sheets->ecritures = [];

        $reponse = $this->envoyer('PUT', '/planning/affectations/'.$place->getId().'/personne', $jeton, ['personne_id' => $remplacant->getId(), 'statut' => 'confirme']);
        self::assertSame(200, $this->code(), json_encode($reponse));
        self::assertSame(['ARTHUR', 'confirme'], [$reponse['donnees']['personne']['nom'], $reponse['donnees']['statut']]);
        self::assertNotEmpty($sheets->ecritures, 'le Google Sheet est écrit');
        self::assertStringContainsString('ARTHUR', json_encode($sheets->ecritures));

        // Quelqu'un a modifié la case dans le Sheet entre-temps : rien n'est écrit.
        $this->em->createQuery('UPDATE '.CelluleSynchronisee::class.' c SET c.valeur = :autre')->setParameter('autre', 'modifié à la main')->execute();
        $sheets->ecritures = [];
        $this->em->clear();
        $hugo = $this->personne(['nom' => 'HUGO']);
        $hugo->setRoles([...$hugo->getRoles(), $this->em->find(Affectation::class, $place->getId())->getPoste()->getRole()]);
        $this->em->flush();
        $reponse = $this->envoyer('PUT', '/planning/affectations/'.$place->getId().'/personne', $jeton, ['personne_id' => $hugo->getId()]);
        self::assertSame(409, $this->code(), json_encode($reponse));
        self::assertSame([], $sheets->ecritures);
    }
}
