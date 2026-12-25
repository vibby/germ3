<?php

namespace App\Confidentialite;

use App\Entity\MessageRecu;
use App\Entity\MessageWhatsapp;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/** Efface les messages WhatsApp après la durée annoncée dans la politique de confidentialité. */
final class Purge
{
    /** À changer aussi dans templates/confidentialite/page.html.twig. */
    private const DUREE = '-1 year';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
    ) {
    }

    /** @return int nombre de messages effacés */
    public function effacer(): int
    {
        $limite = $this->horloge->now()->modify(self::DUREE);
        $effaces = 0;
        foreach ([MessageRecu::class => 'envoyeLe', MessageWhatsapp::class => 'creeLe'] as $classe => $date) {
            $effaces += $this->em->createQueryBuilder()
                ->delete($classe, 'm')
                ->where('m.'.$date.' < :limite')
                ->setParameter('limite', $limite, Types::DATETIME_IMMUTABLE)
                ->getQuery()->execute();
        }

        return $effaces;
    }
}
