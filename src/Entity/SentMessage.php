<?php

namespace App\Entity;

use App\Repository\SentMessageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Journal des messages envoyés, ou refusés, à une personne pour un samedi, par WhatsApp, e-mail ou Telegram. */
#[ORM\Entity(repositoryClass: \App\Repository\SentMessageRepository::class)]
#[ORM\Table(name: 'message_whatsapp')]
class SentMessage
{
    /** États annoncés par Meta, du moins au plus avancé. */
    private const STATES = ['sent' => 'envoyé', 'failed' => 'non remis', 'delivered' => 'remis', 'read' => 'lu'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'personne_id', nullable: false, onDelete: 'CASCADE')]
    private \App\Entity\Person $person;

    #[ORM\Column(name: 'date', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $date;

    #[ORM\Column(name: 'texte', type: Types::TEXT)]
    private string $text;

    /** Identifiant chez Meta, pour suivre la remise du message. */
    #[ORM\Column(name: 'identifiant', length: 255, nullable: true)]
    private ?string $externalId = null;

    #[ORM\Column(name: 'erreur', type: Types::TEXT, nullable: true)]
    private ?string $error = null;

    /** Dernier état connu ; null tant que Meta n'a rien annoncé. */
    #[ORM\Column(name: 'etat', length: 16, nullable: true)]
    private ?string $state = null;

    #[ORM\Column(name: 'cree_le')]
    private \DateTimeImmutable $createdAt;

    /** La demande de remplacement que porte ce message, s'il en porte une. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'demande_id', nullable: true, onDelete: 'SET NULL')]
    private ?\App\Entity\ReplacementRequest $request = null;

    /** Autre chose qu'un rappel de service, par exemple SUJET_DISPONIBILITES. */
    #[ORM\Column(name: 'sujet', length: 20, nullable: true)]
    private ?string $subject = null;

    /** Personne::CANAL_WHATSAPP, CANAL_EMAIL ou CANAL_TELEGRAM. */
    #[ORM\Column(name: 'canal', length: 10, options: ['default' => \App\Entity\Person::CHANNEL_WHATSAPP])]
    private string $channel = \App\Entity\Person::CHANNEL_WHATSAPP;

    /** Empreinte SHA-256 du jeton des réponses d'un e-mail ou d'un message Telegram (le jeton n'est pas gardé). */
    #[ORM\Column(name: 'jeton_reponse', length: 64, unique: true, nullable: true)]
    private ?string $replyToken = null;

    public const SUBJECT_AVAILABILITY = 'disponibilites';
    /** Les services du trimestre, envoyés à J-15. */
    public const SUBJECT_SERVICES = 'services';

    public function __construct(\App\Entity\Person $person, \DateTimeImmutable $date, string $text, ?\DateTimeImmutable $createdAt = null)
    {
        $this->person = $person;
        $this->date = $date;
        $this->text = $text;
        $this->createdAt = $createdAt ?? new \DateTimeImmutable();
    }

    public function forRequest(\App\Entity\ReplacementRequest $request): self
    {
        $this->request = $request;

        return $this;
    }

    public function forSubject(string $topic): self
    {
        $this->subject = $topic;

        return $this;
    }

    public function getSubject(): ?string
    {
        return $this->subject;
    }

    public function getRequest(): ?\App\Entity\ReplacementRequest
    {
        return $this->request;
    }

    public function sent(string $identifier): void
    {
        $this->externalId = $identifier;
    }

    public function failed(string $error): void
    {
        $this->error = $error;
    }

    /** Les états arrivent parfois dans le désordre : on ne revient jamais en arrière. */
    public function track(string $state, string $error): void
    {
        $order = array_keys(self::STATES);
        $rank = array_search($state, $order, true);
        if (false === $rank || (null !== $this->state && $rank <= array_search($this->state, $order, true))) {
            return;
        }
        $this->state = $state;
        $this->error = 'failed' === $state ? $error : null;
    }

    public function getReadableState(): string
    {
        return match ($this->channel) {
            \App\Entity\Person::CHANNEL_EMAIL => 'envoyé par e-mail',
            \App\Entity\Person::CHANNEL_TELEGRAM => 'envoyé par Telegram',
            default => self::STATES[$this->state ?? 'sent'],
        };
    }

    public function getChannel(): string
    {
        return $this->channel;
    }

    /** Envoyé par e-mail ou par Telegram, avec des réponses protégées par ce jeton. */
    public function byChannel(string $channel, string $token): void
    {
        $this->channel = $channel;
        $this->replyToken = hash('sha256', $token);
    }

    /** Un rappel de service (ni disponibilités, ni services, ni demande de remplacement). */
    public function isReminder(): bool
    {
        return null === $this->subject && null === $this->request;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPerson(): \App\Entity\Person
    {
        return $this->person;
    }

    public function getDate(): \DateTimeImmutable
    {
        return $this->date;
    }

    public function getText(): string
    {
        return $this->text;
    }

    public function getExternalId(): ?string
    {
        return $this->externalId;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
