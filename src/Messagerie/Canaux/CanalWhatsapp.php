<?php

namespace App\Messagerie\Canaux;

use App\Entity\Person;
use App\Langue\Phrases;
use App\Langue\Traduisible;
use App\Messagerie\Modeles\EtatDuCanal;
use App\Messagerie\Modeles\ModeleDeMessage;
use App\Planning\Cycle\EnvoiDesLiens;
use App\Whatsapp\ClientWhatsapp;
use App\Whatsapp\EnvoiRefuse;
use App\Whatsapp\ModeleMessage;
use App\Whatsapp\ReglagesWhatsapp;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatableInterface;

use function Symfony\Component\Translation\t;

/**
 * WhatsApp : hors réponse dans les 24 heures, un message suit un modèle que
 * Meta a approuvé. Changer le texte, c'est soumettre de nouveau le modèle ;
 * jusqu'à l'approbation, WhatsApp envoie l'ancien.
 */
final class CanalWhatsapp implements CanalDeMessages
{
    /** Limite de Meta pour le corps d'un modèle ; 4 096 pour un texte libre. */
    public const TEXTE_MAX = 1024;
    public const TEXTE_LIBRE_MAX = 4096;

    public function __construct(
        private readonly ReglagesWhatsapp $reglages,
        private readonly ClientWhatsapp $client,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function code(): string
    {
        return \App\Entity\Person::CHANNEL_WHATSAPP;
    }

    public function libelle(): string
    {
        return 'WhatsApp';
    }

    public function estConfigure(): bool
    {
        return $this->reglages->estConfigure();
    }

    public function erreurDeTexte(ModeleDeMessage $modele, string $texte): string|TranslatableInterface|null
    {
        if (null === $modele->nomWhatsapp) {
            return mb_strlen($texte) > self::TEXTE_LIBRE_MAX ? t('The text exceeds %n% characters.', ['%n%' => self::TEXTE_LIBRE_MAX]) : null;
        }

        return match (true) {
            mb_strlen($texte) > self::TEXTE_MAX => t('The text exceeds %n% characters, Meta’s limit.', ['%n%' => self::TEXTE_MAX]),
            1 === preg_match('/^\s*\{\{|\}\}[\s\p{P}]*$/u', $texte) => 'Meta refuses a text that starts or ends with a {{…}} variable: add words before or after.',
            1 === preg_match('/\}\}\s*\{\{/', $texte) => 'Meta refuses two variables side by side: separate them with words.',
            default => null,
        };
    }

    public function publier(ModeleDeMessage $modele, string $texte): string|TranslatableInterface
    {
        if (null === $modele->nomWhatsapp) {
            return 'WhatsApp: used from now on (free text, no approval).';
        }
        if (!$this->reglages->peutGererModele()) {
            return 'WhatsApp: to be submitted to Meta once the WhatsApp account is linked (account ID and token).';
        }
        $chezMeta = $this->client->lireModele($modele->nomWhatsapp, ReglagesWhatsapp::LANGUE);
        if (null !== $chezMeta && self::estAJour($chezMeta, $modele, $texte)) {
            return 'WhatsApp: Meta already has this text.';
        }
        if (null !== $chezMeta && !$chezMeta->estModifiable()) {
            throw EnvoiRefuse::traduisible('Meta accepts no change while the template is %statut%: submit it later from this page. Meanwhile, WhatsApp sends the old text.', ['%statut%' => t($chezMeta->statutLisible())]);
        }
        $this->client->soumettreModele($chezMeta?->id, $modele->nomWhatsapp, ReglagesWhatsapp::LANGUE, $texte, $modele->exemple, $modele->boutons, $modele->lien ? $this->bouton() : null);

        return 'WhatsApp: submitted to Meta; it will be sent once Meta has approved it.';
    }

    public function etatEstLent(ModeleDeMessage $modele): bool
    {
        return null !== $modele->nomWhatsapp && $this->reglages->peutGererModele();
    }

    public function etat(ModeleDeMessage $modele, string $texte): EtatDuCanal
    {
        if (null === $modele->nomWhatsapp) {
            return new EtatDuCanal($this->estConfigure() ? 'ok' : 'neutre', 'Sent as it is, with no template to approve: it is a reply within 24 hours.');
        }
        if (!$this->reglages->peutGererModele()) {
            return new EtatDuCanal('neutre', $this->estConfigure()
                ? 'To submit this text to Meta, fill in the WhatsApp account ID, the token and a template name.'
                : 'WhatsApp is not configured.');
        }
        try {
            $chezMeta = $this->client->lireModele($modele->nomWhatsapp, ReglagesWhatsapp::LANGUE);
        } catch (EnvoiRefuse $e) {
            return new EtatDuCanal('erreur', t('Status at Meta unreadable: %erreur%', ['%erreur%' => Traduisible::de($e)]));
        }
        $nom = ['%modele%' => $modele->nomWhatsapp];
        if (null === $chezMeta) {
            return new EtatDuCanal('attention', t('Template %modele% at Meta: it does not exist yet. These messages are refused until it is created and approved.', $nom), null, 'Submit to Meta');
        }
        $categorie = 'UTILITY' !== $chezMeta->categorie ? t('Meta classified it in category %categorie%, not “Utility”: the price is different.', ['%categorie%' => $chezMeta->categorie]) : null;
        $modifiable = $chezMeta->estModifiable();
        if (!self::estAJour($chezMeta, $modele, $texte)) {
            return new EtatDuCanal('attention',
                $chezMeta->texte !== $texte ? t('Template %modele% at Meta: WhatsApp still sends the old text.', $nom) : t('Template %modele% at Meta: the buttons have changed in germ.', $nom),
                $modifiable ? new Phrases('Submit this text to have it checked.', $categorie) : t('The template is %statut%: Meta accepts no change for the moment.', ['%statut%' => t($chezMeta->statutLisible())]),
                $modifiable ? 'Submit to Meta' : null,
                $chezMeta->texte !== $texte ? $chezMeta->texte : null,
            );
        }

        return match ($chezMeta->statut) {
            'APPROVED' => new EtatDuCanal('ok', t('Template %modele% at Meta: approved. WhatsApp sends this text.', $nom), $categorie),
            'PENDING' => new EtatDuCanal('attention', t('Template %modele% at Meta: under review. These messages are refused until it is approved.', $nom), $categorie),
            'REJECTED' => new EtatDuCanal('erreur', $chezMeta->motif
                ? t('Template %modele% at Meta: refused (reason: %motif%). Change the text and save it again.', [...$nom, '%motif%' => $chezMeta->motif])
                : t('Template %modele% at Meta: refused. Change the text and save it again.', $nom), $categorie, 'Submit to Meta again'),
            default => new EtatDuCanal('attention', t('Template %modele% at Meta: %statut%.', [...$nom, '%statut%' => t($chezMeta->statutLisible())]), $categorie),
        };
    }

    private static function estAJour(ModeleMessage $chezMeta, ModeleDeMessage $modele, string $texte): bool
    {
        // Meta rend le bouton lien d'abord, puis les réponses rapides.
        $boutons = [...($modele->lien ? [EnvoiDesLiens::BOUTON] : []), ...$modele->boutons];

        return $chezMeta->texte === $texte && \in_array($chezMeta->boutons, [null, $boutons], true);
    }

    /** Le bouton lien vers la page des disponibilités ; Meta veut une adresse d'exemple. */
    private function bouton(): array
    {
        $adresse = $this->urls->generate('disponibilites', ['jeton' => 'JETON'], UrlGeneratorInterface::ABSOLUTE_URL);

        return ['texte' => EnvoiDesLiens::BOUTON, 'adresse' => str_replace('JETON', '{{1}}', $adresse), 'exemple' => str_replace('JETON', 'exemple', $adresse)];
    }
}
