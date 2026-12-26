<?php

namespace App\Whatsapp;

use App\Reglages\Reglages;

/** Accès à l'API WhatsApp de Meta, saisis dans les paramètres. */
final class ReglagesWhatsapp
{
    public const MODELE_PAR_DEFAUT = 'rappel_planning';
    public const LANGUE = 'fr';

    /** Modèle fourni par Meta à chaque compte, en anglais et sans paramètre : pour un premier essai. */
    public const MODELE_DE_META = 'hello_world';

    public function __construct(private readonly Reglages $reglages)
    {
    }

    public function idNumero(): string
    {
        return $this->reglages->lire('whatsapp_id_numero') ?? '';
    }

    /** Identifiant du compte WhatsApp Business, qui porte les modèles. */
    public function idCompte(): string
    {
        return $this->reglages->lire('whatsapp_id_compte') ?? '';
    }

    public function jeton(): string
    {
        return $this->reglages->lire('whatsapp_jeton') ?? '';
    }

    public function modele(): string
    {
        return $this->reglages->lire('whatsapp_modele') ?: self::MODELE_PAR_DEFAUT;
    }

    public function estConfigure(): bool
    {
        return '' !== $this->idNumero() && '' !== $this->jeton();
    }

    public function peutGererModele(): bool
    {
        return '' !== $this->idCompte() && '' !== $this->jeton() && self::MODELE_DE_META !== $this->modele();
    }

    /** Dernier texte du rappel lu ou soumis chez Meta : sert à l'aperçu et à l'historique. */
    public function texte(): string
    {
        return $this->reglages->lire('whatsapp_texte') ?: Rappels::TEXTE;
    }

    public function enregistrerTexte(string $texte): void
    {
        if ($texte !== $this->texte()) {
            $this->reglages->ecrire('whatsapp_texte', $texte);
        }
    }

    /** Pour les essais : répondre « Oui » à chaque message reçu. */
    public function reponseAutomatique(): bool
    {
        return '1' === $this->reglages->lire('whatsapp_reponse_automatique');
    }

    public function enregistrerReponseAutomatique(bool $active): void
    {
        $this->reglages->ecrire('whatsapp_reponse_automatique', $active ? '1' : '0');
        // Le résultat affiché part de l'activation.
        $this->reglages->ecrire('whatsapp_derniere_reponse_automatique', '');
    }

    /** Résultat de la dernière réponse automatique : null si elle est partie. */
    public function noterReponseAutomatique(\DateTimeImmutable $le, ?string $erreur): void
    {
        $this->reglages->ecrire('whatsapp_derniere_reponse_automatique', json_encode(['le' => $le->format(\DATE_ATOM), 'erreur' => $erreur], \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
    }

    /** @return array{le: \DateTimeImmutable, erreur: ?string}|null */
    public function derniereReponseAutomatique(): ?array
    {
        $donnees = json_decode((string) $this->reglages->lire('whatsapp_derniere_reponse_automatique'), true);

        return \is_array($donnees) && isset($donnees['le'])
            ? ['le' => new \DateTimeImmutable($donnees['le']), 'erreur' => \is_string($donnees['erreur'] ?? null) ? $donnees['erreur'] : null]
            : null;
    }

    /** Clé secrète de l'application Meta, qui signe les notifications. */
    public function secretApplication(): string
    {
        return $this->reglages->lire('whatsapp_secret_application') ?? '';
    }

    /** Jeton inventé par l'application, à recopier chez Meta. */
    public function jetonVerification(): string
    {
        return $this->reglages->lire('whatsapp_jeton_verification') ?? '';
    }

    public function peutRecevoir(): bool
    {
        return '' !== $this->secretApplication() && '' !== $this->jetonVerification();
    }

    /** Un secret vide garde l'ancien ; le jeton de vérification est créé une seule fois. */
    public function enregistrerReception(string $secret): void
    {
        if ('' !== $secret) {
            $this->reglages->ecrire('whatsapp_secret_application', $secret, secret: true);
        }
        if ('' === $this->jetonVerification()) {
            $this->reglages->ecrire('whatsapp_jeton_verification', bin2hex(random_bytes(20)), secret: true);
        }
    }

    /** Un jeton vide garde l'ancien. */
    public function enregistrer(string $idNumero, string $jeton, string $modele, string $idCompte = ''): void
    {
        if ($modele !== $this->modele() || $idCompte !== $this->idCompte()) {
            // Le texte connu était celui d'un autre modèle.
            $this->reglages->ecrire('whatsapp_texte', '');
        }
        $this->reglages->ecrire('whatsapp_id_compte', $idCompte);
        $this->reglages->ecrire('whatsapp_id_numero', $idNumero);
        $this->reglages->ecrire('whatsapp_modele', $modele);
        if ('' !== $jeton) {
            $this->reglages->ecrire('whatsapp_jeton', $jeton, secret: true);
        }
    }
}
