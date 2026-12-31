<?php

namespace App\Messagerie;

use App\Entity\SignupRequest;
use App\Entity\Person;
use App\Langue\Refus;
use App\Planning\Grille\Texte;
use App\Repository\PersonRepository;
use App\Whatsapp\EnvoiRefuse;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

use function Symfony\Component\Translation\t;

/**
 * Inscription libre : la personne donne son nom et son e-mail, un admin
 * valide, puis elle reçoit l'invitation à choisir ses messages (Inscriptions).
 */
final class DemandesInscription
{
    /** Une demande que personne n'a traitée est effacée au bout de ce délai. */
    public const DUREE = '-90 days';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly \App\Repository\PersonRepository $personnes,
        private readonly Inscriptions $inscriptions,
        private readonly ClockInterface $horloge,
        private readonly \App\Personnes\NomDuPlanning $nomDuPlanning,
    ) {
    }

    /** Pourquoi la saisie n'est pas acceptable, ou null. Ne dit jamais si l'adresse est connue. */
    public function refus(string $prenom, string $nomDeFamille, string $email): ?string
    {
        return match (true) {
            '' === Texte::nom($prenom) => 'Enter your first name.',
            '' === Texte::nom($nomDeFamille) => 'Enter your last name.',
            mb_strlen($prenom) > 100 || mb_strlen($nomDeFamille) > 100 => 'Your first name and last name cannot exceed 100 characters each.',
            mb_strlen($email) > 180 || false === filter_var($email, \FILTER_VALIDATE_EMAIL) => 'This e-mail address is not valid.',
            default => null,
        };
    }

    /** Enregistre la demande ; une adresse déjà connue, ou déjà en attente, n'en crée pas une deuxième. */
    public function demander(string $prenom, string $nomDeFamille, string $email, ?string $langue = null): void
    {
        $email = mb_strtolower(trim($email));
        if (null !== $this->personnes->findOneBy(['email' => $email]) || null !== $this->depot()->findOneBy(['email' => $email])) {
            return;
        }
        $propre = static fn (string $t) => trim((string) preg_replace('/\s+/u', ' ', $t));
        $this->em->persist(new \App\Entity\SignupRequest($propre($prenom), $propre($nomDeFamille), $email, $this->horloge->now(), $langue));
        $this->em->flush();
    }

    /** @return list<\App\Entity\SignupRequest> les plus anciennes d'abord */
    public function enAttente(): array
    {
        return $this->depot()->findBy([], ['createdAt' => 'ASC', 'id' => 'ASC']);
    }

    /** La fiche qui a sans doute ce nom, pour la proposer à l'admin. */
    public function ficheProbable(\App\Entity\SignupRequest $demande): ?\App\Entity\Person
    {
        $prenom = $demande->getFirstName();
        $famille = (string) $demande->getLastName();
        // Le nom du planning est souvent le prénom, ou le prénom et l'initiale.
        $noms = null === $prenom ? [$demande->getName()] : [$demande->getName(), $prenom.' '.mb_substr($famille, 0, 1).'.', $prenom];
        foreach ($noms as $nom) {
            foreach ($this->personnes->findAll() as $personne) {
                if ($personne->answersTo($nom)) {
                    return $personne;
                }
            }
        }

        return $this->personnes->laPlusProche($prenom ?? $demande->getName());
    }

    /**
     * Rattache l'adresse à une fiche existante, ou crée la fiche, puis envoie
     * l'invitation à choisir ses messages. La demande est effacée.
     *
     * @return \App\Entity\Person la fiche
     *
     * @throws \InvalidArgumentException nom ou adresse refusés ; rien n'est changé
     * @throws EnvoiRefuse                l'e-mail n'est pas parti ; la fiche est enregistrée
     */
    public function valider(\App\Entity\SignupRequest $demande, ?\App\Entity\Person $fiche, string $invitePar): \App\Entity\Person
    {
        $titulaire = $this->personnes->findOneBy(['email' => $demande->getEmail()]);
        if (null !== $titulaire && $titulaire !== $fiche) {
            throw Refus::traduisible('The address %email% already belongs to %nom%.', ['%email%' => $demande->getEmail(), '%nom%' => $titulaire->getFullName()]);
        }
        if (null === $fiche) {
            $nom = null === $demande->getFirstName() ? $demande->getName() : $this->nomDuPlanning->pour($demande->getFirstName(), (string) $demande->getLastName());
            if (null !== $refus = $this->personnes->refusDuNom($nom)) {
                throw Refus::traduisible('%refus% Choose the existing record, or create the person by hand.', ['%refus%' => \is_string($refus) ? t($refus) : $refus]);
            }
            $fiche = new \App\Entity\Person($nom);
            $this->em->persist($fiche);
        } elseif (null !== $fiche->getEmail() && $fiche->getEmail() !== $demande->getEmail()) {
            throw Refus::traduisible('%nom% already has another e-mail address (%email%): change it in their record if it is really them.', ['%nom%' => $fiche->getFullName(), '%email%' => $fiche->getEmail()]);
        }
        $fiche->setEmail($demande->getEmail());
        if (null === $fiche->getLanguage()) {
            $fiche->setLanguage($demande->getLanguage());
        }
        // Une fiche déjà complétée garde le prénom et le nom choisis par les responsables.
        if (null !== $demande->getFirstName() && !$fiche->isIdentified()) {
            $fiche->identify($demande->getFirstName(), (string) $demande->getLastName());
        }
        $this->em->remove($demande);
        $this->em->flush();
        $this->inscriptions->inviter($fiche, $invitePar);

        return $fiche;
    }

    public function refuser(\App\Entity\SignupRequest $demande): void
    {
        $this->em->remove($demande);
        $this->em->flush();
    }

    public function effacerLesAnciennes(): int
    {
        return $this->em->createQueryBuilder()
            ->delete(\App\Entity\SignupRequest::class, 'd')
            ->where('d.createdAt < :limite')
            ->setParameter('limite', $this->horloge->now()->modify(self::DUREE), Types::DATETIME_IMMUTABLE)
            ->getQuery()->execute();
    }

    /** @return \Doctrine\ORM\EntityRepository<\App\Entity\SignupRequest> */
    private function depot(): \Doctrine\ORM\EntityRepository
    {
        return $this->em->getRepository(\App\Entity\SignupRequest::class);
    }
}
