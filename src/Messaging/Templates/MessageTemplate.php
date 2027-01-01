<?php

namespace App\Messaging\Templates;

/**
 * A message the assistant sends, in one language: a single text, the same on every channel.
 * {{1}}, {{2}}… are replaced in it when it is sent.
 */
final class MessageTemplate
{
    /**
     * @param list<string>  $variables    what {{1}}, {{2}}… hold, in order
     * @param list<string>  $example      an example value for each one
     * @param list<string>  $buttons      the answers offered; germ understands them, they are not changed here
     * @param bool          $link         a button opens the availability page
     * @param ?string       $whatsappName the template at Meta; null: free text, without approval
     * @param ?list<string> $channels     the channels that send it; null: all
     * @param list<string>  $followUp     lines added after the text (personal links), for the preview
     * @param string        $language     the language of the texts above (default text, buttons, example…)
     * @param string        $linkButton   the text of the link button
     * @param string        $linkRoute    the page it opens, completed by the personal token: availability, my_services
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
        public readonly string $language = 'fr',
        public readonly string $linkButton = \App\Planning\Cycle\LinkSending::BUTTON,
        public readonly string $linkRoute = 'availability',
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

    /** "{{1}} the first name, {{2}} the date" */
    public function variablesHelp(): string
    {
        $parts = [];
        foreach ($this->variables as $i => $label) {
            $parts[] = sprintf('{{%d}} %s', $i + 1, $label);
        }

        return implode(', ', $parts);
    }
}
