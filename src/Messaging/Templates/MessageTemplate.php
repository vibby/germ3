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
        public readonly string $explanation,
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

    public function isSentBy(string $channel): bool
    {
        return null === $this->channels || \in_array($channel, $this->channels, true);
    }

    /** @param list<string> $values */
    public function fill(string $text, array $values): string
    {
        $replacements = [];
        foreach (array_values($values) as $i => $value) {
            $replacements['{{'.($i + 1).'}}'] = $value;
        }

        return strtr($text, $replacements);
    }

    /** « {{1}} le prénom, {{2}} la date » */
    public function variablesHelp(): string
    {
        $parts = [];
        foreach ($this->variables as $i => $label) {
            $parts[] = sprintf('{{%d}} %s', $i + 1, $label);
        }

        return implode(', ', $parts);
    }
}
