<?php

namespace App\Whatsapp;

use App\Reglages\Reglages;

/** Accès à l'API WhatsApp de Meta, saisis dans les paramètres. */
final class ReglagesWhatsapp
{
    public const MODELE_PAR_DEFAUT = 'rappel_planning';
    public const LANGUE = 'fr';

    public function __construct(private readonly Reglages $reglages)
    {
    }

    public function idNumero(): string
    {
        return $this->reglages->lire('whatsapp_id_numero') ?? '';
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

    /** Un jeton vide garde l'ancien. */
    public function enregistrer(string $idNumero, string $jeton, string $modele): void
    {
        $this->reglages->ecrire('whatsapp_id_numero', $idNumero);
        $this->reglages->ecrire('whatsapp_modele', $modele);
        if ('' !== $jeton) {
            $this->reglages->ecrire('whatsapp_jeton', $jeton, secret: true);
        }
    }
}
