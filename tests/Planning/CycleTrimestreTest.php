<?php

namespace App\Tests\Planning;

use App\Entity\Quarter;
use App\Planning\Cycle\QuarterCycle;
use App\Planning\Sync\Synchronizer;
use App\Planning\Quarter\QuarterPeriod;
use App\Tests\Support\BaseVide;
use App\Tests\Support\FauxSheets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class CycleTrimestreTest extends KernelTestCase
{
    use BaseVide;

    private EntityManagerInterface $em;
    private FauxSheets $sheets;
    private QuarterCycle $cycle;

    protected function setUp(): void
    {
        self::bootKernel();
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        $this->sheets = $c->get(FauxSheets::class);
        $this->sheets->outage = null;
        $this->cycle = $c->get(QuarterCycle::class);
    }

    private static function day(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date);
    }

    /** @return array<string, string> code => état */
    private function states(QuarterPeriod $period, string $day): array
    {
        return array_column($this->cycle->schedule($period, self::day($day)), 'etat', 'code');
    }

    private function quarters(): int
    {
        return $this->em->getRepository(\App\Entity\Quarter::class)->count([]);
    }

    public function testLesDatesSeComptentDepuisLePremierJourDuTrimestre(): void
    {
        $steps = $this->cycle->schedule(new QuarterPeriod(2027, 2), self::day('2026-12-27'));

        self::assertSame(['sheet', 'disponibilites', 'planning', 'sabbats'], array_column($steps, 'code'));
        self::assertSame(['2027-01-01', '2027-03-02', '2027-03-17', '2027-03-17'], array_map(fn ($e) => $e['date']->format('Y-m-d'), $steps));
        self::assertSame(['a_venir', 'a_venir', 'a_venir', 'a_venir'], array_column($steps, 'etat'));
        self::assertSame('2027-T2', QuarterPeriod::nextAfter(self::day('2027-01-01'))->code());
        self::assertSame('2027-T1', QuarterPeriod::nextAfter(self::day('2026-12-31'))->code());
    }

    public function testRienNeSeLanceSansAutomatisme(): void
    {
        self::assertFalse($this->cycle->isActive());
        self::assertSame(['faites' => [], 'erreurs' => []], $this->cycle->skip(self::day('2027-01-02')));
        self::assertSame(0, $this->quarters());
    }

    public function testCreeLeSheetUneSeuleFois(): void
    {
        $admin = new \App\Entity\Person('Ada');
        $admin->setEmail('ada@example.org');
        $admin->setAdmin(true);
        $this->em->persist($admin);
        $this->em->flush();
        $this->cycle->activate(true);

        $result = $this->cycle->skip(self::day('2027-01-02'));
        self::assertSame([], $result['erreurs']);
        self::assertStringContainsString('Google Sheet vierge « Avril – juin 2027 » créé', $result['faites'][0]);
        self::assertSame(1, $this->quarters());
        self::assertSame('faite', $this->states(new QuarterPeriod(2027, 2), '2027-01-02')['sheet']);
        // Les responsables sont prévenus, dans germ et par e-mail.
        $alert = $this->em->getRepository(\App\Entity\Alert::class)->findOneBy([]);
        self::assertStringContainsString('rangez-le dans le bon dossier du Drive', $alert->getMessage());
        self::assertStringContainsString('1 responsable(s) prévenu(s)', $result['faites'][0]);
        self::assertEmailCount(1);

        // Le passage suivant ne refait rien.
        self::assertSame(['faites' => [], 'erreurs' => []], $this->cycle->skip(self::day('2027-01-02')));
        self::assertSame(1, $this->quarters());
    }

    public function testCopieLeTrimestrePrecedentSIlEstRelie(): void
    {
        $source = new \App\Entity\Quarter('T1 2027', 'sheet-de-test-0000000000');
        $this->sheets->files[$source->getSpreadsheetId()] = FauxSheets::schedule();
        $this->em->persist($source);
        $this->em->flush();
        static::getContainer()->get(Synchronizer::class)->pull($source);
        $this->cycle->activate(true);

        $result = $this->cycle->skip(self::day('2027-01-01'));

        self::assertStringContainsString('à partir de « T1 2027 »', $result['faites'][0]);
        self::assertSame(2, $this->quarters());
    }

    public function testUnSheetDejaReliéSuffit(): void
    {
        $this->cycle->activate(true);
        $this->cycle->skip(self::day('2027-01-02'));

        // Un autre jour du même trimestre, l'état est gardé ; le lancer à la main ne recrée rien.
        self::assertStringContainsString('déjà relié', $this->cycle->launch('sheet', new QuarterPeriod(2027, 2)));
        self::assertSame(1, $this->quarters());
    }

    public function testRattrapeQuelquesJoursMaisPasPlus(): void
    {
        $this->cycle->activate(true);
        $period = new QuarterPeriod(2027, 2);

        self::assertSame('due', $this->states($period, '2027-01-08')['sheet']);
        self::assertSame('manquee', $this->states($period, '2027-01-09')['sheet']);

        self::assertSame([], $this->cycle->skip(self::day('2027-01-09'))['faites']);
        self::assertSame(0, $this->quarters());

        // À la main, c'est toujours possible.
        $this->cycle->launch('sheet', $period);
        self::assertSame(1, $this->quarters());
    }

    public function testUneErreurEstNoteeEtRelancee(): void
    {
        $this->cycle->activate(true);
        $this->sheets->outage = 'Google ne répond pas';

        $result = $this->cycle->skip(self::day('2027-01-02'));
        self::assertSame(['Avril – juin 2027, créer le google sheet du trimestre : Google ne répond pas'], $result['erreurs']);
        $step = $this->cycle->schedule(new QuarterPeriod(2027, 2), self::day('2027-01-02'))[0];
        self::assertSame('erreur', $step['etat']);
        self::assertSame('Google ne répond pas', $step['detail']);

        $this->sheets->outage = null;
        self::assertCount(1, $this->cycle->skip(self::day('2027-01-03'))['faites']);
        self::assertSame(1, $this->quarters());
    }

    public function testUneEtapePasEncoreProgrammeeNeSeLancePas(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->cycle->launch('inconnue', new QuarterPeriod(2027, 2));
    }
}
