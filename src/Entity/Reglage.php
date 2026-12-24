<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Un réglage modifiable depuis l'application. */
#[ORM\Entity]
class Reglage
{
    #[ORM\Id]
    #[ORM\Column(length: 100)]
    private string $nom;

    #[ORM\Column(type: Types::TEXT)]
    private string $valeur;

    #[ORM\Column]
    private \DateTimeImmutable $modifieLe;

    public function __construct(string $nom, string $valeur)
    {
        $this->nom = $nom;
        $this->changer($valeur);
    }

    public function getNom(): string
    {
        return $this->nom;
    }

    public function getValeur(): string
    {
        return $this->valeur;
    }

    public function changer(string $valeur): void
    {
        $this->valeur = $valeur;
        $this->modifieLe = new \DateTimeImmutable();
    }
}
