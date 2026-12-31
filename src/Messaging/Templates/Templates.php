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
        $modeles = [];
        foreach (self::CODES as $code) {
            $modeles[$code] = $this->template($code);
        }

        return $modeles;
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
        $texte = $this->settings->read('message_'.$code);
        if (null !== $texte && '' !== $texte) {
            return $texte;
        }
        // Avant les messages communs à tous les canaux, seul le rappel se modifiait, pour WhatsApp.
        if ('rappel' === $code && '' !== ($ancien = (string) $this->settings->read('whatsapp_texte'))) {
            return $ancien;
        }

        return $this->template($code)->default;
    }

    public function isModified(string $code): bool
    {
        return $this->text($code) !== $this->template($code)->default;
    }

    /** @param list<string> $valeurs */
    public function fill(string $code, array $valeurs): string
    {
        return $this->template($code)->fill($this->text($code), $valeurs);
    }

    /** L'appelant a vérifié le texte (erreurDeTexte et chaque canal). */
    public function save(string $code, string $texte): void
    {
        $this->settings->write('message_'.$code, $texte === $this->template($code)->default ? '' : $texte);
    }

    /** Les règles communes à tous les canaux. */
    public static function textError(MessageTemplate $modele, string $texte): string|TranslatableInterface|null
    {
        $n = \count($modele->variables);
        $attendues = array_map('strval', $n > 0 ? range(1, $n) : []);
        preg_match_all('/\{\{(\d+)\}\}/', $texte, $trouves);
        $variables = $trouves[1];
        sort($variables);
        $liste = array_map(static fn (string $v) => '{{'.$v.'}}', $attendues);
        $enMots = \count($liste) > 1 ? t('%liste% and %dernier%', ['%liste%' => implode(', ', \array_slice($liste, 0, -1)), '%dernier%' => end($liste)]) : ($liste[0] ?? '');

        return match (true) {
            '' === trim($texte) => 'Write the text of the message.',
            0 === $n && [] !== $variables => 'This message has no variable: remove the {{…}}.',
            $n > 0 && $attendues !== $variables => t('The text must contain each of %variables% once.', ['%variables%' => $enMots]),
            1 === preg_match('/[{}]/', (string) preg_replace('/\{\{\d+\}\}/', '', $texte)) => $n > 0 ? t('Braces are only for writing %variables%.', ['%variables%' => $enMots]) : 'Remove the braces.',
            default => null,
        };
    }
}
