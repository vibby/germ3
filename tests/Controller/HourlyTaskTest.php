<?php

namespace App\Tests\Controller;

use App\Entity\GoogleAccount;
use App\Entity\Quarter;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\Given;
use App\Tests\Support\Login;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

final class HourlyTaskTest extends WebTestCase
{
    use EmptyDatabase;
    use Login;
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = self::connect(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
    }

    private function launch(): void
    {
        $command = new CommandTester((new Application(Given::found(static::$kernel)))->find('germ:synchroniser'));
        self::assertSame(0, $command->execute([]));
    }

    public function testTheTaskScriptExitsWithoutError(): void
    {
        // OVH disables the task after 10 error exits in a row.
        $process = new Process(['php', 'bin/cron.php'], \dirname(__DIR__, 2), ['APP_ENV' => 'test']);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString('old record(s) erased', $process->getOutput());
    }

    public function testSettingsWithoutARun(): void
    {
        $this->client->request('GET', '/fr/parametres');

        self::assertSelectorTextContains('[aria-labelledby="task"]', 'Jamais lancée');
    }

    public function testRunWithoutError(): void
    {
        $this->launch();
        $this->client->request('GET', '/fr/parametres');

        self::assertSelectorTextContains('[aria-labelledby="task"]', 'sans erreur');
    }

    public function testAnErrorIsNotedWithoutFailingTheTask(): void
    {
        $this->em->persist(new GoogleAccount('jeton'));
        $this->em->persist(new Quarter('Janvier – mars 2027', 'sheet-introuvable'));
        $this->em->flush();

        $this->launch();
        $this->client->request('GET', '/fr/parametres');

        self::assertSelectorTextContains('[aria-labelledby="task"] ul', 'Janvier – mars 2027 :');
    }

    public function testGoogleNotConnectedIsFlagged(): void
    {
        $this->em->persist(new Quarter('Janvier – mars 2027', 'sheet'));
        $this->em->flush();

        $this->launch();
        $this->client->request('GET', '/fr/parametres');

        self::assertSelectorTextContains('[aria-labelledby="task"] ul', 'compte Google n’est pas connecté');
    }

    public function testTaskStoppedForThreeHours(): void
    {
        self::mockTime('2027-01-02 10:00');
        $this->launch();
        self::mockTime('2027-01-02 14:00');
        $this->client->request('GET', '/fr/parametres');

        self::assertSelectorTextContains('[aria-labelledby="task"] .g-help', 'peut-être désactivée');
    }
}
