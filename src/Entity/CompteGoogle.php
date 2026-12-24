<?php

namespace App\Entity;

use App\Repository\CompteGoogleRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** L'autorisation Google donnée par le propriétaire des Sheets (une seule). */
#[ORM\Entity(repositoryClass: CompteGoogleRepository::class)]
class CompteGoogle
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::TEXT)]
    private string $jetonDeRenouvellement;

    #[ORM\Column]
    private \DateTimeImmutable $connecteLe;

    public function __construct(string $jetonDeRenouvellement)
    {
        $this->jetonDeRenouvellement = $jetonDeRenouvellement;
        $this->connecteLe = new \DateTimeImmutable();
    }

    public function getJetonDeRenouvellement(): string
    {
        return $this->jetonDeRenouvellement;
    }

    public function getConnecteLe(): \DateTimeImmutable
    {
        return $this->connecteLe;
    }
}
