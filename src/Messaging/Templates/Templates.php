<?php

namespace App\Messaging\Templates;

use App\Entity\Person;
use App\Messaging\PersonalSpace;
use App\Planning\Cycle\LinkSending;
use App\Planning\Cycle\SabbathMessages;
use App\Settings\Settings;
use App\Whatsapp\Reminders;
use App\Whatsapp\WhatsappSettings;
use App\Whatsapp\Replacements;
use App\Whatsapp\Replies;
use Symfony\Contracts\Translation\TranslatableInterface;

use function Symfony\Component\Translation\t;

/**
 * Les messages de l'assistant et leur texte, le même pour tous les canaux.
 * Un texte modifié est gardé dans les réglages ; sinon, celui de départ.
 */
final class Templates
{
    public const CODES = ['rappel', 'disponibilites', 'services', 'remplacement', 'reponse_libre'];

    public function __construct(
        private readonly Settings $settings,
        private readonly WhatsappSettings $whatsapp,
    ) {
    }

    /** @return array<string, MessageTemplate> */
    public function all(): array
    {
        $templates = [];
        foreach (self::CODES as $code) {
            $templates[$code] = $this->template($code);
        }

        return $templates;
    }

    public function exists(string $code): bool
    {
        return \in_array($code, self::CODES, true);
    }

    public function template(string $code): MessageTemplate
    {
        return match ($code) {
            'rappel' => new MessageTemplate(
                'rappel', 'Reminder before a service', 'Two weeks then three days before the service, to each person placed.',
                'The “I’m no longer available” button frees the place: the coordinator is told and the place is offered to available people.',
                Reminders::TEXT, ['the first name', 'the date', 'the position(s)'], Reminders::EXAMPLE, [Replies::BUTTON_YES, Replies::BUTTON_NO], false,
                $this->whatsapp->template(), 'Planning : rappel pour le samedi 2 janv.',
            ),
            'disponibilites' => new MessageTemplate(
                'disponibilites', 'Availability link', 'One month before each quarter, to each person in the schedule.',
                'The button opens the personal page where the person gives their Saturdays.',
                LinkSending::TEXT, ['the first name', 'the quarter'], LinkSending::EXAMPLE, [], true,
                LinkSending::TEMPLATE, 'Planning : tes disponibilités',
            ),
            'services' => new MessageTemplate(
                'services', 'Services of the quarter', 'Two weeks before each quarter, to each person placed.',
                '“All good” confirms all their places; the link button opens their availability: a Saturday when they are no longer available is offered to others.',
                SabbathMessages::TEXT, ['the first name', 'the quarter', 'the list of services'], SabbathMessages::EXAMPLE, [SabbathMessages::BUTTON_YES], true,
                SabbathMessages::TEMPLATE, 'Planning : tes services du trimestre',
            ),
            'remplacement' => new MessageTemplate(
                'remplacement', 'Replacement request', 'After a withdrawal, to the people who can replace.',
                'The first to answer “I’ll replace them” takes the place, in germ and in the Google Sheet; the others are thanked. With no volunteer after 48 hours, or the evening before, the coordinator is told.',
                Replacements::TEXT, ['the first name', 'the person who can’t make it', 'the position', 'the date'], Replacements::EXAMPLE, [Replacements::BUTTON_YES, Replacements::BUTTON_NO], false,
                Replacements::TEMPLATE, 'Planning : une place à reprendre le samedi 2 janv.',
            ),
            'reponse_libre' => new MessageTemplate(
                'reponse_libre', 'Reply to a written message', 'When a person writes to the assistant, at most once an hour.',
                'The person’s message stays in Messages. Their two personal links are added after the text.',
                PersonalSpace::TEXT, [], [], [], false,
                null, '', [\App\Entity\Person::CHANNEL_WHATSAPP, \App\Entity\Person::CHANNEL_TELEGRAM],
                ['Tes prochains services : https://…/mes-services/…', 'Modifier tes paramètres : https://…/mon-compte/…'],
            ),
            default => throw new \InvalidArgumentException(sprintf('Message inconnu : %s.', $code)),
        };
    }

    public function text(string $code): string
    {
        $text = $this->settings->read('message_'.$code);
        if (null !== $text && '' !== $text) {
            return $text;
        }
        // Avant les messages communs à tous les canaux, seul le rappel se modifiait, pour WhatsApp.
        if ('rappel' === $code && '' !== ($old = (string) $this->settings->read('whatsapp_texte'))) {
            return $old;
        }

        return $this->template($code)->default;
    }

    public function isModified(string $code): bool
    {
        return $this->text($code) !== $this->template($code)->default;
    }

    /** @param list<string> $values */
    public function fill(string $code, array $values): string
    {
        return $this->template($code)->fill($this->text($code), $values);
    }

    /** L'appelant a vérifié le texte (erreurDeTexte et chaque canal). */
    public function save(string $code, string $text): void
    {
        $this->settings->write('message_'.$code, $text === $this->template($code)->default ? '' : $text);
    }

    /** Les règles communes à tous les canaux. */
    public static function textError(MessageTemplate $template, string $text): string|TranslatableInterface|null
    {
        $n = \count($template->variables);
        $expectedOnes = array_map('strval', $n > 0 ? range(1, $n) : []);
        preg_match_all('/\{\{(\d+)\}\}/', $text, $foundOnes);
        $variables = $foundOnes[1];
        sort($variables);
        $list = array_map(static fn (string $v) => '{{'.$v.'}}', $expectedOnes);
        $inWords = \count($list) > 1 ? t('%liste% and %dernier%', ['%liste%' => implode(', ', \array_slice($list, 0, -1)), '%dernier%' => end($list)]) : ($list[0] ?? '');

        return match (true) {
            '' === trim($text) => 'Write the text of the message.',
            0 === $n && [] !== $variables => 'This message has no variable: remove the {{…}}.',
            $n > 0 && $expectedOnes !== $variables => t('The text must contain each of %variables% once.', ['%variables%' => $inWords]),
            1 === preg_match('/[{}]/', (string) preg_replace('/\{\{\d+\}\}/', '', $text)) => $n > 0 ? t('Braces are only for writing %variables%.', ['%variables%' => $inWords]) : 'Remove the braces.',
            default => null,
        };
    }
}
