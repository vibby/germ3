<?php

namespace App\Whatsapp;

use App\Demo\DemoVisit;
use App\Messaging\MessageLanguage;
use App\Messaging\Outgoing;
use App\Messaging\Templates\Templates;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Someone the schedule does not know writes to the number: the assistant says what it is, with the link to the home
 * page and a "See a demo" button. The demo then plays the classic messages a volunteer receives (availability,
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

    /** First message of someone unknown: who writes, and the offer of a demo. At most once a day per number. */
    public function introduce(string $phone): void
    {
        $seen = $this->cache->getItem('demo_intro_'.hash('sha256', $phone));
        if ($seen->isHit()) {
            return;
        }
        $this->cache->save($seen->set(true)->expiresAfter(86400));
        $language = self::language($phone);
        $this->send($phone, $this->t('Hello! I am the assistant of germ, the tool that organises the services of a team of volunteers: availability each quarter, reminders before each service, replacements. This number only writes to the people on a schedule.', $language)
            ."\n\n".$this->t('To find out more: %link%', $language, ['%link%' => $this->link('home', $language)])
            ."\n\n".$this->t('Want to see what a volunteer receives? Tap “See a demo”: the messages come one after the other, with the pages of the application. Nothing is saved.', $language),
            ['availability' => $this->t('See a demo', $language)]);
    }

    /**
     * A demo button tapped: the next step. The same message may come twice from Meta: it is played once.
     *
     * @param string $messageId the id of the received message, at Meta
     */
    public function play(string $phone, string $step, string $messageId): void
    {
        $done = $this->cache->getItem('demo_step_'.hash('sha256', $messageId));
        if ($done->isHit()) {
            return;
        }
        $this->cache->save($done->set(true)->expiresAfter(86400));
        $l = self::language($phone);
        $name = DemoVisit::FIRST_NAME;
        $day = static fn (string $date): string => MessageLanguage::day($date, $l);
        $services = $this->visit->services($l);
        [$replacementDay, $replacementDuty] = $this->visit->replacement($l);
        $quarter = MessageLanguage::quarter($this->visit->period(), $l);

        match ($step) {
            'availability' => $this->send($phone, '1/5 · '.$this->t('Once a quarter, the assistant asks each volunteer for their Saturdays. In this demo, you are Camille.', $l)
                ."\n\n".$this->templates->fill('disponibilites', [$name, $quarter], $l)
                ."\n\n👉 ".$this->link('demo_availability', $l),
                ['services' => $this->t('Next', $l)]),
            'services' => $this->send($phone, '2/5 · '.$this->t('Once the schedule is done, each one receives their services of the quarter.', $l)
                ."\n\n".$this->templates->fill('services', [$name, $quarter, implode(', ', array_map(static fn (array $s): string => sprintf('%s (%s)', $day($s[0]), $s[1]), $services))], $l),
                ['reminder' => $this->t('All good', $l)]),
            'reminder' => $this->send($phone, $this->say('Thank you! %count% service(s) confirmed.', $l, ['%count%' => (string) \count($services)])
                ."\n\n3/5 · ".$this->t('Before each service, a reminder.', $l)
                ."\n\n".$this->templates->fill('rappel', [$name, $day($services[1][0]), $services[1][1]], $l),
                ['confirm' => $this->t('I confirm', $l), 'cancel' => $this->t('I can’t make it', $l)]),
            'confirm', 'cancel' => $this->send($phone, $this->say('confirm' === $step ? 'Thank you, it’s confirmed!' : 'Noted: your place is free again, and your coordinator has been told. Thank you for letting us know.', $l)
                ."\n\n4/5 · ".$this->t('When someone can’t make it, the people available that day who have the role are asked. The first to accept takes the place.', $l)
                ."\n\n".$this->templates->fill('remplacement', [$name, DemoVisit::COLLEAGUE, $replacementDuty, $day($replacementDay)], $l),
                ['replace' => $this->t('I’ll replace', $l), 'decline' => $this->t('Not this time', $l)]),
            'replace', 'decline' => $this->send($phone, ('replace' === $step
                    ? $this->say('Thank you %name%! Noted: on %date%, you are on %duty%.', $l, ['%name%' => $name, '%date%' => $day($replacementDay), '%duty%' => $replacementDuty])
                    : $this->t('Noted, thank you!', $l))
                ."\n\n5/5 · ".$this->t('Each one can write to the assistant. It cannot answer, but it keeps the message for the coordinators and sends the personal links:', $l)
                ."\n\n".$this->templates->fill('reponse_libre', [], $l)
                ."\n".$this->t('Your upcoming services:', $l).' '.$this->link('demo_services', $l)
                ."\n".$this->t('Change your settings:', $l).' '.$this->link('demo_settings', $l)
                ."\n\n".$this->t('That’s the tour! To organise your team’s services with germ: %link%', $l, ['%link%' => $this->link('home', $l)]),
                ['availability' => $this->t('Start again', $l)]),
            default => null,
        };
    }

    /** @param array<string, string> $buttons */
    private function send(string $phone, string $text, array $buttons): void
    {
        try {
            $ids = [];
            foreach ($buttons as $step => $title) {
                $ids[self::PREFIX.$step] = $title;
            }
            $this->client->sendButtons($phone, $text, $ids);
        } catch (\Throwable $e) {
            $this->logger->warning('WhatsApp demo message not sent: {error}', ['error' => $e->getMessage()]);
        }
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

    private function link(string $route, string $language): string
    {
        return $this->urls->generate($route, ['_locale' => $language], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
