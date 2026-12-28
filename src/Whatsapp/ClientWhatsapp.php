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
     * @param ?string      $finDuLien  fin de l'adresse du bouton lien, pour un modèle qui en a un
     *
     * @return string identifiant du message chez Meta
     *
     * @throws EnvoiRefuse
     */
    public function envoyerModele(string $numero, string $modele, string $langue, array $parametres, ?string $finDuLien = null): string;

    /**
     * Envoie un texte libre. Meta ne l'accepte que dans les 24 heures qui
     * suivent le dernier message de la personne.
     *
     * @param string $numero format international, « +33… »
     *
     * @return string identifiant du message chez Meta
     *
     * @throws EnvoiRefuse
     */
    public function envoyerTexte(string $numero, string $texte): string;

    /**
     * Le numéro d'envoi chez Meta, avec l'état de son nom affiché.
     *
     * @throws EnvoiRefuse
     */
    public function lireNumero(): NumeroWhatsapp;

    /**
     * Le modèle de ce nom chez Meta, ou null s'il n'existe pas.
     *
     * @throws EnvoiRefuse
     */
    public function lireModele(string $modele, string $langue): ?ModeleMessage;

    /**
     * Crée le modèle (sans identifiant) ou remplace tout son contenu, et le soumet à Meta.
     *
     * @param list<string> $exemples valeurs d'exemple de {{1}}, {{2}}…
     * @param list<string> $boutons  boutons « réponse rapide »
     * @param ?array{texte: string, adresse: string, exemple: string} $lien bouton lien ; l'adresse finit par {{1}}
     *
     * @throws EnvoiRefuse
     */
    public function soumettreModele(?string $id, string $modele, string $langue, string $texte, array $exemples, array $boutons, ?array $lien = null): void;
}
