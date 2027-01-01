<?php

namespace App\Entity;

use App\Repository\SentMessageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Log of the messages sent, or refused, to a person for a Saturday, by WhatsApp, e-mail or Telegram. */
#[ORM\Entity(repositoryClass: \App\Repository\SentMessageRepository::class)]
#[ORM\Table(name: 'sent_message')]
class SentMessage
{
    /** States announced by Meta, from the least to the most advanced. */
    private const STATES = ['sent' => 'envoyé', 'failed' => 'non remis', 'delivered' => 'remis', 'read' => 'lu'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'person_id', nullable: false, onDelete: 'CASCADE')]
    private \App\Entity\Person $person;

    #[ORM\Column(name: 'date', type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $date;

    #[ORM\Column(name: 'text', type: Types::TEXT)]
    private string $text;

    /** Id at Meta, to follow the message's delivery. */
    #[ORM\Column(name: 'external_id', length: 255, nullable: true)]
    private ?string $externalId = null;

    #[ORM\Column(name: 'error', type: Types::TEXT, nullable: true)]
    private ?string $error = null;

    /** Last known state; null as long as Meta has announced nothing. */
    #[ORM\Column(name: 'state', length: 16, nullable: true)]
    private ?string $state = null;

    #[ORM\Column(name: 'created_at')]
    private \DateTimeImmutable $createdAt;

    /** The replacement request this message carries, if it carries one. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'request_id', nullable: true, onDelete: 'SET NULL')]
    private ?\App\Entity\ReplacementRequest $request = null;

    /** Something other than a service reminder, for instance SUBJECT_AVAILABILITY. */
    #[ORM\Column(name: 'subject', length: 20, nullable: true)]
    private ?string $subject = null;

    /** Person::CHANNEL_WHATSAPP, CHANNEL_EMAIL or CHANNEL_TELEGRAM. */
    #[ORM\Column(name: 'channel', length: 10, options: ['default' => \App\Entity\Person::CHANNEL_WHATSAPP])]
    private string $channel = \App\Entity\Person::CHANNEL_WHATSAPP;

    /** SHA-256 fingerprint of the token for the answers of an e-mail or a Telegram message (the token is not kept). */
    #[ORM\Column(name: 'reply_token', length: 64, unique: true, nullable: true)]
    private ?string $replyToken = null;

    public const SUBJECT_AVAILABILITY = 'disponibilites';
    /** The quarter's services, sent 15 days ahead. */
    public const SUBJECT_SERVICES = 'services';
    /** A colleague offers an exchange of services. */
    public const SUBJECT_SWAP = 'echange';
    /** The thanks at the end of a quarter. */
    public const SUBJECT_THANKS = 'merci';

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

    /** The text actually sent: in the person's language, or the one WhatsApp had. */
    public function rewrite(string $text): void
    {
        $this->text = $text;
    }

    public function sent(string $identifier): void
    {
        $this->externalId = $identifier;
    }

    public function failed(string $error): void
    {
        $this->error = $error;
    }

    /** States sometimes arrive out of order: it never goes backwards. */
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

    /** Sent by e-mail or by Telegram, with answers protected by this token. */
    public function byChannel(string $channel, string $token): void
    {
        $this->channel = $channel;
        $this->replyToken = hash('sha256', $token);
    }

    /** A service reminder (neither availability, nor services, nor a replacement request). */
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
