<?php

namespace App\Carte;

use App\Entity\Personne;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\TranslatableMessage;

use function Symfony\Component\Translation\t;

/**
 * L'adresse postale d'une personne, saisie en trois champs (numéro et rue,
 * code postal, commune), et ses coordonnées GPS. Partagé par la fiche, la
 * page de l'invitation (« Modifier mes réglages ») et la création d'un compte
 * de responsable.
 */
final class Localisation
{
    public function __construct(private readonly Geocodeur $geocodeur, private readonly Communes $communes)
    {
    }

    /**
     * Complète le code postal d'après la commune, ou la commune d'après le
     * code postal, quand un seul des deux est saisi et que l'IGN n'en connaît
     * qu'un. Sinon, dit lequel préciser. Si le service ne répond pas, la
     * saisie reste telle quelle.
     *
     * @param array{rue: string, code_postal: string, commune: string} $saisie complétée sur place
     *
     * @return array{champ: string, message: string}|null
     */
    public function completer(array &$saisie, bool $tutoiement = false): ?array
    {
        $codePostal = $saisie['code_postal'];
        $commune = $saisie['commune'];
        if (('' === $codePostal) === ('' === $commune) || mb_strlen($commune) > 100) {
            return null;
        }
        $v = fn (string $vous, string $tu) => $tutoiement ? $tu : $vous;
        try {
            if ('' === $codePostal) {
                $trouvees = $this->communes->parNom($commune);
                if (1 === \count($trouvees) && 1 === \count($trouvees[0]['codes_postaux'])) {
                    $saisie['code_postal'] = $trouvees[0]['codes_postaux'][0];
                    $saisie['commune'] = $trouvees[0]['commune'];

                    return null;
                }

                return match (\count($trouvees)) {
                    0 => ['champ' => 'commune', 'message' => t($v('La commune « %commune% » n’a pas été trouvée : vérifiez-la, ou indiquez le code postal.', 'La commune « %commune% » n’a pas été trouvée : vérifie-la, ou indique le code postal.'), ['%commune%' => $commune])],
                    1 => ['champ' => 'code_postal', 'message' => t($v('Plusieurs codes postaux pour %commune% (%codes%) : précisez-le.', 'Plusieurs codes postaux pour %commune% (%codes%) : précise-le.'), ['%commune%' => $trouvees[0]['commune'], '%codes%' => implode(', ', $trouvees[0]['codes_postaux'])])],
                    default => ['champ' => 'code_postal', 'message' => t($v('Plusieurs communes s’appellent %commune% : indiquez le code postal.', 'Plusieurs communes s’appellent %commune% : indique le code postal.'), ['%commune%' => $commune])],
                };
            }
            // Un code postal étranger n'a rien à chercher en France.
            if (!preg_match('/^\d{5}$/', $codePostal)) {
                return null;
            }
            $noms = $this->communes->parCodePostal($codePostal);
        } catch (\RuntimeException) {
            return null;
        }
        if (1 === \count($noms)) {
            $saisie['commune'] = $noms[0];

            return null;
        }

        return [] === $noms
            ? ['champ' => 'code_postal', 'message' => t($v('Aucune commune n’a le code postal %code% : vérifiez-le, ou indiquez la commune.', 'Aucune commune n’a le code postal %code% : vérifie-le, ou indique la commune.'), ['%code%' => $codePostal])]
            : ['champ' => 'commune', 'message' => t($v('Plusieurs communes ont le code postal %code% (%communes%) : précisez-la.', 'Plusieurs communes ont le code postal %code% (%communes%) : précise-la.'), ['%code%' => $codePostal, '%communes%' => implode(', ', $noms)])];
    }

    /** @return array{rue: string, code_postal: string, commune: string} */
    public static function saisie(Request $request): array
    {
        return [
            'rue' => trim((string) $request->request->get('rue')),
            'code_postal' => trim((string) $request->request->get('code_postal')),
            'commune' => trim((string) $request->request->get('commune')),
        ];
    }

