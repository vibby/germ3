<?php

namespace App\Messagerie;

/** Les réponses qu'un lien d'e-mail peut porter, comme les boutons des messages WhatsApp. */
final class Reponse
{
    public const CONFIRME = 'confirme';
    public const PLUS_DISPONIBLE = 'indisponible';
    public const TOUT_EST_BON = 'tout-est-bon';
    public const REMPLACE = 'remplace';

    public const TOUTES = [self::CONFIRME, self::PLUS_DISPONIBLE, self::TOUT_EST_BON, self::REMPLACE];

    /** « r:jeton:reponse », renvoyé par Telegram quand on appuie sur le bouton. */
    public static function donneesDuBouton(string $jeton, string $reponse): string
    {
        return 'r:'.$jeton.':'.$reponse;
    }

    /** @return array{string, string}|null le jeton et la réponse d'un bouton */
    public static function lireLeBouton(string $donnees): ?array
    {
        return 1 === preg_match('/^r:([A-Za-z0-9_-]+):([a-z-]+)$/', $donnees, $m) && \in_array($m[2], self::TOUTES, true) ? [$m[1], $m[2]] : null;
    }

    public static function libelle(string $reponse): string
    {
        return match ($reponse) {
            self::CONFIRME => \App\Whatsapp\Reponses::BOUTON_OUI,
            self::PLUS_DISPONIBLE => \App\Whatsapp\Reponses::BOUTON_NON,
            self::TOUT_EST_BON => \App\Planning\Cycle\EnvoiDesSabbats::BOUTON_OUI,
            self::REMPLACE => \App\Whatsapp\Remplacements::BOUTON_OUI,
        };
    }
}
