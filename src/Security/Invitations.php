<?php

namespace App\Security;

use App\Entity\Invitation;
use App\Entity\Person;
use App\Langue\EnLangue;
use App\Repository\AssignmentRepository;
use App\Repository\InvitationRepository;
use App\Repository\PersonRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use App\Langue\Refus;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

use function Symfony\Component\Translation\t;

/**
 * Création de compte sur invitation : un admin donne une adresse e-mail, la
 * personne reçoit un lien pour elle seule, valable 24 heures, et choisit son
 * mot de passe. Le compte créé est dans le groupe admin.
 */
final class Invitations
{
    public const DUREE = '+24 hours';

    public function __construct(
        private readonly InvitationRepository $invitations,
        private readonly \App\Repository\PersonRepository $personnes,
        private readonly \App\Repository\AssignmentRepository $affectations,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urls,
        private readonly Environment $twig,
        private readonly PasswordHasherFactoryInterface $hachage,
        private readonly \App\Personnes\NomDuPlanning $nomDuPlanning,
        private readonly EnLangue $enLangue,
        private readonly TranslatorInterface $traducteur,
    ) {
    }

    /** Pourquoi on ne peut pas inviter cette adresse, ou null. */
    public function refus(string $email, ?\App\Entity\Person $personne): string|TranslatableMessage|null
    {
        if (false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            return 'This e-mail address is not valid.';
        }
        $titulaire = $this->personnes->findOneBy(['email' => $email]);
        if (null !== $titulaire && null !== $personne && $titulaire !== $personne) {
            return t('This e-mail address already belongs to %nom%.', ['%nom%' => $titulaire->getFullName()]);
        }
        $fiche = $personne ?? $titulaire;
        if (null !== $fiche && $fiche->canLogIn()) {
            return t('%nom% already has an account. If forgotten: “Forgot your password?” on the login page.', ['%nom%' => $fiche->getFullName()]);
        }

        return null;
    }

    /**
     * Envoie le lien. Les invitations précédentes vers cette adresse ne servent plus.
     *
     * @throws \InvalidArgumentException                                          adresse refusée
     * @throws \Symfony\Component\Mailer\Exception\TransportExceptionInterface
     */
    public function inviter(string $email, ?\App\Entity\Person $personne, string $invitePar, ?\App\Entity\Department $departement = null): Invitation
    {
        $email = mb_strtolower(trim($email));
        $personne ??= $this->personnes->findOneBy(['email' => $email]);
        if (null !== $refus = $this->refus($email, $personne)) {
            throw $refus instanceof TranslatableMessage ? Refus::traduisible($refus->getMessage(), $refus->getParameters()) : new Refus($refus);
        }
        $maintenant = $this->horloge->now();
        foreach ($this->enAttente() as $ancienne) {
            if ($ancienne->getEmail() === $email) {
                $ancienne->use($maintenant);
            }
        }
        $jeton = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $invitation = new Invitation($email, $personne, $invitePar, self::empreinte($jeton), $maintenant, $maintenant->modify(self::DUREE));
        $invitation->setDepartment($departement);
        $this->em->persist($invitation);
        $this->em->flush();

        // Dans la langue de la personne invitée, pas dans celle du responsable.
        $langue = EnLangue::de($personne);
        $variables = [
            'prenom' => null === $personne ? null : $personne->getFirstName(),
            'invite_par' => $invitePar,
            'lien' => $this->urls->generate('invitation', ['jeton' => $jeton], UrlGeneratorInterface::ABSOLUTE_URL),
            'langue' => $langue,
        ];
        $this->mailer->send($this->enLangue->faire($langue, fn () => (new Email())
            ->to($email)
            ->subject($this->traducteur->trans('germ: create your account'))
            ->text($this->twig->render('invitation/email.txt.twig', $variables))
            ->html($this->twig->render('invitation/email.html.twig', $variables))));

        return $invitation;
    }

    /** @return list<Invitation> invitations encore valables, les plus récentes d'abord */
    public function enAttente(): array
    {
        $maintenant = $this->horloge->now();

        return array_values(array_filter(
            $this->invitations->findBy(['usedAt' => null], ['createdAt' => 'DESC']),
            fn (Invitation $i) => $i->isValid($maintenant),
        ));
    }

    /** Les invitations encore valables d'une personne. @return list<Invitation> */
    public function enAttentePour(\App\Entity\Person $personne): array
    {
        return array_values(array_filter($this->enAttente(), fn (Invitation $i) => $i->getPerson()?->getId() === $personne->getId()));
    }

    public function annuler(Invitation $invitation): void
    {
        $invitation->use($this->horloge->now());
        $this->em->flush();
    }

    public function trouver(string $jeton): ?Invitation
    {
        $trouvee = $this->invitations->findOneBy(['fingerprint' => self::empreinte($jeton)]);

        return null !== $trouvee && $trouvee->isValid($this->horloge->now()) ? $trouvee : null;
    }

    /** Pourquoi on ne peut pas créer le compte avec ce nom, ou null. */
    public function refusDuNom(Invitation $invitation, string $prenom, string $nomDeFamille): string|TranslatableMessage|null
    {
        if (true === $invitation->getPerson()?->isIdentified()) {
            return null;
        }

        return match (true) {
            '' === trim($prenom) => 'Enter your first name. (formal)',
            '' === trim($nomDeFamille) => 'Enter your last name. (formal)',
            mb_strlen($prenom) > 100 || mb_strlen($nomDeFamille) > 100 => 'First name and last name are at most 100 characters each.',
            null !== $invitation->getPerson() => null,
            default => $this->personnes->refusDuNom($this->nomDuPlanning->pour($prenom, $nomDeFamille)),
        };
    }

    /** Crée le compte (ou complète la fiche prévue) ; le lien ne sert plus. */
    public function accepter(Invitation $invitation, string $prenom, string $nomDeFamille, string $motDePasse, ?string $langue = null): \App\Entity\Person
    {
        $personne = $invitation->getPerson() ?? $this->personnes->findOneBy(['email' => $invitation->getEmail()]);
        if (null === $personne) {
            $personne = new \App\Entity\Person($this->nomDuPlanning->pour($prenom, $nomDeFamille));
            $this->em->persist($personne);
            foreach ($this->affectations->findBy(['person' => null, 'note' => false]) as $affectation) {
                if ($personne->answersTo($affectation->getNameInSheet())) {
                    $affectation->recognize($personne);
                }
            }
        }
        if (!$personne->isIdentified() && '' !== trim($prenom) && '' !== trim($nomDeFamille)) {
            $personne->identify($prenom, $nomDeFamille);
        }
        $personne->setEmail($invitation->getEmail());
        $personne->setAdmin(true);
        $personne->setLanguage($langue ?? $personne->getLanguage());
        $personne->setDepartment($invitation->getDepartment());
        $personne->setPassword($this->hachage->getPasswordHasher(Responsable::class)->hash($motDePasse));
        $invitation->use($this->horloge->now());
        $this->em->flush();

        return $personne;
    }

    /** Invitations expirées depuis plus d'un jour. @return int lignes effacées */
    public function effacerLesAnciennes(): int
    {
        return $this->em->createQueryBuilder()
            ->delete(Invitation::class, 'i')
            ->where('i.expiresAt < :limite')
            ->setParameter('limite', $this->horloge->now()->modify('-1 day'), Types::DATETIME_IMMUTABLE)
            ->getQuery()->execute();
    }

    private static function empreinte(string $jeton): string
    {
        return hash('sha256', $jeton);
    }
}
