<?php

namespace App\Messagerie\Canaux;

use App\Entity\Personne;
use App\Messagerie\Modeles\EtatDuCanal;
use App\Messagerie\Modeles\ModeleDeMessage;
use App\Planning\Cycle\EnvoiDesLiens;
use App\Whatsapp\ClientWhatsapp;
use App\Whatsapp\EnvoiRefuse;
use App\Whatsapp\ModeleMessage;
use App\Whatsapp\ReglagesWhatsapp;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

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
        return Personne::CANAL_WHATSAPP;
    }

    public function libelle(): string
    {
        return 'WhatsApp';
    }

    public function estConfigure(): bool
    {
        return $this->reglages->estConfigure();
    }

    public function erreurDeTexte(ModeleDeMessage $modele, string $texte): ?string
    {
        if (null === $modele->nomWhatsapp) {
            return mb_strlen($texte) > self::TEXTE_LIBRE_MAX ? sprintf('Le texte dépasse %d caractères.', self::TEXTE_LIBRE_MAX) : null;
        }

        return match (true) {
            mb_strlen($texte) > self::TEXTE_MAX => sprintf('Le texte dépasse %d caractères, la limite de Meta.', self::TEXTE_MAX),
            1 === preg_match('/^\s*\{\{|\}\}[\s\p{P}]*$/u', $texte) => 'Meta refuse un texte qui commence ou finit par une variable {{…}} : ajoutez des mots avant ou après.',
            1 === preg_match('/\}\}\s*\{\{/', $texte) => 'Meta refuse deux variables collées : séparez-les par des mots.',
            default => null,
        };
    }

    public function publier(ModeleDeMessage $modele, string $texte): string
    {
        if (null === $modele->nomWhatsapp) {
            return 'WhatsApp : utilisé dès maintenant (texte libre, sans approbation).';
        }
        if (!$this->reglages->peutGererModele()) {
            return 'WhatsApp : à soumettre à Meta quand le compte WhatsApp sera relié (identifiant du compte et jeton).';
        }
        $chezMeta = $this->client->lireModele($modele->nomWhatsapp, ReglagesWhatsapp::LANGUE);
        if (null !== $chezMeta && self::estAJour($chezMeta, $modele, $texte)) {
            return 'WhatsApp : Meta a déjà ce texte.';
        }
        if (null !== $chezMeta && !$chezMeta->estModifiable()) {
            throw new EnvoiRefuse(sprintf('Meta n’accepte pas de modification pendant que le modèle est %s : soumettez-le plus tard depuis cette page. En attendant, WhatsApp envoie l’ancien texte.', $chezMeta->statutLisible()));
        }
        $this->client->soumettreModele($chezMeta?->id, $modele->nomWhatsapp, ReglagesWhatsapp::LANGUE, $texte, $modele->exemple, $modele->boutons, $modele->lien ? $this->bouton() : null);

        return 'WhatsApp : soumis à Meta ; il sera envoyé dès que Meta l’aura approuvé.';
    }

    public function etatEstLent(ModeleDeMessage $modele): bool
    {
        return null !== $modele->nomWhatsapp && $this->reglages->peutGererModele();
    }

    public function etat(ModeleDeMessage $modele, string $texte): EtatDuCanal
    {
        if (null === $modele->nomWhatsapp) {
            return new EtatDuCanal($this->estConfigure() ? 'ok' : 'neutre', 'Envoyé tel quel, sans modèle à faire approuver : c’est une réponse dans les 24 heures.');
        }
        if (!$this->reglages->peutGererModele()) {
            return new EtatDuCanal('neutre', $this->estConfigure()
                ? 'Pour soumettre ce texte à Meta, renseignez l’identifiant du compte WhatsApp, le jeton et un nom de modèle.'
                : 'WhatsApp n’est pas configuré.');
        }
        try {
            $chezMeta = $this->client->lireModele($modele->nomWhatsapp, ReglagesWhatsapp::LANGUE);
        } catch (EnvoiRefuse $e) {
            return new EtatDuCanal('erreur', 'État chez Meta illisible : '.$e->getMessage());
        }
        $nom = sprintf('Modèle %s chez Meta', $modele->nomWhatsapp);
        if (null === $chezMeta) {
            return new EtatDuCanal('attention', $nom.' : il n’existe pas encore. Ces messages sont refusés tant qu’il n’est pas créé et approuvé.', null, 'Soumettre à Meta');
        }
        $categorie = 'UTILITY' !== $chezMeta->categorie ? sprintf(' Meta l’a classé en catégorie %s, et non « Utilitaire » : le tarif est différent.', $chezMeta->categorie) : null;
        $modifiable = $chezMeta->estModifiable();
        if (!self::estAJour($chezMeta, $modele, $texte)) {
            return new EtatDuCanal('attention',
                $nom.' : '.($chezMeta->texte !== $texte ? 'WhatsApp envoie encore l’ancien texte.' : 'les boutons ont changé dans germ.'),
                $modifiable ? 'Soumettez ce texte pour qu’il soit vérifié.'.$categorie : sprintf('Le modèle est %s : Meta n’accepte pas de modification pour le moment.', $chezMeta->statutLisible()),
                $modifiable ? 'Soumettre à Meta' : null,
                $chezMeta->texte !== $texte ? $chezMeta->texte : null,
            );
        }

        return match ($chezMeta->statut) {
            'APPROVED' => new EtatDuCanal('ok', $nom.' : approuvé. WhatsApp envoie ce texte.', $categorie),
            'PENDING' => new EtatDuCanal('attention', $nom.' : en cours de vérification. Ces messages sont refusés tant qu’il n’est pas approuvé.', $categorie),
            'REJECTED' => new EtatDuCanal('erreur', $nom.' : refusé'.($chezMeta->motif ? ' (motif : '.$chezMeta->motif.')' : '').'. Modifiez le texte et enregistrez-le de nouveau.', $categorie, 'Soumettre de nouveau à Meta'),
            default => new EtatDuCanal('attention', $nom.' : '.$chezMeta->statutLisible().'.', $categorie),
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
