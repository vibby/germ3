<?php

namespace App\Entity;

use App\Repository\ReponseDisponibilitesRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ce qu'une personne a répondu pour un trimestre : les samedis où elle n'est
 * pas disponible, et ceux où elle ne sait pas encore. Les autres samedis, et
 * sans réponse tous les samedis, elle est disponible.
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

    /** Samedis « je ne sais pas encore ». @var ?list<string> Y-m-d */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $incertain = null;

    public const DISPONIBLE = 'oui';
    public const INDISPONIBLE = 'non';
    public const INCERTAIN = 'peut_etre';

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

    /** @return list<string> */
    public function getIncertain(): array
    {
        return $this->incertain ?? [];
    }

    /**
     * @param list<string> $indisponible
     * @param list<string> $incertain
     */
    public function repondre(array $indisponible, \DateTimeImmutable $le, array $incertain = []): void
    {
        $this->indisponible = self::trier($indisponible);
        $this->incertain = self::trier(array_diff($incertain, $this->indisponible));
        $this->reponduLe = $le;
    }

    /** @return self::DISPONIBLE|self::INDISPONIBLE|self::INCERTAIN */
    public function etat(string $samedi): string
    {
        return match (true) {
            \in_array($samedi, $this->indisponible, true) => self::INDISPONIBLE,
            \in_array($samedi, $this->getIncertain(), true) => self::INCERTAIN,
            default => self::DISPONIBLE,
        };
    }

    public function estIncertain(string $samedi): bool
    {
        return self::INCERTAIN === $this->etat($samedi);
    }

    /**
     * @param array<string> $samedis
     *
     * @return list<string>
     */
    private static function trier(array $samedis): array
    {
        $samedis = array_values(array_unique($samedis));
        sort($samedis);

        return $samedis;
    }

    public function getReponduLe(): \DateTimeImmutable
    {
        return $this->reponduLe;
    }

    /** Faux seulement pour « pas disponible » : « je ne sais pas encore » reste possible. */
    public function estDisponible(string $samedi): bool
    {
        return !\in_array($samedi, $this->indisponible, true);
    }
}
