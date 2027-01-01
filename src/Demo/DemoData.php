<?php

namespace App\Demo;

use App\Entity\Assignment;
use App\Entity\Department;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Role;
use App\Entity\Quarter;
use App\Planning\Status;
use App\Security\AdminUser;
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
final class DemoData
{
    public const SUPER_ADMIN = 'admin@example.com';
    public const DEPARTMENT_ADMIN = 'claire@example.org';
    public const PASSWORD = 'password';

    /** Prénom, rôles, rue, code postal, commune, latitude, longitude, canal. */
    private const PEOPLE = [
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
    private const FAMILIES = ['Morel', 'Durand', 'Lefort', 'Garnier', 'Rivière', 'Fontaine', 'Barbier', 'Chevalier', 'Masson', 'Perrin', 'Colin', 'Leclerc', 'Roussel', 'Gautier'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PasswordHasherFactoryInterface $hasher,
    ) {
    }

    public function isLoaded(): bool
    {
        return null !== $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['email' => self::SUPER_ADMIN]);
    }

    /** @return array{personnes: int, services: int} */
    public function load(bool $withAccounts): array
    {
        $roles = [];
        foreach ($this->em->getRepository(Role::class)->findAll() as $role) {
            $roles[$role->getLabel()] = $role;
        }
        $duties = [];
        foreach ($this->em->getRepository(\App\Entity\Duty::class)->findAll() as $duty) {
            $duties[$duty->getKey()] = $duty;
        }

        $sound = new \App\Entity\Department('Son et vidéo');
        $music = new \App\Entity\Department('Musique');
        $this->em->persist($sound);
        $this->em->persist($music);
        foreach (['sonorisation', 'diaporama', 'video'] as $key) {
            ($duties[$key] ?? null)?->setDepartment($sound);
        }
        ($duties['musique_brouzils'] ?? null)?->setDepartment($music);

        $fingerprint = $withAccounts ? $this->hasher->getPasswordHasher(AdminUser::class)->hash(self::PASSWORD) : null;
        $admin = new \App\Entity\Person('ALEX');
        $admin->identify('Alex', 'Bertin');
        $admin->setEmail(self::SUPER_ADMIN);
        $admin->setAdmin(true);
        $admin->setPassword($fingerprint);
        $admin->chooseChannel(\App\Entity\Person::CHANNEL_EMAIL);
        $this->em->persist($admin);

        $byName = [];
        foreach (self::PEOPLE as $i => [$name, $theirRoles, $street, $postcode, $town, $latitude, $longitude, $channel]) {
            $person = new \App\Entity\Person($name);
            $person->identify(mb_convert_case($name, \MB_CASE_TITLE), self::FAMILIES[$i]);
            $person->setRoles(array_values(array_filter(array_map(fn ($r) => $roles[$r] ?? null, $theirRoles))));
            $person->setAddress($street, $postcode, $town);
            $person->locate($latitude, $longitude);
            $mail = mb_strtolower(strtr($name, ['É' => 'E', 'È' => 'E'])).'@example.org';
            if ('whatsapp' === $channel) {
                // Numéros fictifs (plage réservée à la fiction, 06 39 98 00 00 à 06 39 98 00 99).
                $person->setPhone(sprintf('+3363998%04d', $i));
                $person->giveWhatsappConsent(true);
            } else {
                $person->setEmail($mail);
            }
            $person->chooseChannel($channel);
            if ('CLAIRE' === $name) {
                // Responsable du département Son et vidéo.
                $person->setAdmin(true);
                $person->setDepartment($sound);
                $person->setPassword($fingerprint);
            }
            $this->em->persist($person);
            $byName[$name] = $person;
        }

        $count = $this->quarter($duties, $byName);
        $this->em->flush();


        return ['personnes' => \count($byName) + 1, 'services' => $count];
    }

    /**
     * Le trimestre d'ici un mois, sans Google Sheet relié, rempli à tour de rôle.
     *
     * @param array<string, \App\Entity\Duty>    $duties
     * @param array<string, \App\Entity\Person> $people
     */
    private function quarter(array $duties, array $people): int
    {
        $today = new \DateTimeImmutable('today');
        // Le trimestre d'ici un mois : en fin de trimestre, le suivant, qui a encore tous ses samedis à venir.
        $marker = $today->modify('+1 month');
        $start = $marker->setDate((int) $marker->format('Y'), intdiv((int) $marker->format('n') - 1, 3) * 3 + 1, 1);
        $end = $start->modify('+3 months');
        $month = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        $label = sprintf('%s – %s %s', ucfirst($month[(int) $start->format('n') - 1]), $month[(int) $start->format('n') + 1], $start->format('Y'));
        $saturdays = [];
        for ($day = $start->modify('saturday this week'); $day < $end; $day = $day->modify('+7 days')) {
            if ($day >= $start) {
                $saturdays[] = $day;
            }
        }
        $quarter = new \App\Entity\Quarter($label, 'demo');
        $quarter->unlink();
        $quarter->setSaturdays(array_map(fn ($s) => $s->format('Y-m-d'), $saturdays));
        $this->em->persist($quarter);

        $count = 0;
        foreach ($duties as $duty) {
            $candidates = array_values(array_filter($people, fn (\App\Entity\Person $p) => \in_array($duty->getRole(), $p->getRoles(), true)));
            if ([] === $candidates) {
                continue;
            }
            foreach ($saturdays as $s => $saturday) {
                for ($position = 0; $position < min($duty->getPlaces(), \count($candidates)); ++$position) {
                    // Les dernières places du trimestre restent libres, pour voir ce qu'il reste à pourvoir.
                    if ($s >= \count($saturdays) - 2 && $position > 0) {
                        continue;
                    }
                    $person = $candidates[($s * $duty->getPlaces() + $position) % \count($candidates)];
                    $assignment = new \App\Entity\Assignment($quarter, \DateTimeImmutable::createFromFormat('Y-m-d', $duty->dateForSaturday($saturday->format('Y-m-d')))->setTime(0, 0), $duty, $position);
                    $status = $saturday < $today ? Status::Confirmed : [Status::Planned, Status::Confirmed, Status::Planned, Status::Refused][($s + $position) % 4];
                    $assignment->assign($person, $person->getName(), 'démo', $status);
                    $this->em->persist($assignment);
                    ++$count;
                }
            }
        }

        return $count;
    }
}
