<?php

namespace App\Entity;

use App\Planning\Grille\Texte;
use App\Planning\Telephone;
use App\Repository\PersonneRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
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

    /** Rôles que la personne peut tenir. @var Collection<int, Role> */
    #[ORM\ManyToMany(targetEntity: Role::class)]
    #[ORM\OrderBy(['ordre' => 'ASC'])]
    private Collection $roles;

    /** Au format international (« +33… »), pour WhatsApp. */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $telephone = null;

    /** Date à laquelle la personne a accepté de recevoir des messages WhatsApp. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $accordWhatsappLe = null;

    #[ORM\Column]
    private \DateTimeImmutable $creeeLe;

    public function __construct(string $nom)
    {
        $this->nom = Texte::nom($nom);
        $this->roles = new ArrayCollection();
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

    /** L'ancien nom reste reconnu : il est peut-être encore dans le Sheet. */
    public function renommer(string $nom): void
    {
        $ancien = $this->nom;
        $this->nom = Texte::nom($nom);
        $this->setAlias($this->alias);
        if (!$this->repondA($ancien)) {
            $this->alias[] = $ancien;
        }
    }

    /** @return list<string> */
    public function getAlias(): array
    {
        return $this->alias;
    }

    /** @param list<string> $alias */
    public function setAlias(array $alias): void
    {
        $this->alias = [];
        foreach ($alias as $a) {
            $this->ajouterAlias($a);
        }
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

    /** @return list<Role> */
    public function getRoles(): array
    {
        return array_values($this->roles->toArray());
    }

    public function aLeRole(Role $role): bool
    {
        return $this->roles->contains($role);
    }

    public function ajouterRole(Role $role): void
    {
        if (!$this->roles->contains($role)) {
            $this->roles->add($role);
        }
    }

    /** @param list<Role> $roles */
    public function setRoles(array $roles): void
    {
        foreach ($this->getRoles() as $role) {
            if (!\in_array($role, $roles, true)) {
                $this->roles->removeElement($role);
            }
        }
        array_map($this->ajouterRole(...), $roles);
    }

    public function getTelephone(): ?string
    {
        return $this->telephone;
    }

    public function getTelephoneLisible(): ?string
    {
        return null === $this->telephone ? null : Telephone::lisible($this->telephone);
    }

    /** @param ?string $telephone numéro passé par Telephone::normaliser() */
    public function setTelephone(?string $telephone): void
    {
        $this->telephone = $telephone;
    }

    public function getAccordWhatsappLe(): ?\DateTimeImmutable
    {
        return $this->accordWhatsappLe;
    }

    public function donnerAccordWhatsapp(bool $accord): void
    {
        $this->accordWhatsappLe = $accord ? $this->accordWhatsappLe ?? new \DateTimeImmutable() : null;
    }

    /** Ouvre une conversation avec la personne, dans WhatsApp ou WhatsApp Web. */
    public function getAdresseWhatsapp(): ?string
    {
        return null === $this->telephone ? null : 'https://wa.me/'.ltrim($this->telephone, '+');
    }

    public function getCreeeLe(): \DateTimeImmutable
    {
        return $this->creeeLe;
    }
}
