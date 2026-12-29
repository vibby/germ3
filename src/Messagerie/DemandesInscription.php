<?php

namespace App\Messagerie;

use App\Entity\DemandeInscription;
use App\Entity\Personne;
use App\Planning\Grille\Texte;
use App\Repository\PersonneRepository;
use App\Whatsapp\EnvoiRefuse;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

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
    ) {
    }

    /** Pourquoi la saisie n'est pas acceptable, ou null. Ne dit jamais si l'adresse est connue. */
    public function refus(string $nom, string $email): ?string
    {
        return match (true) {
            '' === Texte::nom($nom) => 'Indique ton nom.',
            mb_strlen($nom) > 100 => 'Ton nom ne peut pas dépasser 100 caractères.',
            mb_strlen($email) > 180 || false === filter_var($email, \FILTER_VALIDATE_EMAIL) => 'Cette adresse e-mail n’est pas valable.',
            default => null,
        };
    }

    /** Enregistre la demande ; une adresse déjà connue, ou déjà en attente, n'en crée pas une deuxième. */
    public function demander(string $nom, string $email): void
    {
        $email = mb_strtolower(trim($email));
        if (null !== $this->personnes->findOneBy(['email' => $email]) || null !== $this->depot()->findOneBy(['email' => $email])) {
            return;
        }
        $this->em->persist(new DemandeInscription(trim((string) preg_replace('/\s+/u', ' ', $nom)), $email, $this->horloge->now()));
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
        foreach ($this->personnes->findAll() as $personne) {
            if ($personne->repondA($demande->getNom())) {
                return $personne;
            }
        }

        return $this->personnes->laPlusProche($demande->getNom());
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
            throw new \InvalidArgumentException(sprintf('L’adresse %s est déjà celle de %s.', $demande->getEmail(), mb_convert_case($titulaire->getNom(), \MB_CASE_TITLE)));
        }
        if (null === $fiche) {
            if (null !== $refus = $this->personnes->refusDuNom($demande->getNom())) {
                throw new \InvalidArgumentException($refus.' Choisissez la fiche existante, ou créez la personne à la main.');
            }
            $fiche = new Personne($demande->getNom());
            $this->em->persist($fiche);
        } elseif (null !== $fiche->getEmail() && $fiche->getEmail() !== $demande->getEmail()) {
            throw new \InvalidArgumentException(sprintf('%s a déjà une autre adresse e-mail (%s) : changez-la dans sa fiche si c’est bien elle.', mb_convert_case($fiche->getNom(), \MB_CASE_TITLE), $fiche->getEmail()));
        }
        $fiche->setEmail($demande->getEmail());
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
