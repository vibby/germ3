<?php

namespace App\Messaging\Templates;

use App\Entity\Person;
use App\Language\FrenchContent;
use App\Language\Languages;
use App\Messaging\MessageLanguage;
use App\Messaging\PersonalSpace;
use App\Planning\Cycle\LinkSending;
use App\Planning\Cycle\SabbathMessages;
use App\Settings\Settings;
use App\Whatsapp\Reminders;
use App\Whatsapp\WhatsappSettings;
use App\Whatsapp\Replacements;
use App\Whatsapp\Replies;
use App\Planning\Quarter\QuarterPeriod;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function Symfony\Component\Translation\t;

/**
 * The assistant's messages and their text, the same for every channel, in each language: a person
 * receives them in theirs. A modified text is kept in the settings, one per language; otherwise,
 * the original one (in French, the one written here; elsewhere, its translation).
 */
final class Templates
{
    public const CODES = ['rappel', 'disponibilites', 'services', 'remplacement', 'echange', 'merci', 'reponse_libre'];

    public function __construct(
        private readonly Settings $settings,
        private readonly WhatsappSettings $whatsapp,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /** @return list<string> the languages a message exists in, French first */
    public static function languages(): array
    {
        return array_keys(Languages::NAMES);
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

    public function template(string $code, string $language = 'fr'): MessageTemplate
    {
        $french = $this->french($code);
        if ('fr' === $language || !Languages::isOffered($language)) {
            return $french;
        }
        // The original texts are French content: their translation is found through its key.
        $in = fn (string $text): string => '' === $text ? '' : $this->inLanguage($text, $language);

        return new MessageTemplate(
            $french->code, $french->title, $french->when, $french->explanation,
            $in($french->default), $french->variables, $this->example($code, $language, $in), array_map($in, $french->buttons), $french->link,
            $french->whatsappName, $french->subject, $french->channels, $french->followUp,
            $language, $in($french->linkButton), $french->linkRoute,
        );
    }

    /** A button or a word of the original French texts, in a language. */
    public function inLanguage(string $french, string $language): string
    {
        return 'fr' === $language ? $french : $this->translator->trans(FrenchContent::key($this->translator, $french), [], null, $language);
    }

    /**
     * Example values for Meta's review, in the template's language.
     *
     * @param callable(string): string $in
     *
     * @return list<string>
     */
    private function example(string $code, string $language, callable $in): array
    {
        $day = static fn (string $date): string => MessageLanguage::day($date, $language);
        $quarter = MessageLanguage::quarter(new QuarterPeriod(2027, 1), $language);

        return match ($code) {
            'rappel' => ['Camille', $day('2027-01-02'), $in('sonorisation')],
            'disponibilites' => ['Camille', $quarter],
            'services' => ['Camille', $quarter, sprintf('%s (%s), %s (%s)', $day('2027-01-02'), $in('sonorisation'), $day('2027-03-06'), $in('vidéo'))],
            'remplacement' => ['Camille', 'Noah', $in('sonorisation'), rtrim($day('2027-01-02'), '.')],
            'echange' => ['Camille', 'Noah', sprintf('%s (%s)', $day('2027-01-09'), $in('sonorisation')), sprintf('%s (%s)', $day('2027-01-16'), $in('vidéo'))],
            'merci' => ['Camille', $quarter, $this->translator->trans('{1}1 service|]1,Inf[%count% services', ['%count%' => 6], null, $language)],
            default => [],
        };
    }

    private function french(string $code): MessageTemplate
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
            'echange' => new MessageTemplate(
                'echange', 'Exchange of services', 'When a volunteer offers a colleague, from their services page, to exchange one of their services.',
                'The button opens the colleague’s services page, where they accept or refuse. Once accepted, both services change hands in germ and in the Google Sheet, and the coordinator is told.',
                \App\Planning\Swap\Swaps::TEXT, ['the first name', 'the person who offers', 'their service', 'your service'], \App\Planning\Swap\Swaps::EXAMPLE, [], true,
                \App\Planning\Swap\Swaps::TEMPLATE, 'Planning : un échange de services proposé', null, [], 'fr', \App\Planning\Swap\Swaps::BUTTON, 'my_services',
            ),
            'merci' => new MessageTemplate(
                'merci', 'Thanks for the quarter', 'Three days before the end of each quarter, to each person who served in it.',
                'No answer expected. Whoever did not serve receives nothing.',
                \App\Planning\Cycle\Thanks::TEXT, ['the first name', 'the quarter', 'the number of services'], \App\Planning\Cycle\Thanks::EXAMPLE, [], false,
                \App\Planning\Cycle\Thanks::TEMPLATE, 'Planning : merci pour ce trimestre !',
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

    public function text(string $code, string $language = 'fr'): string
    {
        $text = $this->settings->read(self::setting($code, $language));
        if (null !== $text && '' !== $text) {
            return $text;
        }
        // Before the messages common to every channel, only the reminder could be changed, for WhatsApp.
        if ('rappel' === $code && 'fr' === $language && '' !== ($old = (string) $this->settings->read('whatsapp_texte'))) {
            return $old;
        }

        return $this->template($code, $language)->default;
    }

    public function isModified(string $code, string $language = 'fr'): bool
    {
        return $this->text($code, $language) !== $this->template($code, $language)->default;
    }

    /** @param list<string> $values */
    public function fill(string $code, array $values, string $language = 'fr'): string
    {
        return $this->template($code, $language)->fill($this->text($code, $language), $values);
    }

    /** The caller has checked the text (textError and each channel). */
    public function save(string $code, string $text, string $language = 'fr'): void
    {
        $this->settings->write(self::setting($code, $language), $text === $this->template($code, $language)->default ? '' : $text);
    }

    /** « message_rappel » for French, as before the languages; « message_rappel_en »… */
    private static function setting(string $code, string $language): string
    {
        return 'message_'.$code.('fr' === $language ? '' : '_'.$language);
    }

    /** The rules common to every channel. */
    public static function textError(MessageTemplate $template, string $text): string|TranslatableInterface|null
    {
        $n = \count($template->variables);
        $expectedOnes = array_map('strval', $n > 0 ? range(1, $n) : []);
        preg_match_all('/\{\{(\d+)\}\}/', $text, $foundOnes);
        $variables = $foundOnes[1];
        sort($variables);
        $list = array_map(static fn (string $v) => '{{'.$v.'}}', $expectedOnes);
        $inWords = \count($list) > 1 ? t('%list% and %last%', ['%list%' => implode(', ', \array_slice($list, 0, -1)), '%last%' => end($list)]) : ($list[0] ?? '');

        return match (true) {
            '' === trim($text) => 'Write the text of the message.',
            0 === $n && [] !== $variables => 'This message has no variable: remove the {{…}}.',
            $n > 0 && $expectedOnes !== $variables => t('The text must contain each of %variables% once.', ['%variables%' => $inWords]),
            1 === preg_match('/[{}]/', (string) preg_replace('/\{\{\d+\}\}/', '', $text)) => $n > 0 ? t('Braces are only for writing %variables%.', ['%variables%' => $inWords]) : 'Remove the braces.',
            default => null,
        };
    }
}
