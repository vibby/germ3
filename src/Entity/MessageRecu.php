<?php

namespace App\Entity;

use App\Planning\Statut;
use App\Repository\MessageRecuRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Message reçu par WhatsApp, d'une personne connue ou non, ou par Telegram, d'une personne reliée au bot. */
#[ORM\Entity(repositoryClass: MessageRecuRepository::class)]
class MessageRecu
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?Personne $personne;

    /** Identifiant chez Meta, qui peut envoyer deux fois le même message. */
    #[ORM\Column(length: 255, unique: true)]
    private string $identifiant;

    /** Format international ; absent si l'expéditeur a choisi un nom d'utilisateur. */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $numero;

    /** Identifiant de l'expéditeur chez Meta, qui reste quand le numéro manque. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $expediteur;

    /** Nom affiché par WhatsApp, choisi par l'expéditeur. */
    #[ORM\Column(length: 255)]
    private string $nomProfil;

    #[ORM\Column(type: Types::TEXT)]
    private string $texte;

    #[ORM\Column]
    private \DateTimeImmutable $envoyeLe;

    /** Personne::CANAL_WHATSAPP, CANAL_TELEGRAM, ou CANAL_EMAIL pour une réponse donnée par le lien d'un e-mail. */
    #[ORM\Column(length: 10, options: ['default' => Personne::CANAL_WHATSAPP])]
    private string $canal = Personne::CANAL_WHATSAPP;

    /** Confirmation ou désistement ; null si le message n'a pas été compris. */
    #[ORM\Column(length: 20, nullable: true, enumType: Statut::class)]
    private ?Statut $reponse = null;

    /** Le samedi dont parle la réponse. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $jour = null;

    public function __construct(string $identifiant, ?Personne $personne, ?string $numero, ?string $expediteur, string $nomProfil, string $texte, \DateTimeImmutable $envoyeLe)
    {
        $this->identifiant = $identifiant;
        $this->personne = $personne;
        $this->numero = $numero;
        $this->expediteur = $expediteur;
        $this->nomProfil = $nomProfil;
        $this->texte = $texte;
        $this->envoyeLe = $envoyeLe;
    }

    public static function parTelegram(string $identifiant, Personne $personne, string $nomProfil, string $texte, \DateTimeImmutable $envoyeLe): self
    {
        $message = new self($identifiant, $personne, null, null, $nomProfil, $texte, $envoyeLe);
        $message->canal = Personne::CANAL_TELEGRAM;

        return $message;
    }

    /** Un bouton d'e-mail ou de Telegram : la réponse est enregistrée comme un message de la personne. */
    public static function reponseParBouton(string $canal, Personne $personne, string $texte, \DateTimeImmutable $envoyeLe): self
    {
        $message = new self(sprintf('%s:reponse:%s', $canal, bin2hex(random_bytes(12))), $personne, null, null, '', $texte, $envoyeLe);
        $message->canal = $canal;

        return $message;
    }

    public function getCanal(): string
    {
        return $this->canal;
    }

    public function comprendre(Statut $reponse, \DateTimeImmutable $jour): void
    {
        $this->reponse = $reponse;
        $this->jour = $jour;
    }

    /** L'expéditeur a été identifié après coup. */
    public function reconnaitre(Personne $personne): void
    {
        $this->personne = $personne;
    }

    public function getReponse(): ?Statut
    {
        return $this->reponse;
    }

    public function getJour(): ?\DateTimeImmutable
    {
        return $this->jour;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getIdentifiant(): string
    {
        return $this->identifiant;
    }

    public function getPersonne(): ?Personne
    {
        return $this->personne;
    }

    public function getNumero(): ?string
    {
        return $this->numero;
    }

    public function getExpediteur(): ?string
    {
        return $this->expediteur;
    }

    public function getNomProfil(): string
    {
        return $this->nomProfil;
    }

    public function getTexte(): string
    {
        return $this->texte;
    }

    public function getEnvoyeLe(): \DateTimeImmutable
    {
        return $this->envoyeLe;
    }
}
