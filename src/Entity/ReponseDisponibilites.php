<?php

namespace App\Entity;

use App\Repository\ReponseDisponibilitesRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ce qu'une personne a répondu pour un trimestre : les samedis où elle n'est
 * pas disponible. Sans réponse, elle est disponible tous les samedis.
 */
#[ORM\Entity(repositoryClass: ReponseDisponibilitesRepository::class)]
#[ORM\UniqueConstraint(name: 'reponse_unique', columns: ['personne_id', 'periode'])]
class ReponseDisponibilites
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Personne $personne;

    /** « 2027-T2 » */
    #[ORM\Column(length: 7)]
    private string $periode;

    /** @var list<string> Y-m-d */
    #[ORM\Column(type: Types::JSON)]
    private array $indisponible = [];

    #[ORM\Column]
    private \DateTimeImmutable $reponduLe;

    public function __construct(Personne $personne, string $periode)
    {
        $this->personne = $personne;
        $this->periode = $periode;
        $this->reponduLe = new \DateTimeImmutable();
    }

    public function getPersonne(): Personne
    {
        return $this->personne;
    }

    public function getPeriode(): string
    {
        return $this->periode;
    }

    /** @return list<string> */
    public function getIndisponible(): array
    {
        return $this->indisponible;
    }

    /** @param list<string> $samedis */
    public function repondre(array $samedis, \DateTimeImmutable $le): void
    {
        $samedis = array_values(array_unique($samedis));
        sort($samedis);
        $this->indisponible = $samedis;
        $this->reponduLe = $le;
    }

    public function getReponduLe(): \DateTimeImmutable
    {
        return $this->reponduLe;
    }

    public function estDisponible(string $samedi): bool
    {
        return !\in_array($samedi, $this->indisponible, true);
    }
}
