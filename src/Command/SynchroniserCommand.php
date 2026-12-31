<?php

namespace App\Command;

use App\Confidentialite\Purge;
use App\Controller\TrimestreController;
use App\Google\AutorisationGoogle;
use App\Planning\Cycle\CycleTrimestre;
use App\Whatsapp\Rappels;
use App\Whatsapp\Remplacements;
use App\Planning\Synchronisation\Synchroniseur;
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
final class SynchroniserCommand extends Command
{
    public function __construct(
        private readonly \App\Repository\QuarterRepository $trimestres,
        private readonly Synchroniseur $synchroniseur,
        private readonly Purge $purge,
        private readonly AutorisationGoogle $google,
        private readonly TacheHoraire $tache,
        private readonly CycleTrimestre $cycle,
        private readonly Remplacements $remplacements,
        private readonly Rappels $rappels,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $ilYAUneSemaine = (new \DateTimeImmutable('-7 days'))->format('Y-m-d');
        $erreurs = [];
        $io->writeln($this->purge->effacer().' ancienne(s) donnée(s) effacée(s) (messages, disponibilités).');

        if (!$this->google->estConnectee()) {
            $io->writeln('Compte Google non connecté : pas de synchronisation.');
            if ($this->trimestres->count([]) > 0) {
                $erreurs[] = 'Le compte Google n’est pas connecté : les Google Sheets ne sont pas relus.';
            }
        } else {
            foreach ($this->trimestres->findAll() as $trimestre) {
                $samedis = $trimestre->getSaturdays();
                // Un trimestre terminé depuis plus d'une semaine n'est plus relu.
                if ([] !== $samedis && end($samedis) < $ilYAUneSemaine) {
                    continue;
                }
                try {
                    $io->writeln($trimestre->getLabel().' : '.TrimestreController::resume($this->synchroniseur->tirer($trimestre))->enFrancais());
                } catch (\Throwable $e) {
                    $erreurs[] = $trimestre->getLabel().' : '.$e->getMessage();
                    $io->error(end($erreurs));
                }
            }
        }
        // Les étapes du prochain trimestre (création du Sheet…), si l'automatisme est activé.
        try {
            $cycle = $this->cycle->passer();
            foreach ($cycle['faites'] as $ligne) {
                $io->writeln($ligne);
            }
            $erreurs = [...$erreurs, ...$cycle['erreurs']];
        } catch (\Throwable $e) {
            $erreurs[] = 'Cycle du trimestre : '.$e->getMessage();
        }
        // Rappels à J-14 et J-3, avec le même automatisme que les étapes du trimestre.
        if ($this->cycle->estActif()) {
            try {
                $rappels = $this->rappels->envoyerLesDus();
                if ($rappels['envoyes'] > 0) {
                    $io->writeln($rappels['envoyes'].' rappel(s) envoyé(s) par WhatsApp.');
                }
                $erreurs = [...$erreurs, ...$rappels['erreurs']];
            } catch (\Throwable $e) {
                $erreurs[] = 'Rappels : '.$e->getMessage();
            }
        }
        try {
            if (($closes = $this->remplacements->cloreLesEchues()) > 0) {
                $io->writeln($closes.' demande(s) de remplacement sans volontaire : responsables prévenus.');
            }
        } catch (\Throwable $e) {
            $erreurs[] = 'Demandes de remplacement : '.$e->getMessage();
        }
        $this->tache->noter($erreurs);

        // Une erreur de synchronisation est notée dans Paramètres sans faire
        // échouer la tâche : après 10 échecs d'affilée, OVH la désactiverait,
        // et l'effacement des vieux messages avec.
        return Command::SUCCESS;
    }
}
