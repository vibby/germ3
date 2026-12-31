<?php

namespace App\Entity;

use App\Repository\GoogleAccountRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** L'autorisation Google donnée par le propriétaire des Sheets (une seule). */
#[ORM\Entity(repositoryClass: \App\Repository\GoogleAccountRepository::class)]
#[ORM\Table(name: 'compte_google')]
class GoogleAccount
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(name: 'jeton_de_renouvellement', type: Types::TEXT)]
    private string $refreshToken;

    #[ORM\Column(name: 'connecte_le')]
    private \DateTimeImmutable $connectedAt;

    public function __construct(string $jetonDeRenouvellement)
    {
        $this->refreshToken = $jetonDeRenouvellement;
        $this->connectedAt = new \DateTimeImmutable();
    }

    public function getRefreshToken(): string
    {
        return $this->refreshToken;
    }

    public function getConnectedAt(): \DateTimeImmutable
    {
        return $this->connectedAt;
    }
}
