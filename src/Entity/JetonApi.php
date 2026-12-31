<?php

namespace App\Entity;

use App\Repository\JetonApiRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Jeton personnel d'accès à l'API, créé par un responsable pour un script
 * ou une application : en lecture seule, ou aussi en écriture. Il donne les
 * droits de son titulaire, pas plus. Seule son empreinte est gardée : le jeton n'est montré qu'une fois.
 */
#[ORM\Entity(repositoryClass: JetonApiRepository::class)]
class JetonApi
{
    /** Le début de chaque jeton : on le reconnaît dans un fichier ou un message. */
    public const PREFIXE = 'germ_';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Le titulaire ; supprimer sa fiche supprime ses jetons. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Personne $personne;

    /** À quoi il sert, pour s'y retrouver (« Tableau de bord »). */
    #[ORM\Column(length: 100)]
    private string $nom;

    #[ORM\Column(length: 64, unique: true)]
    private string $empreinte;

    /** Les 4 derniers caractères, pour reconnaître le jeton dans la liste. */
    #[ORM\Column(length: 4)]
    private string $fin;

    #[ORM\Column]
    private \DateTimeImmutable $creeLe;

    #[ORM\Column]
    private \DateTimeImmutable $expireLe;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $utiliseLe = null;

    /** Le jeton peut aussi modifier le planning et les fiches ; sinon lecture seule. */
    #[ORM\Column(options: ['default' => false])]
    private bool $ecriture = false;

    public function __construct(Personne $personne, string $nom, string $jeton, \DateTimeImmutable $creeLe, \DateTimeImmutable $expireLe, bool $ecriture = false)
    {
        $this->ecriture = $ecriture;
        $this->personne = $personne;
        $this->nom = $nom;
        $this->empreinte = self::empreinte($jeton);
        $this->fin = substr($jeton, -4);
        $this->creeLe = $creeLe;
        $this->expireLe = $expireLe;
    }

    public static function empreinte(string $jeton): string
    {
        return hash('sha256', $jeton);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPersonne(): Personne
    {
        return $this->personne;
    }

    public function getNom(): string
    {
        return $this->nom;
    }

    public function getFin(): string
    {
        return $this->fin;
    }

    public function getCreeLe(): \DateTimeImmutable
    {
        return $this->creeLe;
    }

    public function getExpireLe(): \DateTimeImmutable
    {
        return $this->expireLe;
    }

    public function getUtiliseLe(): ?\DateTimeImmutable
    {
        return $this->utiliseLe;
    }

    public function peutEcrire(): bool
    {
        return $this->ecriture;
    }

    public function estValable(\DateTimeImmutable $maintenant): bool
    {
        return $maintenant < $this->expireLe;
    }

    public function utiliser(\DateTimeImmutable $maintenant): void
    {
        $this->utiliseLe = $maintenant;
    }
}
