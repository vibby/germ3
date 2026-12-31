<?php

namespace App\Entity;

use App\Planning\Grille\Texte;
use App\Planning\Telephone;
use App\Repository\PersonneRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: PersonneRepository::class)]
class Personne
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Nom tel qu'il s'écrit dans le Sheet, normalisé (majuscules). */
    #[ORM\Column(length: 100, unique: true)]
    private string $nom;

    /**
     * Prénom et nom de famille, tels que la personne les écrit. Obligatoires
     * à l'enregistrement d'une fiche ; null sur une fiche créée d'après le
     * Google Sheet ou un message, à compléter. Le nom du planning ($nom) en
     * est tiré (voir App\Personnes\NomDuPlanning).
     */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $prenom = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $nomDeFamille = null;

    /** Autres orthographes rencontrées dans le Sheet. @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $alias = [];

    /** Lieu de culte ; sans lieu, la personne est du lieu par défaut. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Lieu $lieu = null;

    /** Rôles que la personne peut tenir. @var Collection<int, Role> */
    #[ORM\ManyToMany(targetEntity: Role::class)]
    #[ORM\OrderBy(['libelle' => 'ASC'])]
    private Collection $roles;

    /** Adresse postale : numéro et rue, code postal, commune. */
    #[ORM\Column(length: 200, nullable: true)]
    private ?string $rue = null;

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $codePostal = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $commune = null;

    /** Coordonnées GPS (WGS 84), trouvées depuis l'adresse ou saisies ; les deux, ou aucune. */
    #[ORM\Column(nullable: true)]
    private ?float $latitude = null;

    #[ORM\Column(nullable: true)]
    private ?float $longitude = null;

    /** Au format international (« +33… »), pour WhatsApp. */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $telephone = null;

    /** Date à laquelle la personne a accepté de recevoir des messages WhatsApp. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $accordWhatsappLe = null;

    /** Par où la personne reçoit les messages du planning : CANAL_WHATSAPP, CANAL_EMAIL ou CANAL_TELEGRAM. */
    #[ORM\Column(length: 10, options: ['default' => self::CANAL_WHATSAPP])]
    private string $canal = self::CANAL_WHATSAPP;

    public const CANAL_WHATSAPP = 'whatsapp';
    public const CANAL_EMAIL = 'email';
    public const CANAL_TELEGRAM = 'telegram';
    public const CANAUX = [self::CANAL_WHATSAPP => 'WhatsApp', self::CANAL_EMAIL => 'E-mail', self::CANAL_TELEGRAM => 'Telegram'];

    /** Empreinte SHA-256 du jeton du lien où la personne choisit comment recevoir les messages. */
    #[ORM\Column(length: 64, unique: true, nullable: true)]
    private ?string $inscriptionJeton = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $inscriptionExpireLe = null;

    /** Dernière invitation envoyée à choisir ses messages. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $inviteeLe = null;

    /** Dernière fois que la personne a fait ses choix elle-même. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $inscriteLe = null;

    /** Conversation avec le bot Telegram, connue quand la personne l'a ouvert par son lien. */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $telegramChat = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $telegramReliLe = null;

    /** Empreinte SHA-256 du jeton du lien d'inscription au bot (le jeton n'est pas gardé). */
    #[ORM\Column(length: 64, unique: true, nullable: true)]
    private ?string $telegramJeton = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $telegramJetonExpireLe = null;

    /** Version du lien d'agenda : le changer rend l'ancien lien inutilisable (voir App\Agenda\Agenda). */
    #[ORM\Column(options: ['default' => 1])]
    private int $agendaVersion = 1;

    #[ORM\Column]
    private \DateTimeImmutable $creeeLe;

    /**
     * Pour un admin : le département dont il remplit les postes ; null : super admin.
     * Pas de « SET NULL » : supprimer un département ne doit faire de personne un super admin.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'RESTRICT')]
    private ?Departement $departement = null;

    /** Membre du groupe admin : peut se connecter à germ. */
    #[ORM\Column(options: ['default' => false])]
    private bool $admin = false;

    /** Identifiant de connexion, en minuscules. */
    #[ORM\Column(length: 180, unique: true, nullable: true)]
    private ?string $email = null;

    /**
     * Langue de ses e-mails (fr, en, de, es, pt), retenue quand la personne se
     * sert de ses pages personnelles ou choisie sur sa fiche ; null : français.
     */
    #[ORM\Column(length: 5, nullable: true)]
    private ?string $langue = null;

    /** Empreinte du mot de passe (jamais le mot de passe lui-même). */
    #[ORM\Column(nullable: true)]
    private ?string $motDePasse = null;

    public function __construct(string $nom)
    {
        $this->nom = Texte::nom($nom);
        $this->roles = new ArrayCollection();
        $this->creeeLe = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLangue(): ?string
    {
        return $this->langue;
    }

    /** Une langue qui n'est pas proposée est ignorée. */
    public function setLangue(?string $langue): void
    {
        if (null === $langue || \App\Langue\Langues::estProposee($langue)) {
            $this->langue = $langue;
        }
    }

    public function getNom(): string
    {
        return $this->nom;
    }

    /** Le prénom, ou à défaut le nom du planning, pour s'adresser à la personne (« Bonjour Léa »). */
    public function getPrenom(): string
    {
        return $this->prenom ?? mb_convert_case($this->nom, \MB_CASE_TITLE);
    }

    /** Le prénom saisi, null s'il manque encore. */
    public function getPrenomSaisi(): ?string
    {
        return $this->prenom;
    }

    public function getNomDeFamille(): ?string
    {
        return $this->nomDeFamille;
    }

    /** « Léa Durand », ou le nom du planning tant que la fiche n'est pas complétée. */
    public function getNomComplet(): string
    {
        return $this->estIdentifiee() ? $this->prenom.' '.$this->nomDeFamille : mb_convert_case($this->nom, \MB_CASE_TITLE);
    }

    /** Le prénom et le nom de famille sont renseignés. */
    public function estIdentifiee(): bool
    {
        return null !== $this->prenom && null !== $this->nomDeFamille;
    }

    public function identifier(string $prenom, string $nomDeFamille): void
    {
        $this->prenom = self::propre($prenom);
        $this->nomDeFamille = self::propre($nomDeFamille);
    }

    private static function propre(string $texte): ?string
    {
        $texte = trim((string) preg_replace('/\s+/u', ' ', $texte));
        // Tout en minuscules ou tout en majuscules : « Léa », « Durand ». Une casse mêlée est gardée (« de La Fontaine »).
        if (\in_array($texte, [mb_strtolower($texte), mb_strtoupper($texte)], true)) {
            $texte = mb_convert_case($texte, \MB_CASE_TITLE);
        }

        return '' === $texte ? null : mb_substr($texte, 0, 100);
    }

    /** L'ancien nom reste reconnu : il est peut-être encore dans le Sheet. */
    public function renommer(string $nom): void
    {
        $ancien = $this->nom;
        $this->nom = Texte::nom($nom);
        $this->setAlias($this->alias);
        if (!$this->repondA($ancien)) {
            $this->alias[] = $ancien;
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
            $this->ajouterAlias($a);
        }
    }

    public function ajouterAlias(string $alias): void
    {
        $alias = Texte::nom($alias);
        if ($alias !== $this->nom && !\in_array($alias, $this->alias, true)) {
            $this->alias[] = $alias;
        }
    }

    /**
     * Le nom correspond-il à cette personne ? Les accents ne comptent pas
     * (« Célestin » et « Celestin »), comme dans les comparaisons de MySQL.
     */
    public function repondA(string $nom): bool
    {
        $cle = Texte::cle($nom);
        foreach ([$this->nom, ...$this->alias] as $connu) {
            if (Texte::cle($connu) === $cle) {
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

    public function aLeRole(Role $role): bool
    {
        return $this->roles->contains($role);
    }

    /** A le rôle de ce poste (quel que soit son lieu). */
    public function aLePoste(Poste $poste): bool
    {
        return $this->aLeRole($poste->getRole());
    }

    public function getLieu(): ?Lieu
    {
        return $this->lieu;
    }

    public function setLieu(?Lieu $lieu): void
    {
        $this->lieu = $lieu;
    }

    public function estDuLieu(Lieu $lieu): bool
    {
        return null === $this->lieu ? $lieu->estParDefaut() : $this->lieu === $lieu;
    }

    /** Peut être proposée à ce poste : elle en a le rôle, et c'est un poste de son lieu. */
    public function peutTenir(Poste $poste): bool
    {
        return $this->aLePoste($poste) && $this->estDuLieu($poste->getEvenement()->getLieu());
    }

    public function ajouterRole(Role $role): void
    {
        if (!$this->roles->contains($role)) {
            $this->roles->add($role);
        }
    }

    /** Lui donne le rôle de ce poste. */
    public function ajouterPoste(Poste $poste): void
    {
        $this->ajouterRole($poste->getRole());
    }

    /** @param list<Role> $roles */
    public function setRoles(array $roles): void
    {
        foreach ($this->getRoles() as $role) {
            if (!\in_array($role, $roles, true)) {
                $this->roles->removeElement($role);
            }
        }
        array_map($this->ajouterRole(...), $roles);
    }

    public function getRue(): ?string
    {
        return $this->rue;
    }

    public function getCodePostal(): ?string
    {
        return $this->codePostal;
    }

    public function getCommune(): ?string
    {
        return $this->commune;
    }

    /** L'adresse sur une ligne (« 2 place Royale, 44000 Nantes »), ou null sans adresse. */
    public function getAdresse(): ?string
    {
        $ville = trim(($this->codePostal ?? '').' '.($this->commune ?? ''));
        $adresse = implode(', ', array_filter([$this->rue, $ville], fn ($partie) => null !== $partie && '' !== $partie));

        return '' === $adresse ? null : $adresse;
    }

    public function domicilier(?string $rue, ?string $codePostal, ?string $commune): void
    {
        $propre = static function (?string $texte, int $longueur): ?string {
            $texte = trim((string) preg_replace('/\s+/u', ' ', (string) $texte));

            return '' === $texte ? null : mb_substr($texte, 0, $longueur);
        };
        $this->rue = $propre($rue, 200);
        $this->codePostal = null === ($cp = $propre($codePostal, 10)) ? null : mb_strtoupper($cp);
        $this->commune = $propre($commune, 100);
    }

    public function getLatitude(): ?float
    {
        return $this->latitude;
    }

    public function getLongitude(): ?float
    {
        return $this->longitude;
    }

    public function aDesCoordonnees(): bool
    {
        return null !== $this->latitude && null !== $this->longitude;
    }

    /** Les deux coordonnées, ou aucune (null). */
    public function placer(?float $latitude, ?float $longitude): void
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

    public function getTelephone(): ?string
    {
        return $this->telephone;
    }

    public function getTelephoneLisible(): ?string
    {
        return null === $this->telephone ? null : Telephone::lisible($this->telephone);
    }

    /** @param ?string $telephone numéro passé par Telephone::normaliser() */
    public function setTelephone(?string $telephone): void
    {
        $this->telephone = $telephone;
    }

    public function getAccordWhatsappLe(): ?\DateTimeImmutable
    {
        return $this->accordWhatsappLe;
    }

    public function donnerAccordWhatsapp(bool $accord): void
    {
        $this->accordWhatsappLe = $accord ? $this->accordWhatsappLe ?? new \DateTimeImmutable() : null;
    }

    public function getCanal(): string
    {
        return $this->canal;
    }

    public function choisirCanal(string $canal): void
    {
        $this->canal = isset(self::CANAUX[$canal]) ? $canal : self::CANAL_WHATSAPP;
    }

    public function recoitParEmail(): bool
    {
        return self::CANAL_EMAIL === $this->canal;
    }

    public function recoitParTelegram(): bool
    {
        return self::CANAL_TELEGRAM === $this->canal;
    }

    /**
     * Nouveau lien pour choisir ses messages, valable DUREE_INSCRIPTION ; l'ancien ne marche plus.
     *
     * @return string le jeton, à mettre dans le lien
     */
    public function inviterAChoisir(\DateTimeImmutable $maintenant): string
    {
        $jeton = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->inscriptionJeton = hash('sha256', $jeton);
        $this->inscriptionExpireLe = $maintenant->modify(self::DUREE_INSCRIPTION);
        $this->inviteeLe = $maintenant;

        return $jeton;
    }

    public const DUREE_INSCRIPTION = '+30 days';

    public function inscriptionValable(\DateTimeImmutable $maintenant): bool
    {
        return null !== $this->inscriptionExpireLe && $maintenant < $this->inscriptionExpireLe;
    }

    public function getInscriptionExpireLe(): ?\DateTimeImmutable
    {
        return $this->inscriptionExpireLe;
    }

    public function getInviteeLe(): ?\DateTimeImmutable
    {
        return $this->inviteeLe;
    }

    public function getInscriteLe(): ?\DateTimeImmutable
    {
        return $this->inscriteLe;
    }

    public function noterInscription(\DateTimeImmutable $maintenant): void
    {
        $this->inscriteLe = $maintenant;
    }

    public function getTelegramChat(): ?string
    {
        return $this->telegramChat;
    }

    public function getTelegramReliLe(): ?\DateTimeImmutable
    {
        return $this->telegramReliLe;
    }

    public function getAgendaVersion(): int
    {
        return $this->agendaVersion;
    }

    /** L'ancien lien d'agenda, peut-être transmis, ne marche plus. */
    public function renouvelerAgenda(): void
    {
        ++$this->agendaVersion;
    }

    /**
     * Nouveau lien d'inscription au bot, valable 30 jours ; l'ancien ne marche plus.
     *
     * @return string le jeton, à mettre dans le lien
     */
    public function creerJetonTelegram(\DateTimeImmutable $maintenant): string
    {
        // Telegram n'accepte que lettres, chiffres, - et _ (64 au plus) après « start= ».
        $jeton = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $this->telegramJeton = hash('sha256', $jeton);
        $this->telegramJetonExpireLe = $maintenant->modify('+30 days');

        return $jeton;
    }

    public function jetonTelegramValable(string $jeton, \DateTimeImmutable $maintenant): bool
    {
        return null !== $this->telegramJeton && hash_equals($this->telegramJeton, hash('sha256', $jeton))
            && null !== $this->telegramJetonExpireLe && $maintenant < $this->telegramJetonExpireLe;
    }

    /** La personne a ouvert le bot par son lien : le lien ne resservira pas. */
    public function relierTelegram(string $chat, \DateTimeImmutable $maintenant): void
    {
        $this->telegramChat = $chat;
        $this->telegramReliLe = $maintenant;
        $this->telegramJeton = $this->telegramJetonExpireLe = null;
    }

    public function delierTelegram(): void
    {
        $this->telegramChat = $this->telegramReliLe = null;
    }

    /** Ouvre une conversation avec la personne, dans WhatsApp ou WhatsApp Web. */
    public function getAdresseWhatsapp(): ?string
    {
        return null === $this->telephone ? null : 'https://wa.me/'.ltrim($this->telephone, '+');
    }

    public function getCreeeLe(): \DateTimeImmutable
    {
        return $this->creeeLe;
    }

    public function getDepartement(): ?Departement
    {
        return $this->departement;
    }

    public function setDepartement(?Departement $departement): void
    {
        $this->departement = $departement;
    }

    /** Admin sans département : tout l'outil. */
    public function estSuperAdmin(): bool
    {
        return $this->admin && null === $this->departement;
    }

    public function estAdmin(): bool
    {
        return $this->admin;
    }

    /** Sortir du groupe admin efface le mot de passe. */
    public function setAdmin(bool $admin): void
    {
        $this->admin = $admin;
        if (!$admin) {
            $this->motDePasse = null;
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

    public function getMotDePasse(): ?string
    {
        return $this->motDePasse;
    }

    public function aUnMotDePasse(): bool
    {
        return null !== $this->motDePasse;
    }

    public function definirMotDePasse(?string $empreinte): void
    {
        $this->motDePasse = $empreinte;
    }

    /** Peut se connecter : admin, avec un e-mail et un mot de passe. */
    public function peutSeConnecter(): bool
    {
        return $this->admin && null !== $this->email && null !== $this->motDePasse;
    }
}
