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

    public function textError(MessageTemplate $modele, string $texte): string|TranslatableInterface|null
    {
        if (null === $modele->whatsappName) {
            return mb_strlen($texte) > self::MAX_FREE_TEXT ? t('The text exceeds %n% characters.', ['%n%' => self::MAX_FREE_TEXT]) : null;
        }

        return match (true) {
            mb_strlen($texte) > self::MAX_TEXT => t('The text exceeds %n% characters, Meta’s limit.', ['%n%' => self::MAX_TEXT]),
            1 === preg_match('/^\s*\{\{|\}\}[\s\p{P}]*$/u', $texte) => 'Meta refuses a text that starts or ends with a {{…}} variable: add words before or after.',
            1 === preg_match('/\}\}\s*\{\{/', $texte) => 'Meta refuses two variables side by side: separate them with words.',
            default => null,
        };
    }

    public function publish(MessageTemplate $modele, string $texte): string|TranslatableInterface
    {
        if (null === $modele->whatsappName) {
            return 'WhatsApp: used from now on (free text, no approval).';
        }
        if (!$this->settings->canManageTemplate()) {
            return 'WhatsApp: to be submitted to Meta once the WhatsApp account is linked (account ID and token).';
        }
        $chezMeta = $this->client->readTemplate($modele->whatsappName, WhatsappSettings::LANGUAGE);
        if (null !== $chezMeta && self::isUpToDate($chezMeta, $modele, $texte)) {
            return 'WhatsApp: Meta already has this text.';
        }
        if (null !== $chezMeta && !$chezMeta->isEditable()) {
            throw SendRefused::translatable('Meta accepts no change while the template is %statut%: submit it later from this page. Meanwhile, WhatsApp sends the old text.', ['%statut%' => t($chezMeta->readableStatus())]);
        }
        $this->client->submitTemplate($chezMeta?->id, $modele->whatsappName, WhatsappSettings::LANGUAGE, $texte, $modele->example, $modele->buttons, $modele->link ? $this->button() : null);

        return 'WhatsApp: submitted to Meta; it will be sent once Meta has approved it.';
    }

    public function statusIsSlow(MessageTemplate $modele): bool
    {
        return null !== $modele->whatsappName && $this->settings->canManageTemplate();
    }

    public function status(MessageTemplate $modele, string $texte): ChannelStatus
    {
        if (null === $modele->whatsappName) {
            return new ChannelStatus($this->isConfigured() ? 'ok' : 'neutre', 'Sent as it is, with no template to approve: it is a reply within 24 hours.');
        }
        if (!$this->settings->canManageTemplate()) {
            return new ChannelStatus('neutre', $this->isConfigured()
                ? 'To submit this text to Meta, fill in the WhatsApp account ID, the token and a template name.'
                : 'WhatsApp is not configured.');
        }
        try {
            $chezMeta = $this->client->readTemplate($modele->whatsappName, WhatsappSettings::LANGUAGE);
        } catch (SendRefused $e) {
            return new ChannelStatus('erreur', t('Status at Meta unreadable: %erreur%', ['%erreur%' => Translatable::of($e)]));
        }
        $nom = ['%modele%' => $modele->whatsappName];
        if (null === $chezMeta) {
            return new ChannelStatus('attention', t('Template %modele% at Meta: it does not exist yet. These messages are refused until it is created and approved.', $nom), null, 'Submit to Meta');
        }
        $categorie = 'UTILITY' !== $chezMeta->category ? t('Meta classified it in category %categorie%, not “Utility”: the price is different.', ['%categorie%' => $chezMeta->category]) : null;
        $modifiable = $chezMeta->isEditable();
        if (!self::isUpToDate($chezMeta, $modele, $texte)) {
            return new ChannelStatus('attention',
                $chezMeta->text !== $texte ? t('Template %modele% at Meta: WhatsApp still sends the old text.', $nom) : t('Template %modele% at Meta: the buttons have changed in germ.', $nom),
                $modifiable ? new Phrases('Submit this text to have it checked.', $categorie) : t('The template is %statut%: Meta accepts no change for the moment.', ['%statut%' => t($chezMeta->readableStatus())]),
                $modifiable ? 'Submit to Meta' : null,
                $chezMeta->text !== $texte ? $chezMeta->text : null,
            );
        }

        return match ($chezMeta->status) {
            'APPROVED' => new ChannelStatus('ok', t('Template %modele% at Meta: approved. WhatsApp sends this text.', $nom), $categorie),
            'PENDING' => new ChannelStatus('attention', t('Template %modele% at Meta: under review. These messages are refused until it is approved.', $nom), $categorie),
            'REJECTED' => new ChannelStatus('erreur', $chezMeta->reason
                ? t('Template %modele% at Meta: refused (reason: %motif%). Change the text and save it again.', [...$nom, '%motif%' => $chezMeta->reason])
                : t('Template %modele% at Meta: refused. Change the text and save it again.', $nom), $categorie, 'Submit to Meta again'),
            default => new ChannelStatus('attention', t('Template %modele% at Meta: %statut%.', [...$nom, '%statut%' => t($chezMeta->readableStatus())]), $categorie),
        };
    }

    private static function isUpToDate(WhatsappTemplate $chezMeta, MessageTemplate $modele, string $texte): bool
    {
        // Meta rend le bouton lien d'abord, puis les réponses rapides.
        $boutons = [...($modele->link ? [LinkSending::BUTTON] : []), ...$modele->buttons];

        return $chezMeta->text === $texte && \in_array($chezMeta->buttons, [null, $boutons], true);
    }

    /** Le bouton lien vers la page des disponibilités ; Meta veut une adresse d'exemple. */
    private function button(): array
    {
        $adresse = $this->urls->generate('availability', ['_locale' => 'fr', 'jeton' => 'JETON'], UrlGeneratorInterface::ABSOLUTE_URL);

        return ['texte' => LinkSending::BUTTON, 'adresse' => str_replace('JETON', '{{1}}', $adresse), 'exemple' => str_replace('JETON', 'exemple', $adresse)];
    }
}
