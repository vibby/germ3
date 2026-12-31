<?php

namespace App\Carte;

use App\Entity\Person;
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
                    0 => ['champ' => 'commune', 'message' => t($v('The town “%commune%” was not found: check it, or enter the postcode. (formal)', 'The town “%commune%” was not found: check it, or enter the postcode.'), ['%commune%' => $commune])],
                    1 => ['champ' => 'code_postal', 'message' => t($v('Several postcodes for %commune% (%codes%): specify it. (formal)', 'Several postcodes for %commune% (%codes%): specify it.'), ['%commune%' => $trouvees[0]['commune'], '%codes%' => implode(', ', $trouvees[0]['codes_postaux'])])],
                    default => ['champ' => 'code_postal', 'message' => t($v('Several towns are called %commune%: enter the postcode. (formal)', 'Several towns are called %commune%: enter the postcode.'), ['%commune%' => $commune])],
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
            ? ['champ' => 'code_postal', 'message' => t($v('No town has the postcode %code%: check it, or enter the town. (formal)', 'No town has the postcode %code%: check it, or enter the town.'), ['%code%' => $codePostal])]
            : ['champ' => 'commune', 'message' => t($v('Several towns have the postcode %code% (%communes%): specify it. (formal)', 'Several towns have the postcode %code% (%communes%): specify it.'), ['%code%' => $codePostal, '%communes%' => implode(', ', $noms)])];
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
    public static function deLaFiche(?\App\Entity\Person $personne): array
    {
        return ['rue' => $personne?->getStreet() ?? '', 'code_postal' => $personne?->getPostcode() ?? '', 'commune' => $personne?->getTown() ?? ''];
    }

    /**
     * @param array{rue: string, code_postal: string, commune: string} $saisie
     * @param bool $tutoiement les pages des bénévoles tutoient, l'administration vouvoie
     */
    public static function erreur(array $saisie, bool $tutoiement = false): ?string
    {
        return match (true) {
            mb_strlen($saisie['rue']) > 200 => 'Number and street are at most 200 characters.',
            mb_strlen($saisie['commune']) > 100 => 'The town is at most 100 characters.',
            '' !== $saisie['code_postal'] && !preg_match('/^[0-9A-Za-z][0-9A-Za-z -]{1,9}$/', $saisie['code_postal']) => 'This postcode is not valid (for example 44000).',
            '' !== $saisie['rue'] && ('' === $saisie['commune'] || '' === $saisie['code_postal']) => $tutoiement ? 'With the street, also enter the postcode and the town.' : 'With the street, also enter the postcode and the town. (formal)',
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
    public function situer(\App\Entity\Person $personne, array $saisie, ?array $gps = null, bool $avecGps = false): ?array
    {
        $avant = [$personne->getAddress(), $personne->getLatitude(), $personne->getLongitude()];
        $personne->setAddress($saisie['rue'], $saisie['code_postal'], $saisie['commune']);
        $nouvelleAdresse = $personne->getAddress() !== $avant[0];
        if (null !== $gps) {
            $inchangees = null !== $avant[1] && round($gps[0], 6) === $avant[1] && round($gps[1], 6) === $avant[2];
            if (!$inchangees || !$nouvelleAdresse) {
                $personne->locate($gps[0], $gps[1]);

                return null;
            }
            // L'adresse a changé (ou disparu), pas les coordonnées affichées : elles ne valent plus.
        }
        if (null === $personne->getAddress()) {
            $personne->locate(null, null);

            return null;
        }
        // Sans champs GPS dans le formulaire, des coordonnées déjà connues restent tant que l'adresse ne change pas.
        if (!$nouvelleAdresse && ($personne->hasCoordinates() && (!$avecGps || null !== $gps))) {
            return null;
        }
        try {
            $trouve = $this->geocodeur->trouver($personne->getAddress());
        } catch (\RuntimeException) {
            $trouve = false;
        }
        if (\is_array($trouve)) {
            $personne->locate($trouve['latitude'], $trouve['longitude']);

            return ['succes', t('GPS coordinates found for “%adresse%”.', ['%adresse%' => $trouve['libelle']])];
        }
        $personne->locate(null, null);

        return ['attention', false === $trouve
            ? 'The geocoding service does not respond: the GPS coordinates were not found. Save the record again later, or enter them.'
            : 'This address was not found: check it, or enter the GPS coordinates.'];
    }
}