    /** @return array{rue: string, code_postal: string, commune: string} */
    public static function deLaFiche(?Personne $personne): array
    {
        return ['rue' => $personne?->getRue() ?? '', 'code_postal' => $personne?->getCodePostal() ?? '', 'commune' => $personne?->getCommune() ?? ''];
    }

    /**
     * @param array{rue: string, code_postal: string, commune: string} $saisie
     * @param bool $tutoiement les pages des bénévoles tutoient, l'administration vouvoie
     */
    public static function erreur(array $saisie, bool $tutoiement = false): ?string
    {
        return match (true) {
            mb_strlen($saisie['rue']) > 200 => 'Le numéro et la rue ne dépassent pas 200 caractères.',
            mb_strlen($saisie['commune']) > 100 => 'La commune ne dépasse pas 100 caractères.',
            '' !== $saisie['code_postal'] && !preg_match('/^[0-9A-Za-z][0-9A-Za-z -]{1,9}$/', $saisie['code_postal']) => 'Ce code postal n’est pas valable (par exemple 44000).',
            '' !== $saisie['rue'] && ('' === $saisie['commune'] || '' === $saisie['code_postal']) => $tutoiement ? 'Avec la rue, indique aussi le code postal et la commune.' : 'Avec la rue, indiquez aussi le code postal et la commune.',
            default => null,
        };
    }

    /**
     * Enregistre l'adresse et les coordonnées. Des coordonnées saisies ou
     * corrigées à la main l'emportent. Sinon le géocodeur les cherche : pour
     * une nouvelle adresse, ou quand les champs GPS sont laissés vides. Sans
     * adresse, les anciennes coordonnées s'effacent. Seule l'adresse part au
     * géocodeur, jamais le nom.
     *
     * @param array{rue: string, code_postal: string, commune: string} $saisie
     * @param ?array{float, float}                                    $gps    les coordonnées saisies, si le formulaire en a
     * @param bool                                                    $avecGps le formulaire a des champs GPS
     *
     * @return array{0: string, 1: string|TranslatableMessage}|null un message (type, texte) pour l'administration
     */
    public function situer(Personne $personne, array $saisie, ?array $gps = null, bool $avecGps = false): ?array
    {
        $avant = [$personne->getAdresse(), $personne->getLatitude(), $personne->getLongitude()];
        $personne->domicilier($saisie['rue'], $saisie['code_postal'], $saisie['commune']);
        $nouvelleAdresse = $personne->getAdresse() !== $avant[0];
        if (null !== $gps) {
            $inchangees = null !== $avant[1] && round($gps[0], 6) === $avant[1] && round($gps[1], 6) === $avant[2];
            if (!$inchangees || !$nouvelleAdresse) {
                $personne->placer($gps[0], $gps[1]);

                return null;
            }
            // L'adresse a changé (ou disparu), pas les coordonnées affichées : elles ne valent plus.
        }
        if (null === $personne->getAdresse()) {
            $personne->placer(null, null);

            return null;
        }
        // Sans champs GPS dans le formulaire, des coordonnées déjà connues restent tant que l'adresse ne change pas.
        if (!$nouvelleAdresse && ($personne->aDesCoordonnees() && (!$avecGps || null !== $gps))) {
            return null;
        }
        try {
            $trouve = $this->geocodeur->trouver($personne->getAdresse());
        } catch (\RuntimeException) {
            $trouve = false;
        }
        if (\is_array($trouve)) {
            $personne->placer($trouve['latitude'], $trouve['longitude']);

            return ['succes', t('Coordonnées GPS trouvées pour « %adresse% ».', ['%adresse%' => $trouve['libelle']])];
        }
        $personne->placer(null, null);

        return ['attention', false === $trouve
            ? 'Le service de géocodage ne répond pas : les coordonnées GPS n’ont pas été trouvées. Réenregistrez la fiche plus tard, ou saisissez-les.'
            : 'Cette adresse n’a pas été trouvée : vérifiez-la, ou saisissez les coordonnées GPS.'];
    }
}
