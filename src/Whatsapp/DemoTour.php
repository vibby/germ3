<?php

namespace App\Whatsapp;

use App\Demo\DemoVisit;
use App\Language\FrenchContent;
use App\Messaging\MessageLanguage;
use App\Messaging\Outgoing;
use App\Messaging\Templates\Templates;
use App\Planning\Cycle\LinkSending;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Someone the schedule does not know writes to the WhatsApp number or to the Telegram bot: the assistant says what it
 * is, with the link to the home page and a "See a demo" button. The demo then plays the classic messages a volunteer receives (availability,
 * services of the quarter, reminder, replacement, free message), as Camille, with reply buttons and links to the
 * demo pages of the application (DemoController). These taps are not recorded: nothing of the demo is kept.
 */
final class DemoTour
{
    /** The reply buttons' ids start with this. */
    public const PREFIX = 'demo:';

    /** The first digits of the number, for the language of someone unknown; the others get English. */
    private const LANGUAGES = [
        'fr' => ['33', '32', '352', '41', '212', '213', '216', '221', '223', '225', '226', '228', '229', '237', '241', '242', '243', '261', '262', '509', '590', '594', '596', '687', '689'],
        'de' => ['49', '43', '423'],
        'es' => ['34', '51', '52', '53', '54', '56', '57', '58', '502', '503', '504', '505', '506', '507', '591', '593', '595', '598'],
        'pt' => ['351', '55', '238', '244', '245', '258', '239'],
    ];

