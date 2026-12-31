<?php

namespace App\Entity;

use App\Repository\ApiTokenRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Jeton personnel d'accès à l'API, créé par un responsable pour un script
 * ou une application : en lecture seule, ou aussi en écriture. Il donne les
 * droits de son titulaire, pas plus. Seule son empreinte est gardée : le jeton n'est montré qu'une fois.
 */
#[ORM\Entity(repositoryClass: \App\Repository\ApiTokenRepository::class)]
#[ORM\Table(name: 'jeton_api')]
class ApiToken
{
    /** Le début de chaque jeton : on le reconnaît dans un fichier ou un message. */
    public const PREFIX = 'germ_';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Le titulaire ; supprimer sa fiche supprime ses jetons. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'personne_id', nullable: false, onDelete: 'CASCADE')]
    private \App\Entity\Person $person;

    /** À quoi il sert, pour s'y retrouver (« Tableau de bord »). */
    #[ORM\Column(name: 'nom', length: 100)]
    private string $name;

    #[ORM\Column(name: 'empreinte', length: 64, unique: true)]
    private string $fingerprint;

    /** Les 4 derniers caractères, pour reconnaître le jeton dans la liste. */
    #[ORM\Column(name: 'fin', length: 4)]
    private string $ending;

    #[ORM\Column(name: 'cree_le')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'expire_le')]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(name: 'utilise_le', nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    /** Le jeton peut aussi modifier le planning et les fiches ; sinon lecture seule. */
    #[ORM\Column(name: 'ecriture', options: ['default' => false])]
    private bool $canWrite = false;

    public function __construct(\App\Entity\Person $personne, string $nom, string $jeton, \DateTimeImmutable $creeLe, \DateTimeImmutable $expireLe, bool $ecriture = false)
    {
        $this->canWrite = $ecriture;
        $this->person = $personne;
        $this->name = $nom;
        $this->fingerprint = self::fingerprint($jeton);
        $this->ending = substr($jeton, -4);
        $this->createdAt = $creeLe;
        $this->expiresAt = $expireLe;
    }

    public static function fingerprint(string $jeton): string
    {
        return hash('sha256', $jeton);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPerson(): \App\Entity\Person
    {
        return $this->person;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getEnding(): string
    {
        return $this->ending;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getUsedAt(): ?\DateTimeImmutable
    {
        return $this->usedAt;
    }

    public function canWrite(): bool
    {
        return $this->canWrite;
    }

    public function isValid(\DateTimeImmutable $maintenant): bool
    {
        return $maintenant < $this->expiresAt;
    }

    public function use(\DateTimeImmutable $maintenant): void
    {
        $this->usedAt = $maintenant;
    }
}
