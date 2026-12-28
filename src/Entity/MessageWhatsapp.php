<?php

namespace App\Entity;

use App\Repository\MessageWhatsappRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Journal des messages envoyés, ou refusés, à une personne pour un samedi. */
#[ORM\Entity(repositoryClass: MessageWhatsappRepository::class)]
class MessageWhatsapp
{
    /** États annoncés par Meta, du moins au plus avancé. */
    private const ETATS = ['sent' => 'envoyé', 'failed' => 'non remis', 'delivered' => 'remis', 'read' => 'lu'];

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

    /** Dernier état connu ; null tant que Meta n'a rien annoncé. */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $etat = null;

    #[ORM\Column]
    private \DateTimeImmutable $creeLe;

    /** La demande de remplacement que porte ce message, s'il en porte une. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?DemandeRemplacement $demande = null;

    /** Autre chose qu'un rappel de service, par exemple SUJET_DISPONIBILITES. */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $sujet = null;

    public const SUJET_DISPONIBILITES = 'disponibilites';
    /** Les services du trimestre, envoyés à J-15. */
    public const SUJET_SERVICES = 'services';

    public function __construct(Personne $personne, \DateTimeImmutable $date, string $texte, ?\DateTimeImmutable $creeLe = null)
    {
        $this->personne = $personne;
        $this->date = $date;
        $this->texte = $texte;
        $this->creeLe = $creeLe ?? new \DateTimeImmutable();
    }

    public function pourDemande(DemandeRemplacement $demande): self
    {
        $this->demande = $demande;

        return $this;
    }

    public function pourSujet(string $sujet): self
    {
        $this->sujet = $sujet;

        return $this;
    }

    public function getSujet(): ?string
    {
        return $this->sujet;
    }

    public function getDemande(): ?DemandeRemplacement
    {
        return $this->demande;
    }

    public function envoye(string $identifiant): void
    {
        $this->identifiant = $identifiant;
    }

    public function echoue(string $erreur): void
    {
        $this->erreur = $erreur;
    }

    /** Les états arrivent parfois dans le désordre : on ne revient jamais en arrière. */
    public function suivre(string $etat, string $erreur): void
    {
        $ordre = array_keys(self::ETATS);
        $rang = array_search($etat, $ordre, true);
        if (false === $rang || (null !== $this->etat && $rang <= array_search($this->etat, $ordre, true))) {
            return;
        }
        $this->etat = $etat;
        $this->erreur = 'failed' === $etat ? $erreur : null;
    }

    public function getEtatLisible(): string
    {
        return self::ETATS[$this->etat ?? 'sent'];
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
