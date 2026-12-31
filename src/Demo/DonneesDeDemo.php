<?php

namespace App\Demo;

use App\Entity\Assignment;
use App\Entity\Department;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Role;
use App\Entity\Quarter;
use App\Planning\Statut;
use App\Security\Responsable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/**
 * Les données de démonstration : des personnes aux prénoms inventés, avec
 * rôles, adresses à Nantes et coordonnées, deux départements, et le trimestre
 * d'ici un mois, rempli, sans Google Sheet relié. Aucune donnée réelle.
 * Chargées par la commande germ:demo (dev) et par « Réinitialiser les
 * données de test » (Outils de développement).
 *
 * Avec les comptes (en dev seulement) : le super admin admin@example.com et
 * la responsable claire@example.org, mot de passe « password ». Ailleurs, ces
 * deux fiches existent sans mot de passe : un mot de passe connu de tous ne
 * doit pas ouvrir un site public.
 */
final class DonneesDeDemo
{
    public const SUPER_ADMIN = 'admin@example.com';
    public const RESPONSABLE = 'claire@example.org';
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

    /** Noms de famille inventés, dans l'ordre de PERSONNES. */
    private const FAMILLES = ['Morel', 'Durand', 'Lefort', 'Garnier', 'Rivière', 'Fontaine', 'Barbier', 'Chevalier', 'Masson', 'Perrin', 'Colin', 'Leclerc', 'Roussel', 'Gautier'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PasswordHasherFactoryInterface $hachage,
    ) {
    }

    public function sontChargees(): bool
    {
        return null !== $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['email' => self::SUPER_ADMIN]);
    }

    /** @return array{personnes: int, services: int} */
    public function charger(bool $avecComptes): array
    {
        $roles = [];
        foreach ($this->em->getRepository(Role::class)->findAll() as $role) {
            $roles[$role->getLabel()] = $role;
        }
        $postes = [];
        foreach ($this->em->getRepository(\App\Entity\Duty::class)->findAll() as $poste) {
            $postes[$poste->getKey()] = $poste;
        }

        $son = new \App\Entity\Department('Son et vidéo');
        $musique = new \App\Entity\Department('Musique');
        $this->em->persist($son);
        $this->em->persist($musique);
        foreach (['sonorisation', 'diaporama', 'video'] as $cle) {
            ($postes[$cle] ?? null)?->setDepartment($son);
        }
        ($postes['musique_brouzils'] ?? null)?->setDepartment($musique);

        $empreinte = $avecComptes ? $this->hachage->getPasswordHasher(Responsable::class)->hash(self::MOT_DE_PASSE) : null;
        $admin = new \App\Entity\Person('ALEX');
        $admin->identify('Alex', 'Bertin');
        $admin->setEmail(self::SUPER_ADMIN);
        $admin->setAdmin(true);
        $admin->setPassword($empreinte);
        $admin->chooseChannel(\App\Entity\Person::CHANNEL_EMAIL);
        $this->em->persist($admin);

        $parNom = [];
        foreach (self::PERSONNES as $i => [$nom, $sesRoles, $rue, $codePostal, $commune, $latitude, $longitude, $canal]) {
            $personne = new \App\Entity\Person($nom);
            $personne->identify(mb_convert_case($nom, \MB_CASE_TITLE), self::FAMILLES[$i]);
            $personne->setRoles(array_values(array_filter(array_map(fn ($r) => $roles[$r] ?? null, $sesRoles))));
            $personne->setAddress($rue, $codePostal, $commune);
            $personne->locate($latitude, $longitude);
            $courriel = mb_strtolower(strtr($nom, ['É' => 'E', 'È' => 'E'])).'@example.org';
            if ('whatsapp' === $canal) {
                // Numéros fictifs (plage réservée à la fiction, 06 39 98 00 00 à 06 39 98 00 99).
                $personne->setPhone(sprintf('+3363998%04d', $i));
                $personne->giveWhatsappConsent(true);
            } else {
                $personne->setEmail($courriel);
            }
            $personne->chooseChannel($canal);
            if ('CLAIRE' === $nom) {
                // Responsable du département Son et vidéo.
                $personne->setAdmin(true);
                $personne->setDepartment($son);
                $personne->setPassword($empreinte);
            }
            $this->em->persist($personne);
            $parNom[$nom] = $personne;
        }

        $nombre = $this->trimestre($postes, $parNom);
        $this->em->flush();


        return ['personnes' => \count($parNom) + 1, 'services' => $nombre];
    }

    /**
     * Le trimestre d'ici un mois, sans Google Sheet relié, rempli à tour de rôle.
     *
     * @param array<string, \App\Entity\Duty>    $postes
     * @param array<string, \App\Entity\Person> $personnes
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
        $trimestre = new \App\Entity\Quarter($libelle, 'demo');
        $trimestre->unlink();
        $trimestre->setSaturdays(array_map(fn ($s) => $s->format('Y-m-d'), $samedis));
        $this->em->persist($trimestre);

        $nombre = 0;
        foreach ($postes as $poste) {
            $candidats = array_values(array_filter($personnes, fn (\App\Entity\Person $p) => \in_array($poste->getRole(), $p->getRoles(), true)));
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
                    $affectation = new \App\Entity\Assignment($trimestre, \DateTimeImmutable::createFromFormat('Y-m-d', $poste->dateForSaturday($samedi->format('Y-m-d')))->setTime(0, 0), $poste, $position);
                    $statut = $samedi < $aujourdhui ? Statut::Confirme : [Statut::Planifie, Statut::Confirme, Statut::Planifie, Statut::Refuse][($s + $position) % 4];
                    $affectation->assign($personne, $personne->getName(), 'démo', $statut);
                    $this->em->persist($affectation);
                    ++$nombre;
                }
            }
        }

        return $nombre;
    }
}
