<?php

namespace App\Entity;

use App\Planning\Grid\Text;
use App\Planning\Phone;
use App\Repository\PersonRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: \App\Repository\PersonRepository::class)]
#[ORM\Table(name: 'personne')]
class Person
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Name as written in the Sheet, normalised (capitals). */
    #[ORM\Column(name: 'nom', length: 100, unique: true)]
    private string $name;

    /**
     * First name and surname, as the person writes them. Required when a
     * record is saved; null on a record created from the Google Sheet or a
     * message, to complete. The schedule name ($name) is taken from them (see
     * App\People\ScheduleName).
     */
    #[ORM\Column(name: 'prenom', length: 100, nullable: true)]
    private ?string $firstName = null;

    #[ORM\Column(name: 'nom_de_famille', length: 100, nullable: true)]
    private ?string $lastName = null;

    /** Other spellings met in the Sheet. @var list<string> */
    #[ORM\Column(name: 'alias', type: Types::JSON)]
    private array $alias = [];

    /** Place of worship; without a venue, the person belongs to the default venue. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'lieu_id', onDelete: 'SET NULL')]
    private ?\App\Entity\Venue $venue = null;

    /** Roles the person can hold. @var Collection<int, Role> */
    #[ORM\ManyToMany(targetEntity: Role::class)]
    #[ORM\OrderBy(['label' => 'ASC'])]
    #[ORM\JoinTable(name: 'personne_role', joinColumns: [new ORM\JoinColumn(name: 'personne_id', referencedColumnName: 'id', onDelete: 'CASCADE')], inverseJoinColumns: [new ORM\InverseJoinColumn(name: 'role_id', referencedColumnName: 'id', onDelete: 'CASCADE')])]
    private Collection $roles;

    /** Postal address: number and street, postcode, town. */
    #[ORM\Column(name: 'rue', length: 200, nullable: true)]
    private ?string $street = null;

    #[ORM\Column(name: 'code_postal', length: 10, nullable: true)]
    private ?string $postcode = null;

    #[ORM\Column(name: 'commune', length: 100, nullable: true)]
    private ?string $town = null;

    /** GPS coordinates (WGS 84), found from the address or entered; both, or neither. */
    #[ORM\Column(name: 'latitude', nullable: true)]
    private ?float $latitude = null;

    #[ORM\Column(name: 'longitude', nullable: true)]
    private ?float $longitude = null;

    /** In international format ("+33…"), for WhatsApp. */
    #[ORM\Column(name: 'telephone', length: 16, nullable: true)]
    private ?string $phone = null;

    /** Date on which the person agreed to receive WhatsApp messages. */
    #[ORM\Column(name: 'accord_whatsapp_le', nullable: true)]
    private ?\DateTimeImmutable $whatsappConsentAt = null;

    /** How the person receives the schedule's messages: CHANNEL_WHATSAPP, CHANNEL_EMAIL or CHANNEL_TELEGRAM. */
    #[ORM\Column(name: 'canal', length: 10, options: ['default' => self::CHANNEL_WHATSAPP])]
    private string $channel = self::CHANNEL_WHATSAPP;

    public const CHANNEL_WHATSAPP = 'whatsapp';
    public const CHANNEL_EMAIL = 'email';
    public const CHANNEL_TELEGRAM = 'telegram';
    public const CHANNELS = [self::CHANNEL_WHATSAPP => 'WhatsApp', self::CHANNEL_EMAIL => 'E-mail', self::CHANNEL_TELEGRAM => 'Telegram'];

    /** SHA-256 fingerprint of the token of the link where the person chooses how to receive messages. */
    #[ORM\Column(name: 'inscription_jeton', length: 64, unique: true, nullable: true)]
    private ?string $signupToken = null;

    #[ORM\Column(name: 'inscription_expire_le', nullable: true)]
    private ?\DateTimeImmutable $signupExpiresAt = null;

    /** Last invitation sent to choose their messages. */
    #[ORM\Column(name: 'invitee_le', nullable: true)]
    private ?\DateTimeImmutable $invitedAt = null;

    /** Last time the person made their choices themselves. */
    #[ORM\Column(name: 'inscrite_le', nullable: true)]
    private ?\DateTimeImmutable $signedUpAt = null;

    /** Conversation with the Telegram bot, known when the person opened it through their link. */
    #[ORM\Column(name: 'telegram_chat', length: 32, nullable: true)]
    private ?string $telegramChat = null;

    #[ORM\Column(name: 'telegram_reli_le', nullable: true)]
    private ?\DateTimeImmutable $telegramLinkedAt = null;

    /** SHA-256 fingerprint of the token of the link to sign up to the bot (the token is not kept). */
    #[ORM\Column(name: 'telegram_jeton', length: 64, unique: true, nullable: true)]
    private ?string $telegramToken = null;

    #[ORM\Column(name: 'telegram_jeton_expire_le', nullable: true)]
    private ?\DateTimeImmutable $telegramTokenExpiresAt = null;

    /** Version of the calendar link: changing it makes the old link unusable (see App\Calendar\Calendar). */
    #[ORM\Column(name: 'agenda_version', options: ['default' => 1])]
    private int $calendarVersion = 1;

    #[ORM\Column(name: 'creee_le')]
    private \DateTimeImmutable $createdAt;

    /**
     * For an admin: the department whose positions they fill; null: super admin.
     * No "SET NULL": deleting a department must not make anyone a super admin.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'departement_id', onDelete: 'RESTRICT')]
    private ?\App\Entity\Department $department = null;

    /** Member of the admin group: can log in to germ. */
    #[ORM\Column(name: 'admin', options: ['default' => false])]
    private bool $admin = false;

    /** Identifiant de connexion, en minuscules. */
    #[ORM\Column(name: 'email', length: 180, unique: true, nullable: true)]
    private ?string $email = null;

    /**
     * Language of their e-mails (fr, en, de, es, pt), kept when the person uses
     * their personal pages or chosen on their record; null: French.
     */
    #[ORM\Column(name: 'langue', length: 5, nullable: true)]
    private ?string $language = null;

    /** Password hash (never the password itself). */
    #[ORM\Column(name: 'mot_de_passe', nullable: true)]
    private ?string $password = null;

    public function __construct(string $name)
    {
        $this->name = Text::name($name);
        $this->roles = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLanguage(): ?string
    {
        return $this->language;
    }

    /** A language that is not offered is ignored. */
    public function setLanguage(?string $language): void
    {
        if (null === $language || \App\Language\Languages::isOffered($language)) {
            $this->language = $language;
        }
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** The first name, or failing that the schedule name, to address the person ("Bonjour Léa"). */
    public function getFirstName(): string
    {
        return $this->firstName ?? mb_convert_case($this->name, \MB_CASE_TITLE);
    }

    /** The first name entered, null if it is still missing. */
    public function getEnteredFirstName(): ?string
    {
        return $this->firstName;
    }

    public function getLastName(): ?string
    {
        return $this->lastName;
    }

    /** "Léa Durand", or the schedule name as long as the record is not completed. */
    public function getFullName(): string
    {
        return $this->isIdentified() ? $this->firstName.' '.$this->lastName : mb_convert_case($this->name, \MB_CASE_TITLE);
    }

    /** The first name and surname are filled in. */
    public function isIdentified(): bool
    {
        return null !== $this->firstName && null !== $this->lastName;
    }

    public function identify(string $firstName, string $lastName): void
    {
        $this->firstName = self::clean($firstName);
        $this->lastName = self::clean($lastName);
    }

    private static function clean(string $text): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        // All lower case or all capitals: "Léa", "Durand". Mixed case is kept ("de La Fontaine").
        if (\in_array($text, [mb_strtolower($text), mb_strtoupper($text)], true)) {
            $text = mb_convert_case($text, \MB_CASE_TITLE);
        }

        return '' === $text ? null : mb_substr($text, 0, 100);
    }

    /** The old name stays recognised: it may still be in the Sheet. */
    public function rename(string $name): void
    {
        $old = $this->name;
        $this->name = Text::name($name);
        $this->setAlias($this->alias);
        if (!$this->answersTo($old)) {
            $this->alias[] = $old;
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
            $this->addAlias($a);
        }
    }

    public function addAlias(string $alias): void
    {
        $alias = Text::name($alias);
        if ($alias !== $this->name && !\in_array($alias, $this->alias, true)) {
            $this->alias[] = $alias;
        }
    }

    /**
     * Does the name match this person? Accents do not count ("Célestin" and
     * "Celestin"), as in MySQL's comparisons.
     */
    public function answersTo(string $name): bool
    {
        $key = Text::key($name);
        foreach ([$this->name, ...$this->alias] as $knownOne) {
            if (Text::key($knownOne) === $key) {
                return true;
            }
        }

        return false;
    }

    /** @return list<Role> */
    public function getRoles(): array
    {
        return array_values($this->roles->toArray());
    }

    public function hasRole(Role $role): bool
    {
        return $this->roles->contains($role);
    }

    /** Has the role of this position (whatever its venue). */
    public function canTakeDuty(\App\Entity\Duty $duty): bool
    {
        return $this->hasRole($duty->getRole());
    }

    public function getVenue(): ?\App\Entity\Venue
    {
        return $this->venue;
    }

    public function setVenue(?\App\Entity\Venue $venue): void
    {
        $this->venue = $venue;
    }

    public function belongsToVenue(\App\Entity\Venue $venue): bool
    {
        return null === $this->venue ? $venue->isDefault() : $this->venue === $venue;
    }

    /** Can be offered this position: they have its role, and it is a position of their venue. */
    public function canHold(\App\Entity\Duty $duty): bool
    {
        return $this->canTakeDuty($duty) && $this->belongsToVenue($duty->getEvent()->getVenue());
    }

    public function addRole(Role $role): void
    {
        if (!$this->roles->contains($role)) {
            $this->roles->add($role);
        }
    }

    /** Gives them the role of this position. */
    public function addDuty(\App\Entity\Duty $duty): void
    {
        $this->addRole($duty->getRole());
    }

    /** @param list<Role> $roles */
    public function setRoles(array $roles): void
    {
        foreach ($this->getRoles() as $role) {
            if (!\in_array($role, $roles, true)) {
                $this->roles->removeElement($role);
            }
        }
        array_map($this->addRole(...), $roles);
    }

    public function getStreet(): ?string
    {
        return $this->street;
    }

    public function getPostcode(): ?string
    {
        return $this->postcode;
    }

    public function getTown(): ?string
    {
        return $this->town;
    }

    /** The address on one line ("2 place Royale, 44000 Nantes"), or null without an address. */
    public function getAddress(): ?string
    {
        $city = trim(($this->postcode ?? '').' '.($this->town ?? ''));
        $address = implode(', ', array_filter([$this->street, $city], fn ($part) => null !== $part && '' !== $part));

        return '' === $address ? null : $address;
    }

    public function setAddress(?string $street, ?string $postcode, ?string $town): void
    {
        $own = static function (?string $text, int $length): ?string {
            $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text));

            return '' === $text ? null : mb_substr($text, 0, $length);
        };
        $this->street = $own($street, 200);
        $this->postcode = null === ($zip = $own($postcode, 10)) ? null : mb_strtoupper($zip);
        $this->town = $own($town, 100);
    }

    public function getLatitude(): ?float
    {
        return $this->latitude;
    }

    public function getLongitude(): ?float
    {
        return $this->longitude;
    }

    public function hasCoordinates(): bool
    {
        return null !== $this->latitude && null !== $this->longitude;
    }

    /** Both coordinates, or neither (null). */
    public function locate(?float $latitude, ?float $longitude): void
    {
        if (null === $latitude || null === $longitude) {
            $this->latitude = $this->longitude = null;

            return;
        }
        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            throw new \InvalidArgumentException('Coordonnées hors limites.');
        }
        // Six decimals: about ten centimetres, plenty.
        $this->latitude = round($latitude, 6);
        $this->longitude = round($longitude, 6);
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function getReadablePhone(): ?string
    {
        return null === $this->phone ? null : Phone::readable($this->phone);
    }

    /** @param ?string $phone number passed through Phone::normalize() */
    public function setPhone(?string $phone): void
    {
        $this->phone = $phone;
    }

    public function getWhatsappConsentAt(): ?\DateTimeImmutable
    {
        return $this->whatsappConsentAt;
    }

    public function giveWhatsappConsent(bool $consent): void
    {
        $this->whatsappConsentAt = $consent ? $this->whatsappConsentAt ?? new \DateTimeImmutable() : null;
    }

    public function getChannel(): string
    {
        return $this->channel;
    }

    public function chooseChannel(string $channel): void
    {
        $this->channel = isset(self::CHANNELS[$channel]) ? $channel : self::CHANNEL_WHATSAPP;
    }

    public function receivesByEmail(): bool
    {
        return self::CHANNEL_EMAIL === $this->channel;
    }

    public function receivesByTelegram(): bool
    {
        return self::CHANNEL_TELEGRAM === $this->channel;
    }

    /**
     * New link to choose their messages, valid for SIGNUP_DURATION; the old one no longer works.
     *
     * @return string the token, to put in the link
     */
    public function inviteToChoose(\DateTimeImmutable $now): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->signupToken = hash('sha256', $token);
        $this->signupExpiresAt = $now->modify(self::SIGNUP_DURATION);
        $this->invitedAt = $now;

        return $token;
    }

    public const SIGNUP_DURATION = '+30 days';

    public function signupValid(\DateTimeImmutable $now): bool
    {
        return null !== $this->signupExpiresAt && $now < $this->signupExpiresAt;
    }

    public function getSignupExpiresAt(): ?\DateTimeImmutable
    {
        return $this->signupExpiresAt;
    }

    public function getInvitedAt(): ?\DateTimeImmutable
    {
        return $this->invitedAt;
    }

    public function getSignedUpAt(): ?\DateTimeImmutable
    {
        return $this->signedUpAt;
    }

    public function recordSignup(\DateTimeImmutable $now): void
    {
        $this->signedUpAt = $now;
    }

    public function getTelegramChat(): ?string
    {
        return $this->telegramChat;
    }

    public function getTelegramLinkedAt(): ?\DateTimeImmutable
    {
        return $this->telegramLinkedAt;
    }

    public function getCalendarVersion(): int
    {
        return $this->calendarVersion;
    }

    /** The old calendar link, perhaps passed on, no longer works. */
    public function renewCalendar(): void
    {
        ++$this->calendarVersion;
    }

    /**
     * New link to sign up to the bot, valid for 30 days; the old one no longer works.
     *
     * @return string the token, to put in the link
     */
    public function createTelegramToken(\DateTimeImmutable $now): string
    {
        // Telegram only accepts letters, digits, - and _ (64 at most) after "start=".
        $token = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $this->telegramToken = hash('sha256', $token);
        $this->telegramTokenExpiresAt = $now->modify('+30 days');

        return $token;
    }

    public function telegramTokenValid(string $token, \DateTimeImmutable $now): bool
    {
        return null !== $this->telegramToken && hash_equals($this->telegramToken, hash('sha256', $token))
            && null !== $this->telegramTokenExpiresAt && $now < $this->telegramTokenExpiresAt;
    }

    /** The person opened the bot through their link: the link will not be used again. */
    public function linkTelegram(string $chat, \DateTimeImmutable $now): void
    {
        $this->telegramChat = $chat;
        $this->telegramLinkedAt = $now;
        $this->telegramToken = $this->telegramTokenExpiresAt = null;
    }

    public function unlinkTelegram(): void
    {
        $this->telegramChat = $this->telegramLinkedAt = null;
    }

    /** Opens a conversation with the person, in WhatsApp or WhatsApp Web. */
    public function getWhatsappAddress(): ?string
    {
        return null === $this->phone ? null : 'https://wa.me/'.ltrim($this->phone, '+');
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getDepartment(): ?\App\Entity\Department
    {
        return $this->department;
    }

    public function setDepartment(?\App\Entity\Department $department): void
    {
        $this->department = $department;
    }

    /** Admin without a department: the whole tool. */
    public function isSuperAdmin(): bool
    {
        return $this->admin && null === $this->department;
    }

    public function isAdmin(): bool
    {
        return $this->admin;
    }

    /** Leaving the admin group erases the password. */
    public function setAdmin(bool $admin): void
    {
        $this->admin = $admin;
        if (!$admin) {
            $this->password = null;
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

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function hasPassword(): bool
    {
        return null !== $this->password;
    }

    public function setPassword(?string $fingerprint): void
    {
        $this->password = $fingerprint;
    }

    /** Can log in: admin, with an e-mail and a password. */
    public function canLogIn(): bool
    {
        return $this->admin && null !== $this->email && null !== $this->password;
    }
}
