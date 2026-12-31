<?php

namespace App\Entity;

use App\Planning\Statut;
use App\Repository\ReceivedMessageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Message reçu par WhatsApp, d'une personne connue ou non, ou par Telegram, d'une personne reliée au bot. */
#[ORM\Entity(repositoryClass: \App\Repository\ReceivedMessageRepository::class)]
#[ORM\Table(name: 'message_recu')]
class ReceivedMessage
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'personne_id', onDelete: 'CASCADE')]
    private ?\App\Entity\Person $person;

    /** Identifiant chez Meta, qui peut envoyer deux fois le même message. */
    #[ORM\Column(name: 'identifiant', length: 255, unique: true)]
    private string $externalId;

    /** Format international ; absent si l'expéditeur a choisi un nom d'utilisateur. */
    #[ORM\Column(name: 'numero', length: 16, nullable: true)]
    private ?string $phone;

    /** Identifiant de l'expéditeur chez Meta, qui reste quand le numéro manque. */
    #[ORM\Column(name: 'expediteur', length: 255, nullable: true)]
    private ?string $sender;

    /** Nom affiché par WhatsApp, choisi par l'expéditeur. */
    #[ORM\Column(name: 'nom_profil', length: 255)]
    private string $profileName;

    #[ORM\Column(name: 'texte', type: Types::TEXT)]
    private string $text;

    #[ORM\Column(name: 'envoye_le')]
    private \DateTimeImmutable $sentAt;

    /** Personne::CANAL_WHATSAPP, CANAL_TELEGRAM, ou CANAL_EMAIL pour une réponse donnée par le lien d'un e-mail. */
    #[ORM\Column(name: 'canal', length: 10, options: ['default' => \App\Entity\Person::CHANNEL_WHATSAPP])]
    private string $channel = \App\Entity\Person::CHANNEL_WHATSAPP;

    /** Confirmation ou désistement ; null si le message n'a pas été compris. */
    #[ORM\Column(name: 'reponse', length: 20, nullable: true, enumType: Statut::class)]
    private ?Statut $reply = null;

    /** Le samedi dont parle la réponse. */
    #[ORM\Column(name: 'jour', type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $day = null;

    public function __construct(string $identifiant, ?\App\Entity\Person $personne, ?string $numero, ?string $expediteur, string $nomProfil, string $texte, \DateTimeImmutable $envoyeLe)
    {
        $this->externalId = $identifiant;
        $this->person = $personne;
        $this->phone = $numero;
        $this->sender = $expediteur;
        $this->profileName = $nomProfil;
        $this->text = $texte;
        $this->sentAt = $envoyeLe;
    }

    public static function byTelegram(string $identifiant, \App\Entity\Person $personne, string $nomProfil, string $texte, \DateTimeImmutable $envoyeLe): self
    {
        $message = new self($identifiant, $personne, null, null, $nomProfil, $texte, $envoyeLe);
        $message->channel = \App\Entity\Person::CHANNEL_TELEGRAM;

        return $message;
    }

    /** Un bouton d'e-mail ou de Telegram : la réponse est enregistrée comme un message de la personne. */
    public static function buttonReply(string $canal, \App\Entity\Person $personne, string $texte, \DateTimeImmutable $envoyeLe): self
    {
        $message = new self(sprintf('%s:reponse:%s', $canal, bin2hex(random_bytes(12))), $personne, null, null, '', $texte, $envoyeLe);
        $message->channel = $canal;

        return $message;
    }

    public function getChannel(): string
    {
        return $this->channel;
    }

    public function understand(Statut $reponse, \DateTimeImmutable $jour): void
    {
        $this->reply = $reponse;
        $this->day = $jour;
    }

    /** L'expéditeur a été identifié après coup. */
    public function recognize(\App\Entity\Person $personne): void
    {
        $this->person = $personne;
    }

    public function getReply(): ?Statut
    {
        return $this->reply;
    }

    public function getDay(): ?\DateTimeImmutable
    {
        return $this->day;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getExternalId(): string
    {
        return $this->externalId;
    }

    public function getPerson(): ?\App\Entity\Person
    {
        return $this->person;
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function getSender(): ?string
    {
        return $this->sender;
    }

    public function getProfileName(): string
    {
        return $this->profileName;
    }

    public function getText(): string
    {
        return $this->text;
    }

    public function getSentAt(): \DateTimeImmutable
    {
        return $this->sentAt;
    }
}
