<?php

namespace App\Command;

use App\Demo\DemoData;
use App\Entity\Person;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Loads the demo data (App\Demo\DemoData), with the two accounts whose
 * password is "password". Exists only in dev: the command is not declared in
 * production.
 */
#[When(env: 'dev')]
#[AsCommand(name: 'germ:demo', description: 'Loads the demo data (development only)')]
final class DemoCommand extends Command
{
    public function __construct(private readonly DemoData $demo, private readonly EntityManagerInterface $em)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('if-empty', null, InputOption::VALUE_NONE, 'Do nothing if the database already has people (container start)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if ($input->getOption('if-empty') && $this->em->getRepository(\App\Entity\Person::class)->count([]) > 0) {
            return Command::SUCCESS;
        }
        if ($this->demo->isLoaded()) {
            $io->note('The demo data is already loaded.');

            return Command::SUCCESS;
        }
        $load = $this->demo->load(true);
        $io->success(sprintf('%d people, 2 departments and a quarter of %d services loaded.', $load['people'], $load['services']));
        $io->table(['Compte', 'Identifiant', 'Password'], [
            ['Super admin', DemoData::SUPER_ADMIN, DemoData::PASSWORD],
            ['Responsable « Son et vidéo »', DemoData::DEPARTMENT_ADMIN, DemoData::PASSWORD],
        ]);

        return Command::SUCCESS;
    }
}
