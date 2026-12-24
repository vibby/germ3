<?php

namespace App\Entity;

use App\Repository\MessageWhatsappRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Journal des messages envoyés, ou refusés, à une personne pour un samedi. */
#[ORM\Entity(repositoryClass: MessageWhatsappRepository::class)]
class MessageWhatsapp
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Personne $personne;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $date;

    #[ORM\Column(type: Types::TEXT)]
    private string $texte;

    /** Identifiant chez Meta, pour suivre la remise du message. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $identifiant = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $erreur = null;

    #[ORM\Column]
    private \DateTimeImmutable $creeLe;

    public function __construct(Personne $personne, \DateTimeImmutable $date, string $texte)
    {
        $this->personne = $personne;
        $this->date = $date;
        $this->texte = $texte;
        $this->creeLe = new \DateTimeImmutable();
    }

    public function envoye(string $identifiant): void
    {
        $this->identifiant = $identifiant;
    }

    public function echoue(string $erreur): void
    {
        $this->erreur = $erreur;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPersonne(): Personne
    {
        return $this->personne;
    }

    public function getDate(): \DateTimeImmutable
    {
        return $this->date;
    }

    public function getTexte(): string
    {
        return $this->texte;
    }

    public function getIdentifiant(): ?string
    {
        return $this->identifiant;
    }

    public function getErreur(): ?string
    {
        return $this->erreur;
    }

    public function getCreeLe(): \DateTimeImmutable
    {
        return $this->creeLe;
    }
}
