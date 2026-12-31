<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Un réglage modifiable depuis l'application. */
#[ORM\Entity]
#[ORM\Table(name: 'reglage')]
class Setting
{
    #[ORM\Id]
    #[ORM\Column(name: 'nom', length: 100)]
    private string $name;

    #[ORM\Column(name: 'valeur', type: Types::TEXT)]
    private string $value;

    #[ORM\Column(name: 'modifie_le')]
    private \DateTimeImmutable $modifiedAt;

    public function __construct(string $nom, string $valeur)
    {
        $this->name = $nom;
        $this->change($valeur);
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function change(string $valeur): void
    {
        $this->value = $valeur;
        $this->modifiedAt = new \DateTimeImmutable();
    }
}