    public function __construct(
        private readonly WhatsappClient $client,
        private readonly \App\Telegram\TelegramClient $telegram,
        private readonly Templates $templates,
        private readonly Outgoing $outgoing,
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $urls,
        private readonly DemoVisit $visit,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'cache.app')] private readonly CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * The step of the demo button tapped in this message, null if it is not one.
     *
     * @param array<mixed> $message
     */
    public static function tapped(array $message): ?string
    {
        $id = \App\Support\Values::at($message, 'interactive', 'button_reply', 'id');

        return \is_string($id) && str_starts_with($id, self::PREFIX) ? substr($id, \strlen(self::PREFIX)) : null;
    }

    public static function language(string $phone): string
    {
        $digits = ltrim($phone, '+');
        foreach ([3, 2] as $length) {
            foreach (self::LANGUAGES as $language => $prefixes) {
                if (\in_array(substr($digits, 0, $length), $prefixes, true)) {
                    return $language;
                }
            }
        }

        return 'en';
    }

    /** The language Telegram gives for the person ("pt-br"…), if germ speaks it; English otherwise. */
    public static function telegramLanguage(?string $code): string
    {
        $language = substr((string) $code, 0, 2);

        return \App\Language\Languages::isOffered($language) ? $language : 'en';
    }

    /** First message of someone unknown on WhatsApp: who writes, and the offer of a demo. At most once a day per number. */
    public function introduce(string $phone): void
    {
        if ($this->firstTime('demo_intro_'.hash('sha256', $phone), 86400)) {
            $this->sendOnWhatsapp($phone, $this->intro(self::language($phone)));
        }
    }

    /**
     * A demo button tapped on WhatsApp: the next step. The same message may come twice from Meta: it is played once.
     *
     * @param string $messageId the id of the received message, at Meta
     */
    public function play(string $phone, string $step, string $messageId): void
    {
        $message = $this->step($step, self::language($phone));
        if (null !== $message && $this->firstTime('demo_step_'.hash('sha256', $messageId), 86400)) {
            $this->sendOnWhatsapp($phone, $message);
        }
    }

    /**
     * Someone unknown writes to the Telegram bot.
     *
     * @param bool $always even if they were already told today (they opened the bot with "Start")
     */
    public function introduceOnTelegram(string $chat, string $language, bool $always = false): void
    {
        if ($this->firstTime('demo_intro_telegram_'.hash('sha256', $chat), 86400) || $always) {
            $message = $this->intro($language);
            array_splice($message, 1, 0, [$this->t('If a schedule coordinator sent you a Telegram link, open it: you will then receive your messages here.', $language)]);
            $this->sendOnTelegram($chat, $message);
        }
    }

    /** A demo button clicked on Telegram: the next step, once per click. */
    public function playOnTelegram(string $chat, string $step, string $language, string $clickId): void
    {
        $message = $this->step($step, $language);
        if (null !== $message && $this->firstTime('demo_click_'.hash('sha256', $clickId), 86400)) {
            $this->sendOnTelegram($chat, $message);
        }
    }

    /**
     * A message of the demo: paragraphs of text, links (["link" => label, "address" => …]) and, last, the reply
     * buttons (["buttons" => [step => title]]).
     *
     * @return list<string|array{link: string, address: string}|array{buttons: array<string, string>}>
     */
    private function intro(string $l): array
    {
        return [
            $this->t('Hello! I am the assistant of germ, the tool that organises the services of a team of volunteers: availability each quarter, reminders before each service, replacements. This number only writes to the people on a schedule.', $l),
            $this->t('Want to see what a volunteer receives? Tap “See a demo”: the messages come one after the other, with the pages of the application. Nothing is saved.', $l),
            ['link' => $this->t('What is germ?', $l), 'address' => $this->link('home', $l)],
            ['buttons' => ['availability' => $this->t('See a demo', $l)]],
        ];
    }

    /** @return list<string|array{link: string, address: string}|array{buttons: array<string, string>}>|null */
    private function step(string $step, string $l): ?array
    {
        $name = DemoVisit::FIRST_NAME;
        $day = static fn (string $date): string => MessageLanguage::day($date, $l);
        $services = $this->visit->services($l);
        [$replacementDay, $replacementDuty] = $this->visit->replacement($l);
        $quarter = MessageLanguage::quarter($this->visit->period(), $l);
        $label = fn (string $key): string => rtrim($this->t($key, $l), " :\u{a0}\u{202f}");

        return match ($step) {
            'availability' => [
                '1/5 · '.$this->t('Once a quarter, the assistant asks each volunteer for their Saturdays. In this demo, you are Camille.', $l),
                $this->templates->fill('disponibilites', [$name, $quarter], $l),
                ['link' => $this->t(FrenchContent::key($this->translator, LinkSending::BUTTON), $l), 'address' => $this->link('demo_availability', $l)],
                ['buttons' => ['services' => $this->t('Next', $l)]],
            ],
            'services' => [
                '2/5 · '.$this->t('Once the schedule is done, each one receives their services of the quarter.', $l),
                $this->templates->fill('services', [$name, $quarter, implode(', ', array_map(static fn (array $s): string => sprintf('%s (%s)', $day($s[0]), $s[1]), $services))], $l),
                ['buttons' => ['reminder' => $this->t('All good', $l)]],
            ],
            'reminder' => [
                $this->say('Thank you! %count% service(s) confirmed.', $l, ['%count%' => (string) \count($services)]),
                '3/5 · '.$this->t('Before each service, a reminder.', $l),
                $this->templates->fill('rappel', [$name, $day($services[1][0]), $services[1][1]], $l),
                ['buttons' => ['confirm' => $this->t('I confirm', $l), 'cancel' => $this->t('I can’t make it', $l)]],
            ],
            'confirm', 'cancel' => [
                $this->say('confirm' === $step ? 'Thank you, it’s confirmed!' : 'Noted: your place is free again, and your coordinator has been told. Thank you for letting us know.', $l),
                '4/5 · '.$this->t('When someone can’t make it, the people available that day who have the role are asked. The first to accept takes the place.', $l),
                $this->templates->fill('remplacement', [$name, DemoVisit::COLLEAGUE, $replacementDuty, $day($replacementDay)], $l),
                ['buttons' => ['replace' => $this->t('I’ll replace', $l), 'decline' => $this->t('Not this time', $l)]],
            ],
            'replace', 'decline' => [
                'replace' === $step
                    ? $this->say('Thank you %name%! Noted: on %date%, you are on %duty%.', $l, ['%name%' => $name, '%date%' => $day($replacementDay), '%duty%' => $replacementDuty])
                    : $this->t('Noted, thank you!', $l),
                '5/5 · '.$this->t('Each one can write to the assistant. It cannot answer, but it keeps the message for the coordinators and sends the personal links:', $l),
                $this->templates->fill('reponse_libre', [], $l),
                ['link' => $label('Your upcoming services:'), 'address' => $this->link('demo_services', $l)],
                ['link' => $label('Change your settings:'), 'address' => $this->link('demo_settings', $l)],
                $this->t('That’s the tour! To receive your own schedule messages, sign up on germ:', $l),
                ['link' => $this->t('Sign up', $l), 'address' => $this->link('home', $l, 'rejoindre')],
                ['buttons' => ['availability' => $this->t('Start again', $l)]],
            ],
            default => null,
        };
    }

    /**
     * WhatsApp: the links in the text, each on its line under its label; the reply buttons under the text.
     *
     * @param list<string|array{link: string, address: string}|array{buttons: array<string, string>}> $message
     */
    private function sendOnWhatsapp(string $phone, array $message): void
    {
        $text = '';
        $buttons = [];
        $afterLink = false;
        foreach ($message as $part) {
            if (\is_string($part)) {
                $text .= ('' === $text ? '' : "\n\n").$part;
                $afterLink = false;
            } elseif (isset($part['link'])) {
                $text .= ($afterLink ? "\n" : "\n\n").'👉 '.$part['link']."\n".$part['address'];
                $afterLink = true;
            } else {
                foreach ($part['buttons'] as $step => $title) {
                    $buttons[self::PREFIX.$step] = $title;
                }
            }
        }
        try {
            $this->client->sendButtons($phone, $text, $buttons);
        } catch (\Throwable $e) {
            $this->logger->warning('WhatsApp demo message not sent: {error}', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Telegram: the links become buttons that open the page, above the reply buttons.
     *
     * @param list<string|array{link: string, address: string}|array{buttons: array<string, string>}> $message
     */
    private function sendOnTelegram(string $chat, array $message): void
    {
        $texts = $buttons = [];
        foreach ($message as $part) {
            if (\is_string($part)) {
                $texts[] = $part;
            } elseif (isset($part['link'])) {
                $buttons[] = ['text' => $part['link'], 'address' => $part['address']];
            } else {
                foreach ($part['buttons'] as $step => $title) {
                    $buttons[] = ['text' => $title, 'response' => self::PREFIX.$step];
                }
            }
        }
        try {
            $this->telegram->send($chat, implode("\n\n", $texts), $buttons);
        } catch (\Throwable $e) {
            $this->logger->warning('Telegram demo message not sent: {error}', ['error' => $e->getMessage()]);
        }
    }

    private function firstTime(string $key, int $seconds): bool
    {
        $item = $this->cache->getItem($key);
        if ($item->isHit()) {
            return false;
        }
        $this->cache->save($item->set(true)->expiresAfter($seconds));

        return true;
    }

    /** @param array<string, string> $values */
    private function t(string $text, string $language, array $values = []): string
    {
        return $this->translator->trans($text, $values, null, $language);
    }

    /**
     * The sentence the real messages use (maybe rewritten in germ).
     *
     * @param array<string, string> $values
     */
    private function say(string $key, string $language, array $values = []): string
    {
        return strtr($this->outgoing->text($key, $language), $values);
    }

    private function link(string $route, string $language, ?string $fragment = null): string
    {
        return $this->urls->generate($route, ['_locale' => $language] + (null === $fragment ? [] : ['_fragment' => $fragment]), UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
