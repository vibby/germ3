<?php

namespace App\Messaging\Channels;

use App\Entity\Person;
use App\Language\Phrases;
use App\Language\Translatable;
use App\Messaging\MessageLanguage;
use App\Messaging\Templates\ChannelStatus;
use App\Messaging\Templates\MessageTemplate;
use App\Whatsapp\SendRefused;
use App\Whatsapp\WhatsappClient;
use App\Whatsapp\WhatsappSettings;
use App\Whatsapp\WhatsappTemplate;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatableInterface;

use function Symfony\Component\Translation\t;

/**
 * WhatsApp: outside a reply within 24 hours, a message follows a template
 * Meta has approved, one version per language under the same name. Changing
 * the text means submitting that version again; until it is approved,
 * WhatsApp sends the old one.
 */
final class WhatsappChannel implements MessageChannel
{
    /** Meta's limit for a template body; 4,096 for free text. */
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
        return Person::CHANNEL_WHATSAPP;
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

    public function publish(MessageTemplate $template, string $text): string
    {
        if (null === $template->whatsappName) {
            return 'WhatsApp: used from now on (free text, no approval).';
        }
        if (!$this->settings->canManageTemplate()) {
            return 'WhatsApp: to be submitted to Meta once the WhatsApp account is linked (account ID and token).';
        }
        $atMeta = $this->client->readTemplate($template->whatsappName, MessageLanguage::meta($template->language));
        if (null !== $atMeta && self::isUpToDate($atMeta, $template, $text)) {
            return 'WhatsApp: Meta already has this text.';
        }
        if (null !== $atMeta && !$atMeta->isEditable()) {
            throw SendRefused::translatable('Meta accepts no change while the template is %status%: submit it later from this page. Meanwhile, WhatsApp sends the old text.', ['%status%' => t($atMeta->readableStatus())]);
        }
        $this->client->submitTemplate($atMeta?->id, $template->whatsappName, MessageLanguage::meta($template->language), $text, $template->example, $template->buttons, $template->link ? $this->button($template) : null);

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
            $atMeta = $this->client->readTemplate($template->whatsappName, MessageLanguage::meta($template->language));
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

    /**
     * In a word, where the version of the template's language stands at Meta, for the list of messages.
     *
     * @param array<string, WhatsappTemplate>|false|null $versions every language at Meta, read once with versions()
     *                                                             for several languages; false: unreadable; null: read now
     *
     * @return array{tone: string, label: string, toSubmit: bool} toSubmit: Meta lacks this text and would take it now
     */
    public function versionState(MessageTemplate $template, string $text, array|false|null $versions = null): array
    {
        $versions ??= $this->versions($template);
        if (false === $versions) {
            return ['tone' => 'error', 'label' => 'unreadable', 'toSubmit' => false];
        }
        $atMeta = $versions[MessageLanguage::meta($template->language)] ?? null;
        if (null === $atMeta) {
            return ['tone' => 'neutral', 'label' => 'not submitted', 'toSubmit' => true];
        }
        if (!self::isUpToDate($atMeta, $template, $text)) {
            return ['tone' => 'warning', 'label' => 'old text at Meta', 'toSubmit' => $atMeta->isEditable()];
        }

        return [
            'tone' => match ($atMeta->status) {
                'APPROVED' => 'ok', 'REJECTED' => 'error', default => 'warning',
            },
            'label' => $atMeta->readableStatus(),
            'toSubmit' => 'REJECTED' === $atMeta->status,
        ];
    }

    /**
     * Every language of the template at Meta, in one call; false if Meta cannot be read.
     *
     * @return array<string, WhatsappTemplate>|false
     */
    public function versions(MessageTemplate $template): array|false
    {
        if (null === $template->whatsappName) {
            return [];
        }
        try {
            return $this->client->readTemplates($template->whatsappName);
        } catch (SendRefused) {
            return false;
        }
    }

    private static function isUpToDate(WhatsappTemplate $atMeta, MessageTemplate $template, string $text): bool
    {
        // Meta returns the link button first, then the quick replies.
        $buttons = [...($template->link ? [$template->linkButton] : []), ...$template->buttons];

        return $atMeta->text === $text && \in_array($atMeta->buttons, [null, $buttons], true);
    }

    /**
     * The link button to the availability page, in the template's language; Meta wants an example address.
     *
     * @return array{text: string, address: string, example: string}
     */
    private function button(MessageTemplate $template): array
    {
        $address = $this->urls->generate($template->linkRoute, ['_locale' => $template->language, 'token' => 'JETON'], UrlGeneratorInterface::ABSOLUTE_URL);

        return ['text' => $template->linkButton, 'address' => str_replace('JETON', '{{1}}', $address), 'example' => str_replace('JETON', 'exemple', $address)];
    }
}
