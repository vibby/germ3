<?php

namespace App\Tests\Planning;

use App\Entity\Quarter;
use App\Planning\Cycle\CycleTrimestre;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Tests\Support\BaseVide;
use App\Tests\Support\FauxSheets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class CycleTrimestreTest extends KernelTestCase
{
    use BaseVide;

    private EntityManagerInterface $em;
    private FauxSheets $sheets;
    private CycleTrimestre $cycle;

    protected function setUp(): void
    {
        self::bootKernel();
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        $this->sheets = $c->get(FauxSheets::class);
        $this->sheets->panne = null;
        $this->cycle = $c->get(CycleTrimestre::class);
    }

    private static function jour(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date);
    }

    /** @return array<string, string> code => état */
    private function etats(PeriodeTrimestre $periode, string $jour): array
    {
        return array_column($this->cycle->calendrier($periode, self::jour($jour)), 'etat', 'code');
    }

    private function trimestres(): int
    {
        return $this->em->getRepository(\App\Entity\Quarter::class)->count([]);
    }

    public function testLesDatesSeComptentDepuisLePremierJourDuTrimestre(): void
    {
        $etapes = $this->cycle->calendrier(new PeriodeTrimestre(2027, 2), self::jour('2026-12-27'));

        self::assertSame(['sheet', 'disponibilites', 'planning', 'sabbats'], array_column($etapes, 'code'));
        self::assertSame(['2027-01-01', '2027-03-02', '2027-03-17', '2027-03-17'], array_map(fn ($e) => $e['date']->format('Y-m-d'), $etapes));
        self::assertSame(['a_venir', 'a_venir', 'a_venir', 'a_venir'], array_column($etapes, 'etat'));
        self::assertSame('2027-T2', PeriodeTrimestre::prochainApres(self::jour('2027-01-01'))->code());
        self::assertSame('2027-T1', PeriodeTrimestre::prochainApres(self::jour('2026-12-31'))->code());
    }

    public function testRienNeSeLanceSansAutomatisme(): void
    {
        self::assertFalse($this->cycle->estActif());
        self::assertSame(['faites' => [], 'erreurs' => []], $this->cycle->passer(self::jour('2027-01-02')));
        self::assertSame(0, $this->trimestres());
    }

    public function testCreeLeSheetUneSeuleFois(): void
    {
        $admin = new \App\Entity\Person('Ada');
        $admin->setEmail('ada@example.org');
        $admin->setAdmin(true);
        $this->em->persist($admin);
        $this->em->flush();
        $this->cycle->activer(true);

        $resultat = $this->cycle->passer(self::jour('2027-01-02'));
        self::assertSame([], $resultat['erreurs']);
        self::assertStringContainsString('Google Sheet vierge « Avril – juin 2027 » créé', $resultat['faites'][0]);
        self::assertSame(1, $this->trimestres());
        self::assertSame('faite', $this->etats(new PeriodeTrimestre(2027, 2), '2027-01-02')['sheet']);
        // Les responsables sont prévenus, dans germ et par e-mail.
        $alerte = $this->em->getRepository(\App\Entity\Alert::class)->findOneBy([]);
        self::assertStringContainsString('rangez-le dans le bon dossier du Drive', $alerte->getMessage());
        self::assertStringContainsString('1 responsable(s) prévenu(s)', $resultat['faites'][0]);
        self::assertEmailCount(1);

        // Le passage suivant ne refait rien.
        self::assertSame(['faites' => [], 'erreurs' => []], $this->cycle->passer(self::jour('2027-01-02')));
        self::assertSame(1, $this->trimestres());
    }

    public function testCopieLeTrimestrePrecedentSIlEstRelie(): void
    {
        $source = new \App\Entity\Quarter('T1 2027', 'sheet-de-test-0000000000');
        $this->sheets->fichiers[$source->getSpreadsheetId()] = FauxSheets::planning();
        $this->em->persist($source);
        $this->em->flush();
        static::getContainer()->get(Synchroniseur::class)->tirer($source);
        $this->cycle->activer(true);

        $resultat = $this->cycle->passer(self::jour('2027-01-01'));

        self::assertStringContainsString('à partir de « T1 2027 »', $resultat['faites'][0]);
        self::assertSame(2, $this->trimestres());
    }

    public function testUnSheetDejaReliéSuffit(): void
    {
        $this->cycle->activer(true);
        $this->cycle->passer(self::jour('2027-01-02'));

        // Un autre jour du même trimestre, l'état est gardé ; le lancer à la main ne recrée rien.
        self::assertStringContainsString('déjà relié', $this->cycle->lancer('sheet', new PeriodeTrimestre(2027, 2)));
        self::assertSame(1, $this->trimestres());
    }

    public function testRattrapeQuelquesJoursMaisPasPlus(): void
    {
        $this->cycle->activer(true);
        $periode = new PeriodeTrimestre(2027, 2);

        self::assertSame('due', $this->etats($periode, '2027-01-08')['sheet']);
        self::assertSame('manquee', $this->etats($periode, '2027-01-09')['sheet']);

        self::assertSame([], $this->cycle->passer(self::jour('2027-01-09'))['faites']);
        self::assertSame(0, $this->trimestres());

        // À la main, c'est toujours possible.
        $this->cycle->lancer('sheet', $periode);
        self::assertSame(1, $this->trimestres());
    }

    public function testUneErreurEstNoteeEtRelancee(): void
    {
        $this->cycle->activer(true);
        $this->sheets->panne = 'Google ne répond pas';

        $resultat = $this->cycle->passer(self::jour('2027-01-02'));
        self::assertSame(['Avril – juin 2027, créer le google sheet du trimestre : Google ne répond pas'], $resultat['erreurs']);
        $etape = $this->cycle->calendrier(new PeriodeTrimestre(2027, 2), self::jour('2027-01-02'))[0];
        self::assertSame('erreur', $etape['etat']);
        self::assertSame('Google ne répond pas', $etape['detail']);

        $this->sheets->panne = null;
        self::assertCount(1, $this->cycle->passer(self::jour('2027-01-03'))['faites']);
        self::assertSame(1, $this->trimestres());
    }

    public function testUneEtapePasEncoreProgrammeeNeSeLancePas(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->cycle->lancer('inconnue', new PeriodeTrimestre(2027, 2));
    }
}
