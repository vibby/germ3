<?php

namespace App\Privacy;

use App\Entity\ReceivedMessage;
use App\Entity\SentMessage;
use App\Planning\Availability\Availabilities;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/** Deletes WhatsApp messages and availabilities after the period announced in the privacy policy. */
final class Purge
{
    /** To change in templates/privacy/page.html.twig too. */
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

    /** @return int number of messages, links and availability answers deleted */
    public function delete(): int
    {
        $limit = $this->clock->now()->modify(self::RETENTION);
        $deleted = 0;
        foreach ([ReceivedMessage::class => 'sentAt', SentMessage::class => 'createdAt'] as $className => $date) {
            $count = $this->em->createQueryBuilder()
                ->delete($className, 'm')
                ->where('m.'.$date.' < :limit')
                ->setParameter('limit', $limit, Types::DATETIME_IMMUTABLE)
                ->getQuery()->execute();
            $deleted += \is_int($count) ? $count : 0;
        }

        return $deleted + $this->availabilities->deleteOld() + $this->passwordResets->deleteOld() + $this->invitations->deleteOld() + $this->requests->deleteOld() + $this->personalSpace->deleteOld();
    }
}
