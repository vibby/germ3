<?php

namespace App\Api;

use App\Entity\Affectation;
use App\Entity\Departement;
use App\Entity\Evenement;
use App\Entity\Lieu;
use App\Entity\Personne;
use App\Entity\Poste;
use App\Entity\Role;
use App\Entity\Trimestre;

/**
 * Ce que l'API montre de chaque objet, champ par champ : rien ne sort par
 * défaut (pas de sérialisation des entités). Dates ISO 8601, identifiants
 * numériques, jamais de HTML.
 */
final class Sortie
{
    public static function trimestre(Trimestre $t): array
    {
        $samedis = $t->getSamedis();

        return [
            'id' => $t->getId(),
            'libelle' => $t->getLibelle(),
            'samedis' => $samedis,
            'debut' => $samedis[0] ?? null,
            'fin' => [] === $samedis ? null : end($samedis),
            'relie_au_google_sheet' => $t->estRelie(),
            'derniere_synchro' => $t->getDerniereSynchro()?->format(\DATE_ATOM),
        ];
    }

    public static function lieu(Lieu $l): array
    {
        return ['id' => $l->getId(), 'nom' => $l->getNom(), 'par_defaut' => $l->estParDefaut()];
    }

    public static function role(Role $r): array
    {
        return ['id' => $r->getId(), 'libelle' => $r->getLibelle()];
    }

    public static function departement(?Departement $d): ?array
    {
        return null === $d ? null : ['id' => $d->getId(), 'nom' => $d->getNom()];
    }

    public static function evenement(Evenement $e): array
    {
        return [
            'id' => $e->getId(),
            'libelle' => $e->getLibelle(),
            'lieu' => self::lieu($e->getLieu()),
            // Jours après le samedi de la semaine : 0 samedi, 1 dimanche, 4 mercredi.
            'decalage_jours' => $e->getDecalage(),
            'heure' => $e->getHeure(),
        ];
    }

    public static function poste(Poste $p): array
    {
        return [
            'id' => $p->getId(),
            'cle' => $p->getCle(),
            'libelle' => $p->getLibelle(),
            'places' => $p->getPlaces(),
            'role' => self::role($p->getRole()),
            'evenement_id' => $p->getEvenement()->getId(),
            'departement' => self::departement($p->getDepartement()),
        ];
    }

    /** Une personne telle qu'elle apparaît au planning : son nom, pas ses coordonnées. */
    public static function personneDuPlanning(?Personne $p): ?array
    {
        return null === $p ? null : ['id' => $p->getId(), 'nom' => $p->getNom(), 'nom_complet' => $p->getNomComplet()];
    }

    public static function affectation(Affectation $a): array
    {
        return [
            'id' => $a->getId(),
            'date' => $a->getDate()->format('Y-m-d'),
            'heure' => $a->getPoste()->getEvenement()->getHeure(),
            'poste_id' => $a->getPoste()->getId(),
            'poste' => $a->getPoste()->getLibelle(),
            'evenement' => $a->getPoste()->getEvenement()->getLibelle(),
            'lieu' => $a->getPoste()->getEvenement()->getLieu()->getNom(),
            'place' => $a->getPosition() + 1,
            // Une note (un programme, un horaire) n'est pas une personne.
            'note' => $a->estUneNote(),
            'texte_du_sheet' => $a->getNomDansLeSheet(),
            'personne' => self::personneDuPlanning($a->getPersonne()),
            'statut' => $a->getStatut()->value,
        ];
    }

    /** @param list<string> $champs « contact », « adresse » : seulement sur demande */
    public static function personne(Personne $p, array $champs = []): array
    {
        $sortie = [
            'id' => $p->getId(),
            'nom' => $p->getNom(),
            'prenom' => $p->getPrenomSaisi(),
            'nom_de_famille' => $p->getNomDeFamille(),
            'nom_complet' => $p->getNomComplet(),
            'autres_orthographes' => $p->getAlias(),
            'lieu' => null === $p->getLieu() ? null : self::lieu($p->getLieu()),
            'roles' => array_map(self::role(...), $p->getRoles()),
            'responsable' => $p->estAdmin(),
            'departement' => $p->estAdmin() ? self::departement($p->getDepartement()) : null,
        ];
        if (\in_array('contact', $champs, true)) {
            $sortie['contact'] = ['canal' => $p->getCanal(), 'telephone' => $p->getTelephone(), 'email' => $p->getEmail()];
        }
        if (\in_array('adresse', $champs, true)) {
            $sortie['adresse'] = ['rue' => $p->getRue(), 'code_postal' => $p->getCodePostal(), 'commune' => $p->getCommune(), 'latitude' => $p->getLatitude(), 'longitude' => $p->getLongitude()];
        }

        return $sortie;
    }
}
