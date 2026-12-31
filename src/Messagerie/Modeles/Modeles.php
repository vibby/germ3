<?php

namespace App\Messagerie\Modeles;

use App\Entity\Personne;
use App\Messagerie\EspacePersonnel;
use App\Planning\Cycle\EnvoiDesLiens;
use App\Planning\Cycle\EnvoiDesSabbats;
use App\Reglages\Reglages;
use App\Whatsapp\Rappels;
use App\Whatsapp\ReglagesWhatsapp;
use App\Whatsapp\Remplacements;
use App\Whatsapp\Reponses;
use Symfony\Contracts\Translation\TranslatableInterface;

use function Symfony\Component\Translation\t;

/**
 * Les messages de l'assistant et leur texte, le même pour tous les canaux.
 * Un texte modifié est gardé dans les réglages ; sinon, celui de départ.
 */
final class Modeles
{
    public const CODES = ['rappel', 'disponibilites', 'services', 'remplacement', 'reponse_libre'];

    public function __construct(
        private readonly Reglages $reglages,
        private readonly ReglagesWhatsapp $whatsapp,
    ) {
    }

    /** @return array<string, ModeleDeMessage> */
    public function tous(): array
    {
        $modeles = [];
        foreach (self::CODES as $code) {
            $modeles[$code] = $this->modele($code);
        }

        return $modeles;
    }

    public function existe(string $code): bool
    {
        return \in_array($code, self::CODES, true);
    }

    public function modele(string $code): ModeleDeMessage
    {
        return match ($code) {
            'rappel' => new ModeleDeMessage(
                'rappel', 'Rappel avant un service', 'Deux semaines puis trois jours avant le service, à chaque personne placée.',
                'Le bouton « '.Reponses::BOUTON_NON.' » libère la place : le responsable est prévenu et la place est proposée aux personnes disponibles.',
                Rappels::TEXTE, ['le prénom', 'la date', 'le ou les postes'], Rappels::EXEMPLE, [Reponses::BOUTON_OUI, Reponses::BOUTON_NON], false,
                $this->whatsapp->modele(), 'Planning : rappel pour le samedi 2 janv.',
            ),
            'disponibilites' => new ModeleDeMessage(
                'disponibilites', 'Lien des disponibilités', 'Un mois avant chaque trimestre, à chaque personne au planning.',
                'Le bouton ouvre la page personnelle où la personne dit ses samedis.',
                EnvoiDesLiens::TEXTE, ['le prénom', 'le trimestre'], EnvoiDesLiens::EXEMPLE, [], true,
                EnvoiDesLiens::MODELE, 'Planning : tes disponibilités',
            ),
            'services' => new ModeleDeMessage(
                'services', 'Services du trimestre', 'Quinze jours avant chaque trimestre, à chaque personne placée.',
                '« '.EnvoiDesSabbats::BOUTON_OUI.' » confirme toutes ses places ; le bouton lien ouvre ses disponibilités : un samedi où elle n’est plus disponible est proposé à d’autres.',
                EnvoiDesSabbats::TEXTE, ['le prénom', 'le trimestre', 'la liste des services'], EnvoiDesSabbats::EXEMPLE, [EnvoiDesSabbats::BOUTON_OUI], true,
                EnvoiDesSabbats::MODELE, 'Planning : tes services du trimestre',
            ),
            'remplacement' => new ModeleDeMessage(
                'remplacement', 'Demande de remplacement', 'Après un désistement, aux personnes qui peuvent remplacer.',
                'La première qui répond « '.Remplacements::BOUTON_OUI.' » prend la place, dans germ et dans le Google Sheet ; les autres sont remerciées. Sans volontaire après 48 heures, ou la veille au soir, le responsable est prévenu.',
                Remplacements::TEXTE, ['le prénom', 'la personne empêchée', 'le poste', 'la date'], Remplacements::EXEMPLE, [Remplacements::BOUTON_OUI, Remplacements::BOUTON_NON], false,
                Remplacements::MODELE, 'Planning : une place à reprendre le samedi 2 janv.',
            ),
            'reponse_libre' => new ModeleDeMessage(
                'reponse_libre', 'Réponse à un message écrit', 'Quand une personne écrit à l’assistant, au plus une fois par heure.',
                'Le message de la personne reste dans Messages. Ses deux liens personnels sont ajoutés après le texte.',
                EspacePersonnel::TEXTE, [], [], [], false,
                null, '', [Personne::CANAL_WHATSAPP, Personne::CANAL_TELEGRAM],
                ['Tes prochains services : https://…/mes-services/…', 'Modifier tes paramètres : https://…/mon-compte/…'],
            ),
            default => throw new \InvalidArgumentException(sprintf('Message inconnu : %s.', $code)),
        };
    }

    public function texte(string $code): string
    {
        $texte = $this->reglages->lire('message_'.$code);
        if (null !== $texte && '' !== $texte) {
            return $texte;
        }
        // Avant les messages communs à tous les canaux, seul le rappel se modifiait, pour WhatsApp.
        if ('rappel' === $code && '' !== ($ancien = (string) $this->reglages->lire('whatsapp_texte'))) {
            return $ancien;
        }

        return $this->modele($code)->defaut;
    }

    public function estModifie(string $code): bool
    {
        return $this->texte($code) !== $this->modele($code)->defaut;
    }

    /** @param list<string> $valeurs */
    public function remplir(string $code, array $valeurs): string
    {
        return $this->modele($code)->remplir($this->texte($code), $valeurs);
    }

    /** L'appelant a vérifié le texte (erreurDeTexte et chaque canal). */
    public function enregistrer(string $code, string $texte): void
    {
        $this->reglages->ecrire('message_'.$code, $texte === $this->modele($code)->defaut ? '' : $texte);
    }

    /** Les règles communes à tous les canaux. */
    public static function erreurDeTexte(ModeleDeMessage $modele, string $texte): string|TranslatableInterface|null
    {
        $n = \count($modele->variables);
        $attendues = array_map('strval', $n > 0 ? range(1, $n) : []);
        preg_match_all('/\{\{(\d+)\}\}/', $texte, $trouves);
        $variables = $trouves[1];
        sort($variables);
        $liste = array_map(static fn (string $v) => '{{'.$v.'}}', $attendues);
        $enMots = \count($liste) > 1 ? t('%liste% et %dernier%', ['%liste%' => implode(', ', \array_slice($liste, 0, -1)), '%dernier%' => end($liste)]) : ($liste[0] ?? '');

        return match (true) {
            '' === trim($texte) => 'Écrivez le texte du message.',
            0 === $n && [] !== $variables => 'Ce message n’a pas de variable : retirez les {{…}}.',
            $n > 0 && $attendues !== $variables => t('Le texte doit contenir une fois chacun %variables%.', ['%variables%' => $enMots]),
            1 === preg_match('/[{}]/', (string) preg_replace('/\{\{\d+\}\}/', '', $texte)) => $n > 0 ? t('Les accolades servent seulement à écrire %variables%.', ['%variables%' => $enMots]) : 'Retirez les accolades.',
            default => null,
        };
    }
}
