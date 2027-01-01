<?php

namespace App\Whatsapp;

/** Envoi de messages WhatsApp. Les tests le remplacent par un faux. */
interface WhatsappClient
{
    /**
     * Envoie un modèle de message validé par Meta.
     *
     * @param string       $number     format international, « +33… »
     * @param list<string> $parameters valeurs de {{1}}, {{2}}…
     * @param ?string      $linkEnd  fin de l'adresse du bouton lien, pour un modèle qui en a un
     *
     * @return string identifiant du message chez Meta
     *
     * @throws SendRefused
     */
    public function sendTemplate(string $number, string $template, string $language, array $parameters, ?string $linkEnd = null): string;

    /**
     * Envoie un texte libre. Meta ne l'accepte que dans les 24 heures qui
     * suivent le dernier message de la personne.
     *
     * @param string $number format international, « +33… »
     *
     * @return string identifiant du message chez Meta
     *
     * @throws SendRefused
     */
    public function sendText(string $number, string $text): string;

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
    public function readTemplate(string $template, string $language): ?WhatsappTemplate;

    /**
     * Crée le modèle (sans identifiant) ou remplace tout son contenu, et le soumet à Meta.
     *
     * @param list<string> $examples valeurs d'exemple de {{1}}, {{2}}…
     * @param list<string> $buttons  boutons « réponse rapide »
     * @param ?array{texte: string, adresse: string, exemple: string} $link bouton lien ; l'adresse finit par {{1}}
     *
     * @throws SendRefused
     */
    public function submitTemplate(?string $id, string $template, string $language, string $text, array $examples, array $buttons, ?array $link = null): void;
}
