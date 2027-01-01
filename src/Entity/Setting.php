<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** A setting that can be changed from the application. */
#[ORM\Entity]
#[ORM\Table(name: 'setting')]
class Setting
{
    #[ORM\Id]
    #[ORM\Column(name: 'name', length: 100)]
    private string $name;

    #[ORM\Column(name: 'value', type: Types::TEXT)]
    private string $value;

    #[ORM\Column(name: 'modified_at')]
    private \DateTimeImmutable $modifiedAt;

    public function __construct(string $name, string $value)
    {
        $this->name = $name;
        $this->change($value);
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function change(string $value): void
    {
        $this->value = $value;
        $this->modifiedAt = new \DateTimeImmutable();
    }
}
