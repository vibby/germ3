<?php

namespace App\Privacy;

use App\Entity\ReceivedMessage;
use App\Entity\SentMessage;
use App\Planning\Availability\Availabilities;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/** Efface messages WhatsApp et disponibilités après la durée annoncée dans la politique de confidentialité. */
final class Purge
{
    /** À changer aussi dans templates/confidentialite/page.html.twig. */
    private const RETENTION = '-1 year';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly Availabilities $availabilities,
        private readonly \App\Security\PasswordReset $passwordResets,
        private readonly \App\Security\Invitations $invitations,
        private readonly \App\Messaging\SignupRequests $requests,
        private readonly \App\Messaging\PersonalSpace $personalSpace,
    ) {
    }

    /** @return int nombre de messages, liens et réponses de disponibilités effacés */
    public function delete(): int
    {
        $limite = $this->clock->now()->modify(self::RETENTION);
        $effaces = 0;
        foreach ([\App\Entity\ReceivedMessage::class => 'sentAt', \App\Entity\SentMessage::class => 'createdAt'] as $classe => $date) {
            $effaces += $this->em->createQueryBuilder()
                ->delete($classe, 'm')
                ->where('m.'.$date.' < :limite')
                ->setParameter('limite', $limite, Types::DATETIME_IMMUTABLE)
                ->getQuery()->execute();
        }

        return $effaces + $this->availabilities->deleteOld() + $this->passwordResets->deleteOld() + $this->invitations->deleteOld() + $this->requests->deleteOld() + $this->personalSpace->deleteOld();
    }
}
