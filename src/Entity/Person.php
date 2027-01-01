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

    /** Nom tel qu'il s'écrit dans le Sheet, normalisé (majuscules). */
    #[ORM\Column(name: 'nom', length: 100, unique: true)]
    private string $name;

    /**
     * Prénom et nom de famille, tels que la personne les écrit. Obligatoires
     * à l'enregistrement d'une fiche ; null sur une fiche créée d'après le
     * Google Sheet ou un message, à compléter. Le nom du planning ($name) en
     * est tiré (voir App\People\ScheduleName).
     */
    #[ORM\Column(name: 'prenom', length: 100, nullable: true)]
    private ?string $firstName = null;

    #[ORM\Column(name: 'nom_de_famille', length: 100, nullable: true)]
    private ?string $lastName = null;

    /** Autres orthographes rencontrées dans le Sheet. @var list<string> */
    #[ORM\Column(name: 'alias', type: Types::JSON)]
    private array $alias = [];

    /** Lieu de culte ; sans lieu, la personne est du lieu par défaut. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'lieu_id', onDelete: 'SET NULL')]
    private ?\App\Entity\Venue $venue = null;

    /** Rôles que la personne peut tenir. @var Collection<int, Role> */
    #[ORM\ManyToMany(targetEntity: Role::class)]
    #[ORM\OrderBy(['label' => 'ASC'])]
    #[ORM\JoinTable(name: 'personne_role', joinColumns: [new ORM\JoinColumn(name: 'personne_id', referencedColumnName: 'id', onDelete: 'CASCADE')], inverseJoinColumns: [new ORM\InverseJoinColumn(name: 'role_id', referencedColumnName: 'id', onDelete: 'CASCADE')])]
    private Collection $roles;

    /** Adresse postale : numéro et rue, code postal, commune. */
    #[ORM\Column(name: 'rue', length: 200, nullable: true)]
    private ?string $street = null;

    #[ORM\Column(name: 'code_postal', length: 10, nullable: true)]
    private ?string $postcode = null;

    #[ORM\Column(name: 'commune', length: 100, nullable: true)]
    private ?string $town = null;

    /** Coordonnées GPS (WGS 84), trouvées depuis l'adresse ou saisies ; les deux, ou aucune. */
    #[ORM\Column(name: 'latitude', nullable: true)]
    private ?float $latitude = null;

    #[ORM\Column(name: 'longitude', nullable: true)]
    private ?float $longitude = null;

    /** Au format international (« +33… »), pour WhatsApp. */
    #[ORM\Column(name: 'telephone', length: 16, nullable: true)]
    private ?string $phone = null;

    /** Date à laquelle la personne a accepté de recevoir des messages WhatsApp. */
    #[ORM\Column(name: 'accord_whatsapp_le', nullable: true)]
    private ?\DateTimeImmutable $whatsappConsentAt = null;

    /** Par où la personne reçoit les messages du planning : CANAL_WHATSAPP, CANAL_EMAIL ou CANAL_TELEGRAM. */
    #[ORM\Column(name: 'canal', length: 10, options: ['default' => self::CHANNEL_WHATSAPP])]
    private string $channel = self::CHANNEL_WHATSAPP;

    public const CHANNEL_WHATSAPP = 'whatsapp';
    public const CHANNEL_EMAIL = 'email';
    public const CHANNEL_TELEGRAM = 'telegram';
    public const CHANNELS = [self::CHANNEL_WHATSAPP => 'WhatsApp', self::CHANNEL_EMAIL => 'E-mail', self::CHANNEL_TELEGRAM => 'Telegram'];

    /** Empreinte SHA-256 du jeton du lien où la personne choisit comment recevoir les messages. */
    #[ORM\Column(name: 'inscription_jeton', length: 64, unique: true, nullable: true)]
    private ?string $signupToken = null;

    #[ORM\Column(name: 'inscription_expire_le', nullable: true)]
    private ?\DateTimeImmutable $signupExpiresAt = null;

    /** Dernière invitation envoyée à choisir ses messages. */
    #[ORM\Column(name: 'invitee_le', nullable: true)]
    private ?\DateTimeImmutable $invitedAt = null;

    /** Dernière fois que la personne a fait ses choix elle-même. */
    #[ORM\Column(name: 'inscrite_le', nullable: true)]
    private ?\DateTimeImmutable $signedUpAt = null;

    /** Conversation avec le bot Telegram, connue quand la personne l'a ouvert par son lien. */
    #[ORM\Column(name: 'telegram_chat', length: 32, nullable: true)]
    private ?string $telegramChat = null;

    #[ORM\Column(name: 'telegram_reli_le', nullable: true)]
    private ?\DateTimeImmutable $telegramLinkedAt = null;

    /** Empreinte SHA-256 du jeton du lien d'inscription au bot (le jeton n'est pas gardé). */
    #[ORM\Column(name: 'telegram_jeton', length: 64, unique: true, nullable: true)]
    private ?string $telegramToken = null;

    #[ORM\Column(name: 'telegram_jeton_expire_le', nullable: true)]
    private ?\DateTimeImmutable $telegramTokenExpiresAt = null;

    /** Version du lien d'agenda : le changer rend l'ancien lien inutilisable (voir App\Calendar\Calendar). */
    #[ORM\Column(name: 'agenda_version', options: ['default' => 1])]
    private int $calendarVersion = 1;

    #[ORM\Column(name: 'creee_le')]
    private \DateTimeImmutable $createdAt;

    /**
     * Pour un admin : le département dont il remplit les postes ; null : super admin.
     * Pas de « SET NULL » : supprimer un département ne doit faire de personne un super admin.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'departement_id', onDelete: 'RESTRICT')]
    private ?\App\Entity\Department $department = null;

    /** Membre du groupe admin : peut se connecter à germ. */
    #[ORM\Column(name: 'admin', options: ['default' => false])]
    private bool $admin = false;

    /** Identifiant de connexion, en minuscules. */
    #[ORM\Column(name: 'email', length: 180, unique: true, nullable: true)]
    private ?string $email = null;

    /**
     * Langue de ses e-mails (fr, en, de, es, pt), retenue quand la personne se
     * sert de ses pages personnelles ou choisie sur sa fiche ; null : français.
     */
    #[ORM\Column(name: 'langue', length: 5, nullable: true)]
    private ?string $language = null;

    /** Empreinte du mot de passe (jamais le mot de passe lui-même). */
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

    /** Une langue qui n'est pas proposée est ignorée. */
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

    /** Le prénom, ou à défaut le nom du planning, pour s'adresser à la personne (« Bonjour Léa »). */
    public function getFirstName(): string
    {
        return $this->firstName ?? mb_convert_case($this->name, \MB_CASE_TITLE);
    }

    /** Le prénom saisi, null s'il manque encore. */
    public function getEnteredFirstName(): ?string
    {
        return $this->firstName;
    }

    public function getLastName(): ?string
    {
        return $this->lastName;
    }

    /** « Léa Durand », ou le nom du planning tant que la fiche n'est pas complétée. */
    public function getFullName(): string
    {
        return $this->isIdentified() ? $this->firstName.' '.$this->lastName : mb_convert_case($this->name, \MB_CASE_TITLE);
    }

    /** Le prénom et le nom de famille sont renseignés. */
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
        // Tout en minuscules ou tout en majuscules : « Léa », « Durand ». Une casse mêlée est gardée (« de La Fontaine »).
        if (\in_array($text, [mb_strtolower($text), mb_strtoupper($text)], true)) {
            $text = mb_convert_case($text, \MB_CASE_TITLE);
        }

        return '' === $text ? null : mb_substr($text, 0, 100);
    }

    /** L'ancien nom reste reconnu : il est peut-être encore dans le Sheet. */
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
     * Le nom correspond-il à cette personne ? Les accents ne comptent pas
     * (« Célestin » et « Celestin »), comme dans les comparaisons de MySQL.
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

    /** A le rôle de ce poste (quel que soit son lieu). */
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

    /** Peut être proposée à ce poste : elle en a le rôle, et c'est un poste de son lieu. */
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

    /** Lui donne le rôle de ce poste. */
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

    /** L'adresse sur une ligne (« 2 place Royale, 44000 Nantes »), ou null sans adresse. */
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

    /** Les deux coordonnées, ou aucune (null). */
    public function locate(?float $latitude, ?float $longitude): void
    {
        if (null === $latitude || null === $longitude) {
            $this->latitude = $this->longitude = null;

            return;
        }
        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            throw new \InvalidArgumentException('Coordonnées hors limites.');
        }
        // Six décimales : une dizaine de centimètres, bien assez.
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

    /** @param ?string $phone numéro passé par Phone::normalize() */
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
     * Nouveau lien pour choisir ses messages, valable DUREE_INSCRIPTION ; l'ancien ne marche plus.
     *
     * @return string le jeton, à mettre dans le lien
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

    /** L'ancien lien d'agenda, peut-être transmis, ne marche plus. */
    public function renewCalendar(): void
    {
        ++$this->calendarVersion;
    }

    /**
     * Nouveau lien d'inscription au bot, valable 30 jours ; l'ancien ne marche plus.
     *
     * @return string le jeton, à mettre dans le lien
     */
    public function createTelegramToken(\DateTimeImmutable $now): string
    {
        // Telegram n'accepte que lettres, chiffres, - et _ (64 au plus) après « start= ».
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

    /** La personne a ouvert le bot par son lien : le lien ne resservira pas. */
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

    /** Ouvre une conversation avec la personne, dans WhatsApp ou WhatsApp Web. */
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

    /** Admin sans département : tout l'outil. */
    public function isSuperAdmin(): bool
    {
        return $this->admin && null === $this->department;
    }

    public function isAdmin(): bool
    {
        return $this->admin;
    }

    /** Sortir du groupe admin efface le mot de passe. */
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

    /** Peut se connecter : admin, avec un e-mail et un mot de passe. */
    public function canLogIn(): bool
    {
        return $this->admin && null !== $this->email && null !== $this->password;
    }
}
