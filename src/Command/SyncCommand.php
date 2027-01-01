<?php

namespace App\Command;

use App\Privacy\Purge;
use App\Controller\QuarterController;
use App\Google\GoogleAuthorization;
use App\Planning\Cycle\QuarterCycle;
use App\Whatsapp\Reminders;
use App\Whatsapp\Replacements;
use App\Planning\Sync\Synchronizer;
use App\Repository\QuarterRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Relit les Google Sheets des trimestres en cours et efface les vieux messages. Lancée chaque heure par la
 * tâche planifiée d'OVH (bin/cron.php).
 */
#[AsCommand(name: 'germ:synchroniser', description: 'Relit les Google Sheets des trimestres en cours et lance les étapes du prochain trimestre')]
final class SyncCommand extends Command
{
    public function __construct(
        private readonly \App\Repository\QuarterRepository $quarters,
        private readonly Synchronizer $synchronizer,
        private readonly Purge $purge,
        private readonly GoogleAuthorization $google,
        private readonly HourlyTask $task,
        private readonly QuarterCycle $cycle,
        private readonly Replacements $replacements,
        private readonly Reminders $reminders,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $aWeekAgo = (new \DateTimeImmutable('-7 days'))->format('Y-m-d');
        $errors = [];
        $io->writeln($this->purge->delete().' ancienne(s) donnée(s) effacée(s) (messages, disponibilités).');

        if (!$this->google->isConnected()) {
            $io->writeln('Compte Google non connecté : pas de synchronisation.');
            if ($this->quarters->count([]) > 0) {
                $errors[] = 'Le compte Google n’est pas connecté : les Google Sheets ne sont pas relus.';
            }
        } else {
            foreach ($this->quarters->findAll() as $quarter) {
                $saturdays = $quarter->getSaturdays();
                // Un trimestre terminé depuis plus d'une semaine n'est plus relu.
                if ([] !== $saturdays && end($saturdays) < $aWeekAgo) {
                    continue;
                }
                try {
                    $io->writeln($quarter->getLabel().' : '.QuarterController::summary($this->synchronizer->pull($quarter))->inFrench());
                } catch (\Throwable $e) {
                    $errors[] = $quarter->getLabel().' : '.$e->getMessage();
                    $io->error(end($errors));
                }
            }
        }
        // Les étapes du prochain trimestre (création du Sheet…), si l'automatisme est activé.
        try {
            $cycle = $this->cycle->skip();
            foreach ($cycle['faites'] as $row) {
                $io->writeln($row);
            }
            $errors = [...$errors, ...$cycle['erreurs']];
        } catch (\Throwable $e) {
            $errors[] = 'Cycle du trimestre : '.$e->getMessage();
        }
        // Rappels à J-14 et J-3, avec le même automatisme que les étapes du trimestre.
        if ($this->cycle->isActive()) {
            try {
                $reminders = $this->reminders->sendDue();
                if ($reminders['envoyes'] > 0) {
                    $io->writeln($reminders['envoyes'].' rappel(s) envoyé(s) par WhatsApp.');
                }
                $errors = [...$errors, ...$reminders['erreurs']];
            } catch (\Throwable $e) {
                $errors[] = 'Rappels : '.$e->getMessage();
            }
        }
        try {
            if (($closes = $this->replacements->closeExpired()) > 0) {
                $io->writeln($closes.' demande(s) de remplacement sans volontaire : responsables prévenus.');
            }
        } catch (\Throwable $e) {
            $errors[] = 'Demandes de remplacement : '.$e->getMessage();
        }
        $this->task->record($errors);

        // Une erreur de synchronisation est notée dans Paramètres sans faire
        // échouer la tâche : après 10 échecs d'affilée, OVH la désactiverait,
        // et l'effacement des vieux messages avec.
        return Command::SUCCESS;
    }
}
