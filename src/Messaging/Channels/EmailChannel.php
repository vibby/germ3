<?php

namespace App\Messaging\Channels;

use App\Entity\Person;
use App\Messaging\Templates\ChannelStatus;
use App\Messaging\Templates\MessageTemplate;
use Symfony\Contracts\Translation\TranslatableInterface;

/** E-mail : le texte part tel quel ; chaque bouton devient un lien personnel. */
final class EmailChannel implements MessageChannel
{
    public function code(): string
    {
        return \App\Entity\Person::CHANNEL_EMAIL;
    }

    public function label(): string
    {
        return 'E-mail';
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function textError(MessageTemplate $modele, string $texte): string|TranslatableInterface|null
    {
        return null;
    }

    public function publish(MessageTemplate $modele, string $texte): string|TranslatableInterface
    {
        return 'E-mail: used from now on.';
    }

    public function statusIsSlow(MessageTemplate $modele): bool
    {
        return false;
    }

    public function status(MessageTemplate $modele, string $texte): ChannelStatus
    {
        return new ChannelStatus('ok', 'Used from now on. Each button becomes a link to a confirmation page.');
    }
}
