<?php

namespace App\Messagerie;

use App\Entity\DemandeInscription;
use App\Entity\Personne;
use App\Langue\Refus;
use App\Planning\Grille\Texte;
use App\Repository\PersonneRepository;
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
        private readonly PersonneRepository $personnes,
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
        $this->em->persist(new DemandeInscription($propre($prenom), $propre($nomDeFamille), $email, $this->horloge->now(), $langue));
        $this->em->flush();
    }

    /** @return list<DemandeInscription> les plus anciennes d'abord */
    public function enAttente(): array
    {
        return $this->depot()->findBy([], ['creeLe' => 'ASC', 'id' => 'ASC']);
    }

    /** La fiche qui a sans doute ce nom, pour la proposer à l'admin. */
    public function ficheProbable(DemandeInscription $demande): ?Personne
    {
        $prenom = $demande->getPrenom();
        $famille = (string) $demande->getNomDeFamille();
        // Le nom du planning est souvent le prénom, ou le prénom et l'initiale.
        $noms = null === $prenom ? [$demande->getNom()] : [$demande->getNom(), $prenom.' '.mb_substr($famille, 0, 1).'.', $prenom];
        foreach ($noms as $nom) {
            foreach ($this->personnes->findAll() as $personne) {
                if ($personne->repondA($nom)) {
                    return $personne;
                }
            }
        }

        return $this->personnes->laPlusProche($prenom ?? $demande->getNom());
    }

    /**
     * Rattache l'adresse à une fiche existante, ou crée la fiche, puis envoie
     * l'invitation à choisir ses messages. La demande est effacée.
     *
     * @return Personne la fiche
     *
     * @throws \InvalidArgumentException nom ou adresse refusés ; rien n'est changé
     * @throws EnvoiRefuse                l'e-mail n'est pas parti ; la fiche est enregistrée
     */
    public function valider(DemandeInscription $demande, ?Personne $fiche, string $invitePar): Personne
    {
        $titulaire = $this->personnes->findOneBy(['email' => $demande->getEmail()]);
        if (null !== $titulaire && $titulaire !== $fiche) {
            throw Refus::traduisible('The address %email% already belongs to %nom%.', ['%email%' => $demande->getEmail(), '%nom%' => $titulaire->getNomComplet()]);
        }
        if (null === $fiche) {
            $nom = null === $demande->getPrenom() ? $demande->getNom() : $this->nomDuPlanning->pour($demande->getPrenom(), (string) $demande->getNomDeFamille());
            if (null !== $refus = $this->personnes->refusDuNom($nom)) {
                throw Refus::traduisible('%refus% Choose the existing record, or create the person by hand.', ['%refus%' => \is_string($refus) ? t($refus) : $refus]);
            }
            $fiche = new Personne($nom);
            $this->em->persist($fiche);
        } elseif (null !== $fiche->getEmail() && $fiche->getEmail() !== $demande->getEmail()) {
            throw Refus::traduisible('%nom% already has another e-mail address (%email%): change it in their record if it is really them.', ['%nom%' => $fiche->getNomComplet(), '%email%' => $fiche->getEmail()]);
        }
        $fiche->setEmail($demande->getEmail());
        if (null === $fiche->getLangue()) {
            $fiche->setLangue($demande->getLangue());
        }
        // Une fiche déjà complétée garde le prénom et le nom choisis par les responsables.
        if (null !== $demande->getPrenom() && !$fiche->estIdentifiee()) {
            $fiche->identifier($demande->getPrenom(), (string) $demande->getNomDeFamille());
        }
        $this->em->remove($demande);
        $this->em->flush();
        $this->inscriptions->inviter($fiche, $invitePar);

        return $fiche;
    }

    public function refuser(DemandeInscription $demande): void
    {
        $this->em->remove($demande);
        $this->em->flush();
    }

    public function effacerLesAnciennes(): int
    {
        return $this->em->createQueryBuilder()
            ->delete(DemandeInscription::class, 'd')
            ->where('d.creeLe < :limite')
            ->setParameter('limite', $this->horloge->now()->modify(self::DUREE), Types::DATETIME_IMMUTABLE)
            ->getQuery()->execute();
    }

    /** @return \Doctrine\ORM\EntityRepository<DemandeInscription> */
    private function depot(): \Doctrine\ORM\EntityRepository
    {
        return $this->em->getRepository(DemandeInscription::class);
    }
}
