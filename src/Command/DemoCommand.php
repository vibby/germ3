<?php

namespace App\Command;

use App\Demo\DonneesDeDemo;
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
 * Charge les données de démonstration (App\Demo\DonneesDeDemo), avec les deux
 * comptes au mot de passe « password ». N'existe qu'en dev : la commande n'est
 * pas déclarée en production.
 */
#[When(env: 'dev')]
#[AsCommand(name: 'germ:demo', description: 'Charge les données de démonstration (développement seulement)')]
final class DemoCommand extends Command
{
    public function __construct(private readonly DonneesDeDemo $demo, private readonly EntityManagerInterface $em)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('si-vide', null, InputOption::VALUE_NONE, 'Ne rien faire si la base a déjà des personnes (démarrage du conteneur)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if ($input->getOption('si-vide') && $this->em->getRepository(\App\Entity\Person::class)->count([]) > 0) {
            return Command::SUCCESS;
        }
        if ($this->demo->sontChargees()) {
            $io->note('Les données de démonstration sont déjà chargées.');

            return Command::SUCCESS;
        }
        $charge = $this->demo->charger(true);
        $io->success(sprintf('%d personnes, 2 départements et un trimestre de %d services chargés.', $charge['personnes'], $charge['services']));
        $io->table(['Compte', 'Identifiant', 'Password'], [
            ['Super admin', DonneesDeDemo::SUPER_ADMIN, DonneesDeDemo::MOT_DE_PASSE],
            ['Responsable « Son et vidéo »', DonneesDeDemo::RESPONSABLE, DonneesDeDemo::MOT_DE_PASSE],
        ]);

        return Command::SUCCESS;
    }
}
