<?php

namespace App\Messaging\Channels;

use App\Entity\Person;
use App\Language\Phrases;
use App\Language\Translatable;
use App\Messaging\Templates\ChannelStatus;
use App\Messaging\Templates\MessageTemplate;
use App\Planning\Cycle\LinkSending;
use App\Whatsapp\WhatsappClient;
use App\Whatsapp\SendRefused;
use App\Whatsapp\WhatsappTemplate;
use App\Whatsapp\WhatsappSettings;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatableInterface;

use function Symfony\Component\Translation\t;

/**
 * WhatsApp : hors réponse dans les 24 heures, un message suit un modèle que
 * Meta a approuvé. Changer le texte, c'est soumettre de nouveau le modèle ;
 * jusqu'à l'approbation, WhatsApp envoie l'ancien.
 */
final class WhatsappChannel implements MessageChannel
{
    /** Limite de Meta pour le corps d'un modèle ; 4 096 pour un texte libre. */
    public const MAX_TEXT = 1024;
    public const MAX_FREE_TEXT = 4096;

    public function __construct(
        private readonly WhatsappSettings $settings,
        private readonly WhatsappClient $client,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function code(): string
    {
        return \App\Entity\Person::CHANNEL_WHATSAPP;
    }

    public function label(): string
    {
        return 'WhatsApp';
    }

    public function isConfigured(): bool
    {
        return $this->settings->isConfigured();
    }

    public function textError(MessageTemplate $template, string $text): string|TranslatableInterface|null
    {
        if (null === $template->whatsappName) {
            return mb_strlen($text) > self::MAX_FREE_TEXT ? t('The text exceeds %n% characters.', ['%n%' => self::MAX_FREE_TEXT]) : null;
        }

        return match (true) {
            mb_strlen($text) > self::MAX_TEXT => t('The text exceeds %n% characters, Meta’s limit.', ['%n%' => self::MAX_TEXT]),
            1 === preg_match('/^\s*\{\{|\}\}[\s\p{P}]*$/u', $text) => 'Meta refuses a text that starts or ends with a {{…}} variable: add words before or after.',
            1 === preg_match('/\}\}\s*\{\{/', $text) => 'Meta refuses two variables side by side: separate them with words.',
            default => null,
        };
    }

    public function publish(MessageTemplate $template, string $text): string|TranslatableInterface
    {
        if (null === $template->whatsappName) {
            return 'WhatsApp: used from now on (free text, no approval).';
        }
        if (!$this->settings->canManageTemplate()) {
            return 'WhatsApp: to be submitted to Meta once the WhatsApp account is linked (account ID and token).';
        }
        $atMeta = $this->client->readTemplate($template->whatsappName, WhatsappSettings::LANGUAGE);
        if (null !== $atMeta && self::isUpToDate($atMeta, $template, $text)) {
            return 'WhatsApp: Meta already has this text.';
        }
        if (null !== $atMeta && !$atMeta->isEditable()) {
            throw SendRefused::translatable('Meta accepts no change while the template is %status%: submit it later from this page. Meanwhile, WhatsApp sends the old text.', ['%status%' => t($atMeta->readableStatus())]);
        }
        $this->client->submitTemplate($atMeta?->id, $template->whatsappName, WhatsappSettings::LANGUAGE, $text, $template->example, $template->buttons, $template->link ? $this->button() : null);

        return 'WhatsApp: submitted to Meta; it will be sent once Meta has approved it.';
    }

    public function statusIsSlow(MessageTemplate $template): bool
    {
        return null !== $template->whatsappName && $this->settings->canManageTemplate();
    }

    public function status(MessageTemplate $template, string $text): ChannelStatus
    {
        if (null === $template->whatsappName) {
            return new ChannelStatus($this->isConfigured() ? 'ok' : 'neutral', 'Sent as it is, with no template to approve: it is a reply within 24 hours.');
        }
        if (!$this->settings->canManageTemplate()) {
            return new ChannelStatus('neutral', $this->isConfigured()
                ? 'To submit this text to Meta, fill in the WhatsApp account ID, the token and a template name.'
                : 'WhatsApp is not configured.');
        }
        try {
            $atMeta = $this->client->readTemplate($template->whatsappName, WhatsappSettings::LANGUAGE);
        } catch (SendRefused $e) {
            return new ChannelStatus('error', t('Status at Meta unreadable: %error%', ['%error%' => Translatable::of($e)]));
        }
        $name = ['%template%' => $template->whatsappName];
        if (null === $atMeta) {
            return new ChannelStatus('warning', t('Template %template% at Meta: it does not exist yet. These messages are refused until it is created and approved.', $name), null, 'Submit to Meta');
        }
        $category = 'UTILITY' !== $atMeta->category ? t('Meta classified it in category %category%, not “Utility”: the price is different.', ['%category%' => $atMeta->category]) : null;
        $editable = $atMeta->isEditable();
        if (!self::isUpToDate($atMeta, $template, $text)) {
            return new ChannelStatus('warning',
                $atMeta->text !== $text ? t('Template %template% at Meta: WhatsApp still sends the old text.', $name) : t('Template %template% at Meta: the buttons have changed in germ.', $name),
                $editable ? new Phrases('Submit this text to have it checked.', $category) : t('The template is %status%: Meta accepts no change for the moment.', ['%status%' => t($atMeta->readableStatus())]),
                $editable ? 'Submit to Meta' : null,
                $atMeta->text !== $text ? $atMeta->text : null,
            );
        }

        return match ($atMeta->status) {
            'APPROVED' => new ChannelStatus('ok', t('Template %template% at Meta: approved. WhatsApp sends this text.', $name), $category),
            'PENDING' => new ChannelStatus('warning', t('Template %template% at Meta: under review. These messages are refused until it is approved.', $name), $category),
            'REJECTED' => new ChannelStatus('error', $atMeta->reason
                ? t('Template %template% at Meta: refused (reason: %reason%). Change the text and save it again.', [...$name, '%reason%' => $atMeta->reason])
                : t('Template %template% at Meta: refused. Change the text and save it again.', $name), $category, 'Submit to Meta again'),
            default => new ChannelStatus('warning', t('Template %template% at Meta: %status%.', [...$name, '%status%' => t($atMeta->readableStatus())]), $category),
        };
    }

    private static function isUpToDate(WhatsappTemplate $atMeta, MessageTemplate $template, string $text): bool
    {
        // Meta rend le bouton lien d'abord, puis les réponses rapides.
        $buttons = [...($template->link ? [LinkSending::BUTTON] : []), ...$template->buttons];

        return $atMeta->text === $text && \in_array($atMeta->buttons, [null, $buttons], true);
    }

    /** Le bouton lien vers la page des disponibilités ; Meta veut une adresse d'exemple. */
    private function button(): array
    {
        $address = $this->urls->generate('availability', ['_locale' => 'fr', 'token' => 'JETON'], UrlGeneratorInterface::ABSOLUTE_URL);

        return ['text' => LinkSending::BUTTON, 'address' => str_replace('JETON', '{{1}}', $address), 'exemple' => str_replace('JETON', 'exemple', $address)];
    }
}
