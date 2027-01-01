<?php

namespace App\Entity;

use App\Planning\Status;
use App\Repository\ReceivedMessageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Message received by WhatsApp, from a known person or not, or by Telegram, from a person linked to the bot. */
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

    /** Id at Meta, which may send the same message twice. */
    #[ORM\Column(name: 'identifiant', length: 255, unique: true)]
    private string $externalId;

    /** International format; missing if the sender chose a username. */
    #[ORM\Column(name: 'numero', length: 16, nullable: true)]
    private ?string $phone;

    /** The sender's id at Meta, which stays when the number is missing. */
    #[ORM\Column(name: 'expediteur', length: 255, nullable: true)]
    private ?string $sender;

    /** Name shown by WhatsApp, chosen by the sender. */
    #[ORM\Column(name: 'nom_profil', length: 255)]
    private string $profileName;

    #[ORM\Column(name: 'texte', type: Types::TEXT)]
    private string $text;

    #[ORM\Column(name: 'envoye_le')]
    private \DateTimeImmutable $sentAt;

    /** Person::CHANNEL_WHATSAPP, CHANNEL_TELEGRAM, or CHANNEL_EMAIL for an answer given through an e-mail's link. */
    #[ORM\Column(name: 'canal', length: 10, options: ['default' => \App\Entity\Person::CHANNEL_WHATSAPP])]
    private string $channel = \App\Entity\Person::CHANNEL_WHATSAPP;

    /** Confirmation or withdrawal; null if the message was not understood. */
    #[ORM\Column(name: 'reponse', length: 20, nullable: true, enumType: Status::class)]
    private ?Status $reply = null;

    /** The Saturday the answer is about. */
    #[ORM\Column(name: 'jour', type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $day = null;

    public function __construct(string $identifier, ?\App\Entity\Person $person, ?string $number, ?string $sender, string $profileName, string $text, \DateTimeImmutable $sentAt)
    {
        $this->externalId = $identifier;
        $this->person = $person;
        $this->phone = $number;
        $this->sender = $sender;
        $this->profileName = $profileName;
        $this->text = $text;
        $this->sentAt = $sentAt;
    }

    public static function byTelegram(string $identifier, \App\Entity\Person $person, string $profileName, string $text, \DateTimeImmutable $sentAt): self
    {
        $message = new self($identifier, $person, null, null, $profileName, $text, $sentAt);
        $message->channel = \App\Entity\Person::CHANNEL_TELEGRAM;

        return $message;
    }

    /** An e-mail or Telegram button: the answer is recorded as a message from the person. */
    public static function buttonReply(string $channel, \App\Entity\Person $person, string $text, \DateTimeImmutable $sentAt): self
    {
        $message = new self(sprintf('%s:reponse:%s', $channel, bin2hex(random_bytes(12))), $person, null, null, '', $text, $sentAt);
        $message->channel = $channel;

        return $message;
    }

    public function getChannel(): string
    {
        return $this->channel;
    }

    public function understand(Status $response, \DateTimeImmutable $day): void
    {
        $this->reply = $response;
        $this->day = $day;
    }

    /** The sender was identified afterwards. */
    public function recognize(\App\Entity\Person $person): void
    {
        $this->person = $person;
    }

    public function getReply(): ?Status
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
