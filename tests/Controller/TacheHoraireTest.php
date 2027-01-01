<?php

namespace App\Tests\Controller;

use App\Entity\GoogleAccount;
use App\Entity\Quarter;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

final class TacheHoraireTest extends WebTestCase
{
    use BaseVide;
    use Connexion;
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
        $command = new CommandTester((new Application(static::$kernel))->find('germ:synchroniser'));
        self::assertSame(0, $command->execute([]));
    }

    public function testLeScriptDeLaTacheSortSansErreur(): void
    {
        // OVH désactive la tâche après 10 sorties en erreur d'affilée.
        $process = new Process(['php', 'bin/cron.php'], \dirname(__DIR__, 2), ['APP_ENV' => 'test']);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString('donnée(s) effacée(s)', $process->getOutput());
    }

    public function testParametresSansPassage(): void
    {
        $this->client->request('GET', '/parametres');

        self::assertSelectorTextContains('[aria-labelledby="tache"]', 'Jamais lancée');
    }

    public function testPassageSansErreur(): void
    {
        $this->launch();
        $this->client->request('GET', '/parametres');

        self::assertSelectorTextContains('[aria-labelledby="tache"]', 'sans erreur');
    }

    public function testUneErreurEstNoteeSansFaireEchouerLaTache(): void
    {
        $this->em->persist(new \App\Entity\GoogleAccount('jeton'));
        $this->em->persist(new \App\Entity\Quarter('Janvier – mars 2027', 'sheet-introuvable'));
        $this->em->flush();

        $this->launch();
        $this->client->request('GET', '/parametres');

        self::assertSelectorTextContains('[aria-labelledby="tache"] ul', 'Janvier – mars 2027 :');
    }

    public function testGoogleNonConnecteEstSignale(): void
    {
        $this->em->persist(new \App\Entity\Quarter('Janvier – mars 2027', 'sheet'));
        $this->em->flush();

        $this->launch();
        $this->client->request('GET', '/parametres');

        self::assertSelectorTextContains('[aria-labelledby="tache"] ul', 'compte Google n’est pas connecté');
    }

    public function testTacheArreteeDepuisTroisHeures(): void
    {
        self::mockTime('2027-01-02 10:00');
        $this->launch();
        self::mockTime('2027-01-02 14:00');
        $this->client->request('GET', '/parametres');

        self::assertSelectorTextContains('[aria-labelledby="tache"] .g-help', 'peut-être désactivée');
    }
}
