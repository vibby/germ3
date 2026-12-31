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
final class PasswordReset
{
    public const LIFETIME = '+1 hour';

    public function __construct(
        private readonly \App\Repository\PersonRepository $people,
        private readonly \App\Repository\PasswordResetTokenRepository $tokens,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urls,
        private readonly Environment $twig,
        private readonly PasswordHasherFactoryInterface $hasher,
        private readonly RateLimiterFactory $motDePasseOublieLimiter,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * Envoie le lien si l'adresse est celle d'un admin. Ne dit jamais si
     * l'adresse est connue.
     *
     * @throws \Symfony\Component\Mailer\Exception\TransportExceptionInterface
     */
    public function request(string $email): void
    {
        $email = mb_strtolower(trim($email));
        $personne = '' === $email ? null : $this->people->findOneBy(['email' => $email]);
        if (null === $personne || !$personne->isAdmin()
            || !$this->motDePasseOublieLimiter->create($email)->consume()->isAccepted()) {
            return;
        }

        $jeton = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $maintenant = $this->clock->now();
        $this->em->persist(new \App\Entity\PasswordResetToken($personne, self::fingerprint($jeton), $maintenant, $maintenant->modify(self::LIFETIME)));
        $this->em->flush();

        $lien = $this->urls->generate('mot_de_passe_nouveau', ['jeton' => $jeton], UrlGeneratorInterface::ABSOLUTE_URL);
        // Dans la langue de la page où la personne l'a demandé.
        $variables = ['prenom' => $personne->getFirstName(), 'lien' => $lien, 'langue' => $this->translator->getLocale()];
        $this->mailer->send((new Email())
            ->to($email)
            ->subject($this->translator->trans('germ: choose a new password'))
            ->text($this->twig->render('mot_de_passe/email.txt.twig', $variables))
            ->html($this->twig->render('mot_de_passe/email.html.twig', $variables)));
    }

    /** La personne du lien, s'il est encore valable. */
    public function find(string $jeton): ?\App\Entity\PasswordResetToken
    {
        $trouve = $this->tokens->findOneBy(['fingerprint' => self::fingerprint($jeton)]);

        return null !== $trouve && $trouve->isValid($this->clock->now()) && $trouve->getPerson()->isAdmin() ? $trouve : null;
    }

    /** Enregistre le nouveau mot de passe ; ce lien et les autres liens de la personne ne servent plus. */
    public function change(\App\Entity\PasswordResetToken $jeton, string $motDePasse): \App\Entity\Person
    {
        $personne = $jeton->getPerson();
        $personne->setPassword($this->hasher->getPasswordHasher(AdminUser::class)->hash($motDePasse));
        $maintenant = $this->clock->now();
        foreach ($this->tokens->findBy(['person' => $personne]) as $autre) {
            $autre->use($maintenant);
        }
        $this->em->flush();

        return $personne;
    }

    /** Liens expirés depuis plus d'un jour. @return int lignes effacées */
    public function deleteOld(): int
    {
        return $this->em->createQueryBuilder()
            ->delete(\App\Entity\PasswordResetToken::class, 'j')
            ->where('j.expiresAt < :limite')
            ->setParameter('limite', $this->clock->now()->modify('-1 day'), Types::DATETIME_IMMUTABLE)
            ->getQuery()->execute();
    }

    private static function fingerprint(string $jeton): string
    {
        return hash('sha256', $jeton);
    }
}
