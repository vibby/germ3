<?php

namespace App\Entity;

use App\Planning\Grille\Texte;
use App\Repository\PersonneRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: PersonneRepository::class)]
class Personne
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Nom tel qu'il s'écrit dans le Sheet, normalisé (majuscules). */
    #[ORM\Column(length: 100, unique: true)]
    private string $nom;

    /** Autres orthographes rencontrées dans le Sheet. @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $alias = [];

    /** Rôles que la personne sait tenir (valeurs de App\Planning\Role). @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $roles = [];

    #[ORM\Column]
    private \DateTimeImmutable $creeeLe;

    public function __construct(string $nom)
    {
        $this->nom = Texte::nom($nom);
        $this->creeeLe = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getNom(): string
    {
        return $this->nom;
    }

    /** @return list<string> */
    public function getAlias(): array
    {
        return $this->alias;
    }

    public function ajouterAlias(string $alias): void
    {
        $alias = Texte::nom($alias);
        if ($alias !== $this->nom && !\in_array($alias, $this->alias, true)) {
            $this->alias[] = $alias;
        }
    }

    /**
     * Le nom correspond-il à cette personne ? Les accents ne comptent pas
     * (« Célestin » et « Celestin »), comme dans les comparaisons de MySQL.
     */
    public function repondA(string $nom): bool
    {
        $cle = Texte::cle($nom);
        foreach ([$this->nom, ...$this->alias] as $connu) {
            if (Texte::cle($connu) === $cle) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function ajouterRole(string $role): void
    {
        if (!\in_array($role, $this->roles, true)) {
            $this->roles[] = $role;
        }
    }

    public function getCreeeLe(): \DateTimeImmutable
    {
        return $this->creeeLe;
    }
}
