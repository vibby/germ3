<?php

namespace App\Messagerie;

use App\Entity\Assignment;
use App\Entity\PersonalLink;
use App\Entity\ReceivedMessage;
use App\Entity\Person;
use App\Messagerie\Modeles\Modeles;
use App\Planning\Statut;
use App\Whatsapp\Reponses;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Le bot ne sait pas répondre aux messages écrits. À qui lui écrit, il envoie
 * deux liens personnels : ses réglages (canal, téléphone) et ses prochains
 * services, où la personne peut se dire indisponible.
 */
final class EspacePersonnel
{
    public const DUREE = '+30 days';
    public const CANAL_PAGE = 'web';

    public const TEXTE = 'Je suis Onésime, l’assistant du planning : je ne sais pas répondre aux messages écrits. Ton message est gardé pour les responsables du planning.';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
        private readonly UrlGeneratorInterface $urls,
        private readonly Reponses $reponses,
        private readonly RateLimiterFactory $reponseAuxMessagesLimiter,
        private readonly Modeles $modeles,
        private readonly LiensPersonnels $liens,
    ) {
    }

    /**
     * La réponse à un message écrit, ou null si elle a déjà été faite depuis
     * peu (une personne qui écrit trois messages n'en reçoit qu'une).
     *
     * @return array{texte: string, liens: list<array{texte: string, adresse: string}>}|null
     */
    public function reponse(\App\Entity\Person $personne): ?array
    {
        if (null === $personne->getId() || !$this->reponseAuxMessagesLimiter->create('personne_'.$personne->getId())->consume()->isAccepted()) {
            return null;
        }
        return ['texte' => $this->modeles->texte('reponse_libre'), 'liens' => $this->liens->creer($personne)];
    }

    /** Pour WhatsApp, où les liens sont dans le texte. */
    public static function enTexte(array $reponse): string
    {
        $lignes = [$reponse['texte'], ''];
        foreach ($reponse['liens'] as $lien) {
            $lignes[] = $lien['texte'].' : '.$lien['adresse'];
        }

        return implode("\n", $lignes);
    }

    public function trouver(string $jeton): ?\App\Entity\PersonalLink
    {
        $lien = '' === $jeton ? null : $this->em->getRepository(\App\Entity\PersonalLink::class)->findOneBy(['fingerprint' => hash('sha256', $jeton)]);

        return null !== $lien && $lien->isValid($this->horloge->now()) ? $lien : null;
    }

    /** @return list<\App\Entity\Assignment> à partir d'aujourd'hui, dans l'ordre */
    public function prochainsServices(\App\Entity\Person $personne): array
    {
        return $this->em->createQueryBuilder()
            ->select('a', 'p')
            ->from(\App\Entity\Assignment::class, 'a')
            ->join('a.duty', 'p')
            ->where('a.person = :personne')
            ->andWhere('a.date >= :aujourdhui')
            ->setParameter('personne', $personne)
            ->setParameter('aujourdhui', $this->aujourdhui(), Types::DATE_IMMUTABLE)
            ->orderBy('a.date', 'ASC')
            ->addOrderBy('a.position', 'ASC')
            ->getQuery()->getResult();
    }

    /** @return string ce qui est montré à la personne */
    public function seDireIndisponible(\App\Entity\Person $personne, \App\Entity\Assignment $place): string
    {
        if ($place->getPerson() !== $personne || $place->getDate() < $this->aujourdhui()) {
            return 'Ce service n’est plus le tien.';
        }
        if (Statut::Refuse === $place->getStatus()) {
            return 'C’était déjà noté.';
        }
        $recu = \App\Entity\ReceivedMessage::buttonReply(self::CANAL_PAGE, $personne, sprintf('Indisponible pour %s', mb_strtolower($place->getDuty()->getLabel())), $this->horloge->now());
        $recu->understand(Statut::Refuse, $place->getDate());
        $this->em->persist($recu);
        $this->reponses->appliquer([$place], Statut::Refuse);
        $this->em->flush();

        return 'C’est noté : ta place est libérée, et ton responsable est prévenu. Merci d’avoir prévenu.';
    }

    public function effacerLesAnciens(): int
    {
        return $this->em->createQueryBuilder()
            ->delete(\App\Entity\PersonalLink::class, 'l')
            ->where('l.expiresAt < :maintenant')
            ->setParameter('maintenant', $this->horloge->now(), Types::DATETIME_IMMUTABLE)
            ->getQuery()->execute();
    }

    private function aujourdhui(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));
    }
}
