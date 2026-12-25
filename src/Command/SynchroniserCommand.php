<?php

namespace App\Command;

use App\Confidentialite\Purge;
use App\Controller\TrimestreController;
use App\Planning\Synchronisation\Synchroniseur;
use App\Repository\TrimestreRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Relit les Google Sheets des trimestres en cours et efface les vieux messages. Lancée chaque heure par la
 * tâche planifiée d'OVH (bin/cron.php).
 */
#[AsCommand(name: 'germ:synchroniser', description: 'Relit les Google Sheets des trimestres en cours')]
final class SynchroniserCommand extends Command
{
    public function __construct(
        private readonly TrimestreRepository $trimestres,
        private readonly Synchroniseur $synchroniseur,
        private readonly Purge $purge,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $ilYAUneSemaine = (new \DateTimeImmutable('-7 days'))->format('Y-m-d');
        $erreurs = 0;
        $io->writeln($this->purge->effacer().' ancien(s) message(s) effacé(s).');

        foreach ($this->trimestres->findAll() as $trimestre) {
            $samedis = $trimestre->getSamedis();
            // Un trimestre terminé depuis plus d'une semaine n'est plus relu.
            if ([] !== $samedis && end($samedis) < $ilYAUneSemaine) {
                continue;
            }
            try {
                $io->writeln($trimestre->getLibelle().' : '.TrimestreController::resume($this->synchroniseur->tirer($trimestre)));
            } catch (\Throwable $e) {
                ++$erreurs;
                $io->error($trimestre->getLibelle().' : '.$e->getMessage());
            }
        }

        return 0 === $erreurs ? Command::SUCCESS : Command::FAILURE;
    }
}
