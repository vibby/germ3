<?php

namespace App\Tests\Planning;

use App\Entity\Quarter;
use App\Planning\Cycle\QuarterCycle;
use App\Planning\Sync\Synchronizer;
use App\Planning\Quarter\QuarterPeriod;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\FakeSheets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class QuarterCycleTest extends KernelTestCase
{
    use EmptyDatabase;

    private EntityManagerInterface $em;
    private FakeSheets $sheets;
    private QuarterCycle $cycle;

    protected function setUp(): void
    {
        self::bootKernel();
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        $this->sheets = $c->get(FakeSheets::class);
        $this->sheets->outage = null;
        $this->cycle = $c->get(QuarterCycle::class);
    }

    private static function day(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date);
    }

    /** @return array<string, string> code => state */
    private function states(QuarterPeriod $period, string $day): array
    {
        return array_column($this->cycle->schedule($period, self::day($day)), 'state', 'code');
    }

    private function quarters(): int
    {
        return $this->em->getRepository(\App\Entity\Quarter::class)->count([]);
    }

    public function testDatesCountFromTheQuartersFirstDay(): void
    {
        $steps = $this->cycle->schedule(new QuarterPeriod(2027, 2), self::day('2026-12-27'));

        self::assertSame(['sheet', 'disponibilites', 'planning', 'sabbats', 'merci'], array_column($steps, 'code'));
        self::assertSame(['2027-01-01', '2027-03-02', '2027-03-17', '2027-03-17', '2027-03-29'], array_map(fn ($e) => $e['date']->format('Y-m-d'), $steps));
        self::assertSame(['upcoming', 'upcoming', 'upcoming', 'upcoming', 'upcoming'], array_column($steps, 'state'));
        self::assertSame('2027-T2', QuarterPeriod::nextAfter(self::day('2027-01-01'))->code());
        self::assertSame('2027-T1', QuarterPeriod::nextAfter(self::day('2026-12-31'))->code());
    }

    public function testNothingRunsWithoutAutomation(): void
    {
        self::assertFalse($this->cycle->isActive());
        self::assertSame(['done' => [], 'errors' => []], $this->cycle->skip(self::day('2027-01-02')));
        self::assertSame(0, $this->quarters());
    }

    public function testCreatesTheSheetOnlyOnce(): void
    {
        $admin = new \App\Entity\Person('Ada');
        $admin->setEmail('ada@example.org');
        $admin->setAdmin(true);
        $admin->setLanguage('de');
        $this->em->persist($admin);
        $this->em->flush();
        $this->cycle->activate(true);

        $result = $this->cycle->skip(self::day('2027-01-02'));
        self::assertSame([], $result['errors']);
        self::assertStringContainsString('Google Sheet vierge « Avril – juin 2027 » créé', $result['done'][0]);
        self::assertSame(1, $this->quarters());
        self::assertSame('done', $this->states(new QuarterPeriod(2027, 2), '2027-01-02')['sheet']);
        // The coordinators are notified, in germ and by e-mail.
        $alert = $this->em->getRepository(\App\Entity\Alert::class)->findOneBy([]);
        self::assertStringContainsString('rangez-le dans le bon dossier du Drive', $alert->getMessage());
        self::assertStringContainsString('1 responsable(s) prévenu(s)', $result['done'][0]);
        self::assertEmailCount(1);
        // Each coordinator reads it in their language: the alert on the page, the e-mail in theirs.
        $alerts = static::getContainer()->get(\App\Planning\Alerts::class);
        self::assertStringStartsWith('germ created the Google Sheet “Avril – juin 2027”: put it in the right Drive folder', $alerts->of($alert, 'en'));
        $email = self::getMailerMessage();
        self::assertInstanceOf(\Symfony\Component\Mime\Email::class, $email);
        self::assertSame('germ: Der Dienstplan avril – juin 2027 ist erstellt', $email->getSubject());
        self::assertStringStartsWith('Hallo Ada,', (string) $email->getTextBody());

        // On the Quarters page, the summary reads in the page's language.
        static::getContainer()->get('translator')->setLocale('en');
        $sheet = array_values(array_filter($this->cycle->schedule(new QuarterPeriod(2027, 2), self::day('2027-01-02')), fn (array $s) => 'sheet' === $s['code']))[0];
        self::assertSame('Blank Google Sheet “Avril – juin 2027” created. 1 coordinator(s) told by e-mail.', $sheet['detail']);
        static::getContainer()->get('translator')->setLocale('fr');

        // The next run does nothing again.
        self::assertSame(['done' => [], 'errors' => []], $this->cycle->skip(self::day('2027-01-02')));
        self::assertSame(1, $this->quarters());
    }

    public function testCopiesThePreviousQuarterIfLinked(): void
    {
        $source = new \App\Entity\Quarter('T1 2027', 'sheet-de-test-0000000000');
        $this->sheets->files[$source->getSpreadsheetId()] = FakeSheets::schedule();
        $this->em->persist($source);
        $this->em->flush();
        static::getContainer()->get(Synchronizer::class)->pull($source);
        $this->cycle->activate(true);

        $result = $this->cycle->skip(self::day('2027-01-01'));

        self::assertStringContainsString('à partir de « T1 2027 »', $result['done'][0]);
        self::assertSame(2, $this->quarters());
    }

    public function testUnSheetDejaReliéSuffit(): void
    {
        $this->cycle->activate(true);
        $this->cycle->skip(self::day('2027-01-02'));

        // Another day of the same quarter, the state is kept; running it by hand recreates nothing.
        self::assertStringContainsString('déjà relié', $this->cycle->launch('sheet', new QuarterPeriod(2027, 2)));
        self::assertSame(1, $this->quarters());
    }

    public function testCatchesUpAFewDaysButNoMore(): void
    {
        $this->cycle->activate(true);
        $period = new QuarterPeriod(2027, 2);

        self::assertSame('due', $this->states($period, '2027-01-08')['sheet']);
        self::assertSame('missed', $this->states($period, '2027-01-09')['sheet']);

        self::assertSame([], $this->cycle->skip(self::day('2027-01-09'))['done']);
        self::assertSame(0, $this->quarters());

        // By hand, it is always possible.
        $this->cycle->launch('sheet', $period);
        self::assertSame(1, $this->quarters());
    }

    public function testAnErrorIsNotedAndRetried(): void
    {
        $this->cycle->activate(true);
        $this->sheets->outage = 'Google ne répond pas';

        $result = $this->cycle->skip(self::day('2027-01-02'));
        self::assertSame(['Avril – juin 2027, créer le google sheet du trimestre : Google ne répond pas'], $result['errors']);
        $step = $this->cycle->schedule(new QuarterPeriod(2027, 2), self::day('2027-01-02'))[0];
        self::assertSame('error', $step['state']);
        self::assertSame('Google ne répond pas', $step['detail']);

        $this->sheets->outage = null;
        self::assertCount(1, $this->cycle->skip(self::day('2027-01-03'))['done']);
        self::assertSame(1, $this->quarters());
    }

    public function testAStepNotYetProgrammedDoesNotRun(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->cycle->launch('inconnue', new QuarterPeriod(2027, 2));
    }
}
