<?php

namespace App\Command;

use App\Entity\Affectation;
use App\Entity\Departement;
use App\Entity\Personne;
use App\Entity\Poste;
use App\Entity\Role;
use App\Entity\Trimestre;
use App\Planning\Statut;
use App\Security\Responsable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/**
 * Données de démonstration pour le développement : des personnes aux prénoms
 * inventés, avec rôles, adresses à Nantes et coordonnées, deux départements,
 * un super admin admin@example.com et une responsable de département
 * claire@example.org (mot de passe « password » pour les deux), et le
 * trimestre d'ici un mois, rempli, sans Google Sheet relié. N'existe qu'en dev : la commande n'est pas
 * déclarée en production. Aucune donnée réelle.
 */
#[When(env: 'dev')]
#[AsCommand(name: 'germ:demo', description: 'Charge les données de démonstration (développement seulement)')]
final class DemoCommand extends Command
{
    public const SUPER_ADMIN = 'admin@example.com';
    public const MOT_DE_PASSE = 'password';

    /** Prénom, rôles, rue, code postal, commune, latitude, longitude, canal. */
    private const PERSONNES = [
        ['CLAIRE', ['Sonorisation', 'Vidéo'], '2 place Royale', '44000', 'Nantes', 47.2149, -1.5592, 'email'],
        ['LÉA', ['Diaporama', 'Vidéo'], '1 place du Commerce', '44000', 'Nantes', 47.2131, -1.5604, 'whatsapp'],
        ['NOAH', ['Sonorisation'], '10 rue de Strasbourg', '44000', 'Nantes', 47.2178, -1.5526, 'whatsapp'],
        ['ZOÉ', ['Diaporama'], '4 place Graslin', '44000', 'Nantes', 47.2128, -1.5627, 'email'],
        ['HUGO', ['Sonorisation', 'Diaporama'], '20 boulevard Victor Hugo', '44200', 'Nantes', 47.2039, -1.5531, 'email'],
        ['INÈS', ['Musique'], '3 rue de la Chapelle', '44470', 'Carquefou', 47.2975, -1.4917, 'email'],
        ['JULES', ['Prise de parole'], '12 rue de la Paix', '44800', 'Saint-Herblain', 47.2123, -1.6488, 'whatsapp'],
        ['LOUISE', ['Prise de parole', 'Musique'], '5 place des Enfants Nantais', '44100', 'Nantes', 47.2052, -1.5918, 'email'],
        ['MARIUS', ['Vidéo'], '8 allée Duguay-Trouin', '44000', 'Nantes', 47.2125, -1.5554, 'whatsapp'],
        ['NINA', ['Programme de l’après-midi'], '15 rue Paul Bellamy', '44000', 'Nantes', 47.2229, -1.5568, 'email'],
        ['OSCAR', ['Sonorisation'], '7 route de Clisson', '44200', 'Nantes', 47.1982, -1.5302, 'whatsapp'],
        ['ROSE', ['Diaporama', 'Programme de l’après-midi'], '2 rue Jean Jaurès', '44400', 'Rezé', 47.1918, -1.5697, 'email'],
        ['SACHA', [], '30 boulevard des Poilus', '44300', 'Nantes', 47.2330, -1.5310, 'whatsapp'],
        ['TIMÉO', ['Musique'], null, null, null, null, null, 'email'],
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PasswordHasherFactoryInterface $hachage,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('si-vide', null, InputOption::VALUE_NONE, 'Ne rien faire si la base a déjà des personnes (démarrage du conteneur)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $personnes = $this->em->getRepository(Personne::class);
        if ($input->getOption('si-vide') && $personnes->count([]) > 0) {
            return Command::SUCCESS;
        }
        if (null !== $personnes->findOneBy(['email' => self::SUPER_ADMIN])) {
            $io->note('Les données de démonstration sont déjà chargées.');

            return Command::SUCCESS;
        }
        $roles = [];
        foreach ($this->em->getRepository(Role::class)->findAll() as $role) {
            $roles[$role->getLibelle()] = $role;
        }
        $postes = [];
        foreach ($this->em->getRepository(Poste::class)->findAll() as $poste) {
            $postes[$poste->getCle()] = $poste;
        }

        $son = new Departement('Son et vidéo');
        $musique = new Departement('Musique');
        $this->em->persist($son);
        $this->em->persist($musique);
        foreach (['sonorisation', 'diaporama', 'video'] as $cle) {
            $postes[$cle]?->setDepartement($son);
        }
        $postes['musique_brouzils']?->setDepartement($musique);

        $empreinte = $this->hachage->getPasswordHasher(Responsable::class)->hash(self::MOT_DE_PASSE);
        $admin = new Personne('ALEX');
        $admin->setEmail(self::SUPER_ADMIN);
        $admin->setAdmin(true);
        $admin->definirMotDePasse($empreinte);
        $admin->choisirCanal(Personne::CANAL_EMAIL);
        $this->em->persist($admin);

        $parNom = [];
        foreach (self::PERSONNES as $i => [$nom, $sesRoles, $rue, $codePostal, $commune, $latitude, $longitude, $canal]) {
            $personne = new Personne($nom);
            $personne->setRoles(array_values(array_filter(array_map(fn ($r) => $roles[$r] ?? null, $sesRoles))));
            $personne->domicilier($rue, $codePostal, $commune);
            $personne->placer($latitude, $longitude);
            $courriel = mb_strtolower(strtr($nom, ['É' => 'E', 'È' => 'E'])).'@example.org';
            if ('whatsapp' === $canal) {
                // Numéros fictifs (plage réservée à la fiction, 06 39 98 00 00 à 06 39 98 00 99).
                $personne->setTelephone(sprintf('+3363998%04d', $i));
                $personne->donnerAccordWhatsapp(true);
            } else {
                $personne->setEmail($courriel);
            }
            $personne->choisirCanal($canal);
            if ('CLAIRE' === $nom) {
                // Responsable du département Son et vidéo.
                $personne->setAdmin(true);
                $personne->setDepartement($son);
                $personne->definirMotDePasse($empreinte);
            }
            $this->em->persist($personne);
            $parNom[$nom] = $personne;
        }

        $nombre = $this->trimestre($postes, $parNom);
        $this->em->flush();

        $io->success(sprintf('%d personnes, 2 départements et un trimestre de %d services chargés.', \count($parNom) + 1, $nombre));
        $io->table(['Compte', 'Identifiant', 'Mot de passe'], [
            ['Super admin', self::SUPER_ADMIN, self::MOT_DE_PASSE],
            ['Responsable « Son et vidéo »', 'claire@example.org', self::MOT_DE_PASSE],
        ]);

        return Command::SUCCESS;
    }

    /**
     * Le trimestre d'ici un mois, sans Google Sheet relié, rempli à tour de rôle.
     *
     * @param array<string, Poste>    $postes
     * @param array<string, Personne> $personnes
     */
    private function trimestre(array $postes, array $personnes): int
    {
        $aujourdhui = new \DateTimeImmutable('today');
        // Le trimestre d'ici un mois : en fin de trimestre, le suivant, qui a encore tous ses samedis à venir.
        $repere = $aujourdhui->modify('+1 month');
        $debut = $repere->setDate((int) $repere->format('Y'), intdiv((int) $repere->format('n') - 1, 3) * 3 + 1, 1);
        $fin = $debut->modify('+3 months');
        $mois = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        $libelle = sprintf('%s – %s %s', ucfirst($mois[(int) $debut->format('n') - 1]), $mois[(int) $debut->format('n') + 1], $debut->format('Y'));
        $samedis = [];
        for ($jour = $debut->modify('saturday this week'); $jour < $fin; $jour = $jour->modify('+7 days')) {
            if ($jour >= $debut) {
                $samedis[] = $jour;
            }
        }
        $trimestre = new Trimestre($libelle, 'demo');
        $trimestre->delier();
        $trimestre->setSamedis(array_map(fn ($s) => $s->format('Y-m-d'), $samedis));
        $this->em->persist($trimestre);

        $nombre = 0;
        foreach ($postes as $poste) {
            $candidats = array_values(array_filter($personnes, fn (Personne $p) => \in_array($poste->getRole(), $p->getRoles(), true)));
            if ([] === $candidats) {
                continue;
            }
            foreach ($samedis as $s => $samedi) {
                for ($position = 0; $position < min($poste->getPlaces(), \count($candidats)); ++$position) {
                    // Les dernières places du trimestre restent libres, pour voir ce qu'il reste à pourvoir.
                    if ($s >= \count($samedis) - 2 && $position > 0) {
                        continue;
                    }
                    $personne = $candidats[($s * $poste->getPlaces() + $position) % \count($candidats)];
                    $affectation = new Affectation($trimestre, \DateTimeImmutable::createFromFormat('Y-m-d', $poste->dateDuSamedi($samedi->format('Y-m-d')))->setTime(0, 0), $poste, $position);
                    $statut = $samedi < $aujourdhui ? Statut::Confirme : [Statut::Planifie, Statut::Confirme, Statut::Planifie, Statut::Refuse][($s + $position) % 4];
                    $affectation->placer($personne, $personne->getNom(), 'démo', $statut);
                    $this->em->persist($affectation);
                    ++$nombre;
                }
            }
        }

        return $nombre;
    }
}
