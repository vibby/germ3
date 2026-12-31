<?php

namespace App\Confidentialite;

use App\Entity\ReceivedMessage;
use App\Entity\SentMessage;
use App\Planning\Disponibilites\Disponibilites;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/** Efface messages WhatsApp et disponibilités après la durée annoncée dans la politique de confidentialité. */
final class Purge
{
    /** À changer aussi dans templates/confidentialite/page.html.twig. */
    private const DUREE = '-1 year';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
        private readonly Disponibilites $disponibilites,
        private readonly \App\Security\MotDePasseOublie $motsDePasse,
        private readonly \App\Security\Invitations $invitations,
        private readonly \App\Messagerie\DemandesInscription $demandes,
        private readonly \App\Messagerie\EspacePersonnel $espace,
    ) {
    }

    /** @return int nombre de messages, liens et réponses de disponibilités effacés */
    public function effacer(): int
    {
        $limite = $this->horloge->now()->modify(self::DUREE);
        $effaces = 0;
        foreach ([\App\Entity\ReceivedMessage::class => 'sentAt', \App\Entity\SentMessage::class => 'createdAt'] as $classe => $date) {
            $effaces += $this->em->createQueryBuilder()
                ->delete($classe, 'm')
                ->where('m.'.$date.' < :limite')
                ->setParameter('limite', $limite, Types::DATETIME_IMMUTABLE)
                ->getQuery()->execute();
        }

        return $effaces + $this->disponibilites->effacerLesAnciennes() + $this->motsDePasse->effacerLesAnciens() + $this->invitations->effacerLesAnciennes() + $this->demandes->effacerLesAnciennes() + $this->espace->effacerLesAnciens();
    }
}
