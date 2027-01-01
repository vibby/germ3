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
    ];

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /** @param array<string, string|int> $values */
    public function to(\App\Entity\Person $person, string $text, array $values = []): string
    {
        return $this->translator->trans($text, $values, null, InLanguage::of($person));
    }
}
