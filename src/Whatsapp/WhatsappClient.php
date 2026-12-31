<?php

namespace App\Whatsapp;

/** Envoi de messages WhatsApp. Les tests le remplacent par un faux. */
interface WhatsappClient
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
     * @throws SendRefused
     */
    public function sendTemplate(string $numero, string $modele, string $langue, array $parametres, ?string $finDuLien = null): string;

    /**
     * Envoie un texte libre. Meta ne l'accepte que dans les 24 heures qui
     * suivent le dernier message de la personne.
     *
     * @param string $numero format international, « +33… »
     *
     * @return string identifiant du message chez Meta
     *
     * @throws SendRefused
     */
    public function sendText(string $numero, string $texte): string;

    /**
     * Le numéro d'envoi chez Meta, avec l'état de son nom affiché.
     *
     * @throws SendRefused
     */
    public function readNumber(): WhatsappNumber;

    /**
     * Le modèle de ce nom chez Meta, ou null s'il n'existe pas.
     *
     * @throws SendRefused
     */
    public function readTemplate(string $modele, string $langue): ?WhatsappTemplate;

    /**
     * Crée le modèle (sans identifiant) ou remplace tout son contenu, et le soumet à Meta.
     *
     * @param list<string> $exemples valeurs d'exemple de {{1}}, {{2}}…
     * @param list<string> $boutons  boutons « réponse rapide »
     * @param ?array{texte: string, adresse: string, exemple: string} $lien bouton lien ; l'adresse finit par {{1}}
     *
     * @throws SendRefused
     */
    public function submitTemplate(?string $id, string $modele, string $langue, string $texte, array $exemples, array $boutons, ?array $lien = null): void;
}
