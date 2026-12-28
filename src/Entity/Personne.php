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

    /** Lieu de culte ; sans lieu, la personne est du lieu par défaut. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Lieu $lieu = null;

    /** Postes que la personne peut tenir. @var Collection<int, Poste> */
    #[ORM\ManyToMany(targetEntity: Poste::class)]
    #[ORM\OrderBy(['ordre' => 'ASC'])]
    private Collection $postes;

    /** Au format international (« +33… »), pour WhatsApp. */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $telephone = null;

    /** Date à laquelle la personne a accepté de recevoir des messages WhatsApp. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $accordWhatsappLe = null;

    #[ORM\Column]
    private \DateTimeImmutable $creeeLe;

    /** Membre du groupe admin : peut se connecter à germ. */
    #[ORM\Column(options: ['default' => false])]
    private bool $admin = false;

    /** Identifiant de connexion, en minuscules. */
    #[ORM\Column(length: 180, unique: true, nullable: true)]
    private ?string $email = null;

    /** Empreinte du mot de passe (jamais le mot de passe lui-même). */
    #[ORM\Column(nullable: true)]
    private ?string $motDePasse = null;

    public function __construct(string $nom)
    {
        $this->nom = Texte::nom($nom);
        $this->postes = new ArrayCollection();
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

    /** @return list<Poste> */
    public function getPostes(): array
    {
        return array_values($this->postes->toArray());
    }

    public function aLePoste(Poste $poste): bool
    {
        return $this->postes->contains($poste);
    }

    public function getLieu(): ?Lieu
    {
        return $this->lieu;
    }

    public function setLieu(?Lieu $lieu): void
    {
        $this->lieu = $lieu;
    }

    public function estDuLieu(Lieu $lieu): bool
    {
        return null === $this->lieu ? $lieu->estParDefaut() : $this->lieu === $lieu;
    }

    /** Peut être proposée à ce poste : elle l'a coché, et c'est un poste de son lieu. */
    public function peutTenir(Poste $poste): bool
    {
        return $this->aLePoste($poste) && $this->estDuLieu($poste->getEvenement()->getLieu());
    }

    public function ajouterPoste(Poste $poste): void
    {
        if (!$this->postes->contains($poste)) {
            $this->postes->add($poste);
        }
    }

    /** @param list<Poste> $postes */
    public function setPostes(array $postes): void
    {
        foreach ($this->getPostes() as $poste) {
            if (!\in_array($poste, $postes, true)) {
                $this->postes->removeElement($poste);
            }
        }
        array_map($this->ajouterPoste(...), $postes);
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

    public function estAdmin(): bool
    {
        return $this->admin;
    }

    /** Sortir du groupe admin efface le mot de passe. */
    public function setAdmin(bool $admin): void
    {
        $this->admin = $admin;
        if (!$admin) {
            $this->motDePasse = null;
        }
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): void
    {
        $email = null === $email ? '' : mb_strtolower(trim($email));
        $this->email = '' === $email ? null : $email;
    }

    public function getMotDePasse(): ?string
    {
        return $this->motDePasse;
    }

    public function aUnMotDePasse(): bool
    {
        return null !== $this->motDePasse;
    }

    public function definirMotDePasse(?string $empreinte): void
    {
        $this->motDePasse = $empreinte;
    }

    /** Peut se connecter : admin, avec un e-mail et un mot de passe. */
    public function peutSeConnecter(): bool
    {
        return $this->admin && null !== $this->email && null !== $this->motDePasse;
    }
}
