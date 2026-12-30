<?php

namespace App\Carte;

use App\Entity\Personne;
use Symfony\Component\HttpFoundation\Request;

/**
 * L'adresse postale d'une personne, saisie en trois champs (numéro et rue,
 * code postal, commune), et ses coordonnées GPS. Partagé par la fiche, la
 * page de l'invitation (« Modifier mes réglages ») et la création d'un compte
 * de responsable.
 */
final class Localisation
{
    public function __construct(private readonly Geocodeur $geocodeur)
    {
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
     * @return array{0: string, 1: string}|null un message (type, texte) pour l'administration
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

            return ['succes', sprintf('Coordonnées GPS trouvées pour « %s ».', $trouve['libelle'])];
        }
        $personne->placer(null, null);

        return ['attention', false === $trouve
            ? 'Le service de géocodage ne répond pas : les coordonnées GPS n’ont pas été trouvées. Réenregistrez la fiche plus tard, ou saisissez-les.'
            : 'Cette adresse n’a pas été trouvée : vérifiez-la, ou saisissez les coordonnées GPS.'];
    }
}
