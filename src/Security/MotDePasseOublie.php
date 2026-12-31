<?php

namespace App\Security;

use App\Entity\PasswordResetToken;
use App\Entity\Person;
use App\Repository\PasswordResetTokenRepository;
use App\Repository\PersonRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * « Mot de passe oublié » : un lien à usage unique, valable une heure, envoyé
 * par e-mail à une personne du groupe admin.
 */
final class MotDePasseOublie
{
    public const DUREE = '+1 hour';

    public function __construct(
        private readonly \App\Repository\PersonRepository $personnes,
        private readonly \App\Repository\PasswordResetTokenRepository $jetons,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urls,
        private readonly Environment $twig,
        private readonly PasswordHasherFactoryInterface $hachage,
        private readonly RateLimiterFactory $motDePasseOublieLimiter,
        private readonly TranslatorInterface $traducteur,
    ) {
    }

    /**
     * Envoie le lien si l'adresse est celle d'un admin. Ne dit jamais si
     * l'adresse est connue.
     *
     * @throws \Symfony\Component\Mailer\Exception\TransportExceptionInterface
     */
    public function demander(string $email): void
    {
        $email = mb_strtolower(trim($email));
        $personne = '' === $email ? null : $this->personnes->findOneBy(['email' => $email]);
        if (null === $personne || !$personne->isAdmin()
            || !$this->motDePasseOublieLimiter->create($email)->consume()->isAccepted()) {
            return;
        }

        $jeton = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $maintenant = $this->horloge->now();
        $this->em->persist(new \App\Entity\PasswordResetToken($personne, self::empreinte($jeton), $maintenant, $maintenant->modify(self::DUREE)));
        $this->em->flush();

        $lien = $this->urls->generate('mot_de_passe_nouveau', ['jeton' => $jeton], UrlGeneratorInterface::ABSOLUTE_URL);
        // Dans la langue de la page où la personne l'a demandé.
        $variables = ['prenom' => $personne->getFirstName(), 'lien' => $lien, 'langue' => $this->traducteur->getLocale()];
        $this->mailer->send((new Email())
            ->to($email)
            ->subject($this->traducteur->trans('germ: choose a new password'))
            ->text($this->twig->render('mot_de_passe/email.txt.twig', $variables))
            ->html($this->twig->render('mot_de_passe/email.html.twig', $variables)));
    }

    /** La personne du lien, s'il est encore valable. */
    public function trouver(string $jeton): ?\App\Entity\PasswordResetToken
    {
        $trouve = $this->jetons->findOneBy(['fingerprint' => self::empreinte($jeton)]);

        return null !== $trouve && $trouve->isValid($this->horloge->now()) && $trouve->getPerson()->isAdmin() ? $trouve : null;
    }

    /** Enregistre le nouveau mot de passe ; ce lien et les autres liens de la personne ne servent plus. */
    public function changer(\App\Entity\PasswordResetToken $jeton, string $motDePasse): \App\Entity\Person
    {
        $personne = $jeton->getPerson();
        $personne->setPassword($this->hachage->getPasswordHasher(Responsable::class)->hash($motDePasse));
        $maintenant = $this->horloge->now();
        foreach ($this->jetons->findBy(['person' => $personne]) as $autre) {
            $autre->use($maintenant);
        }
        $this->em->flush();

        return $personne;
    }

    /** Liens expirés depuis plus d'un jour. @return int lignes effacées */
    public function effacerLesAnciens(): int
    {
        return $this->em->createQueryBuilder()
            ->delete(\App\Entity\PasswordResetToken::class, 'j')
            ->where('j.expiresAt < :limite')
            ->setParameter('limite', $this->horloge->now()->modify('-1 day'), Types::DATETIME_IMMUTABLE)
            ->getQuery()->execute();
    }

    private static function empreinte(string $jeton): string
    {
        return hash('sha256', $jeton);
    }
}
