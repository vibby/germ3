<?php

namespace App\Whatsapp;

/** Envoi de messages WhatsApp. Les tests le remplacent par un faux. */
interface ClientWhatsapp
{
    /**
     * Envoie un modèle de message validé par Meta.
     *
     * @param string       $numero     format international, « +33… »
     * @param list<string> $parametres valeurs de {{1}}, {{2}}…
     *
     * @return string identifiant du message chez Meta
     *
     * @throws EnvoiRefuse
     */
    public function envoyerModele(string $numero, string $modele, string $langue, array $parametres): string;
}
