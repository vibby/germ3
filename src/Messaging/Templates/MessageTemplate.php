<?php

namespace App\Messaging\Templates;

/**
 * Un message que l'assistant envoie : un seul texte, le même sur tous les
 * canaux. {{1}}, {{2}}… y sont remplacés au moment de l'envoi.
 */
final class MessageTemplate
{
    /**
     * @param list<string>  $variables ce que contient {{1}}, {{2}}…, dans l'ordre
     * @param list<string>  $example   une valeur d'exemple pour chacune
     * @param list<string>  $buttons   les réponses proposées ; germ les comprend, elles ne se changent pas ici
     * @param bool          $link      un bouton ouvre la page des disponibilités
     * @param ?string       $whatsappName le modèle chez Meta ; null : texte libre, sans approbation
     * @param ?list<string> $channels    les canaux qui l'envoient ; null : tous
     * @param list<string>  $followUp     lignes ajoutées après le texte (liens personnels), pour l'aperçu
     */
    public function __construct(
        public readonly string $code,
        public readonly string $title,
        public readonly string $when,
        public readonly string $explication,
        public readonly string $default,
        public readonly array $variables,
        public readonly array $example,
        public readonly array $buttons,
        public readonly bool $link,
        public readonly ?string $whatsappName,
        public readonly string $subject,
        public readonly ?array $channels = null,
        public readonly array $followUp = [],
    ) {
    }

    public function isSentBy(string $canal): bool
    {
        return null === $this->channels || \in_array($canal, $this->channels, true);
    }

    /** @param list<string> $valeurs */
    public function fill(string $texte, array $valeurs): string
    {
        $remplacements = [];
        foreach (array_values($valeurs) as $i => $valeur) {
            $remplacements['{{'.($i + 1).'}}'] = $valeur;
        }

        return strtr($texte, $remplacements);
    }

    /** « {{1}} le prénom, {{2}} la date » */
    public function variablesHelp(): string
    {
        $morceaux = [];
        foreach ($this->variables as $i => $libelle) {
            $morceaux[] = sprintf('{{%d}} %s', $i + 1, $libelle);
        }

        return implode(', ', $morceaux);
    }
}
