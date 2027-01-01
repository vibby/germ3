<?php

namespace App\Messaging;

use App\Language\InLanguage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A sentence sent to a person (a thank-you, a confirmation, an e-mail subject), in their language,
 * whatever the language of the page or the task that sends it.
 */
final class Outgoing
{
    /** Every sentence sent this way, for the translation review page (a test checks the list is whole). */
    public const SENTENCES = [
        'Thank you! There was nothing more to confirm.',
        'Thank you! %count% service(s) confirmed.',
        'You are no longer on the schedule that day. Thank you all the same!',
        'Thank you, it’s confirmed!',
        'Noted: your place is free again, and your coordinator has been told. Thank you for letting us know.',
        'This service is no longer yours.',
        'It was already noted.',
        'Thank you %name%! The place on %date% is already taken.',
        'Thank you %name%! A coordinator has already found someone for %date%.',
        'Thank you %name%! You are already on the schedule on %date%, a coordinator will look into it.',
        'Thank you %name%! A coordinator will get back to you about %date%.',
        'Thank you %name%! Noted: on %date%, you are on %duty%.',
        'It’s settled for %date%, someone has taken the place. Thank you %name%!',
        'Schedule: reminder for %date%',
        'Schedule: a place to take over on %date%',
        'Schedule: your availability',
        'Schedule: your services for the quarter',
        'Schedule: %text%',
        'These links are personal: do not forward this e-mail.',
        'Your upcoming services',
        'Change your settings',
        'My services (germ)',
        "%duty%: confirmed.\nCan’t come? Tell the schedule assistant, or use your services page.",
        "%duty%: not confirmed yet.\nCan’t come? Tell the schedule assistant, or use your services page.",
        'Schedule: an exchange of services offered',
        'Schedule: thank you for this quarter!',
        'This exchange is no longer possible: the services have changed in the meantime.',
        'An exchange is already offered for this service: wait for the answer, or cancel it.',
        '%name% could not be told: the exchange is not offered. Ask your coordinator.',
        'Exchange offered to %name%: you will get their answer here and by message.',
        'This exchange is no longer waiting for your answer.',
        'Thank you! The schedule could not be changed automatically: a coordinator will take care of it.',
        '%name% accepted the exchange: you are now on the schedule on %date%.',
        'Thank you! Exchange done: you are now on the schedule on %date%.',
        '%name% cannot exchange this time. Your service on %date% stays yours.',
        'Noted, thank you for answering.',
        'Exchange cancelled.',
    ];

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly \App\Settings\Settings $settings,
    ) {
    }

    /** @param array<string, string|int> $values */
    public function to(\App\Entity\Person $person, string $text, array $values = []): string
    {
        $language = InLanguage::of($person);
        $own = $this->own($text, $language);

        return null === $own
            ? $this->translator->trans($text, $values, null, $language)
            : strtr($own, array_map(static fn (string|int $v): string => (string) $v, $values));
    }

    /** The sentence in a language, with its %values% still in it: the one saved in germ, or the translation shipped. */
    public function text(string $key, string $language): string
    {
        return $this->own($key, $language) ?? $this->translator->trans($key, [], null, $language);
    }

    public function isModified(string $key, string $language): bool
    {
        return null !== $this->own($key, $language);
    }

    /** Keeps a corrected sentence; the shipped translation again if it is the same. */
    public function save(string $key, string $language, string $text): void
    {
        $this->settings->write(self::setting($key, $language), $text === $this->translator->trans($key, [], null, $language) ? '' : $text);
    }

    private function own(string $key, string $language): ?string
    {
        $text = $this->settings->read(self::setting($key, $language));

        return null === $text || '' === $text ? null : $text;
    }

    private static function setting(string $key, string $language): string
    {
        return 'sentence_'.$language.'_'.sha1($key);
    }
}
