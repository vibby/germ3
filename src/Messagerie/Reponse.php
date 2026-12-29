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
