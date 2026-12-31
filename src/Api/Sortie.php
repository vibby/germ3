<?php

namespace App\Api;

use App\Entity\Assignment;
use App\Entity\Department;
use App\Entity\Event;
use App\Entity\Venue;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Role;
use App\Entity\Quarter;

/**
 * Ce que l'API montre de chaque objet, champ par champ : rien ne sort par
 * défaut (pas de sérialisation des entités). Dates ISO 8601, identifiants
 * numériques, jamais de HTML.
 */
final class Sortie
{
    public static function trimestre(\App\Entity\Quarter $t): array
    {
        $samedis = $t->getSaturdays();

        return [
            'id' => $t->getId(),
            'libelle' => $t->getLabel(),
            'samedis' => $samedis,
            'debut' => $samedis[0] ?? null,
            'fin' => [] === $samedis ? null : end($samedis),
            'relie_au_google_sheet' => $t->isLinked(),
            'derniere_synchro' => $t->getLastSync()?->format(\DATE_ATOM),
        ];
    }

    public static function lieu(\App\Entity\Venue $l): array
    {
        return ['id' => $l->getId(), 'nom' => $l->getName(), 'par_defaut' => $l->isDefault()];
    }

    public static function role(Role $r): array
    {
        return ['id' => $r->getId(), 'libelle' => $r->getLabel()];
    }

    public static function departement(?\App\Entity\Department $d): ?array
    {
        return null === $d ? null : ['id' => $d->getId(), 'nom' => $d->getName()];
    }

    public static function evenement(\App\Entity\Event $e): array
    {
        return [
            'id' => $e->getId(),
            'libelle' => $e->getLabel(),
            'lieu' => self::lieu($e->getVenue()),
            // Jours après le samedi de la semaine : 0 samedi, 1 dimanche, 4 mercredi.
            'decalage_jours' => $e->getDayOffset(),
            'heure' => $e->getTime(),
        ];
    }

    public static function poste(\App\Entity\Duty $p): array
    {
        return [
            'id' => $p->getId(),
            'cle' => $p->getKey(),
            'libelle' => $p->getLabel(),
            'places' => $p->getPlaces(),
            'role' => self::role($p->getRole()),
            'evenement_id' => $p->getEvent()->getId(),
            'departement' => self::departement($p->getDepartment()),
        ];
    }

    /** Une personne telle qu'elle apparaît au planning : son nom, pas ses coordonnées. */
    public static function personneDuPlanning(?\App\Entity\Person $p): ?array
    {
        return null === $p ? null : ['id' => $p->getId(), 'nom' => $p->getName(), 'nom_complet' => $p->getFullName()];
    }

    public static function affectation(\App\Entity\Assignment $a): array
    {
        return [
            'id' => $a->getId(),
            'date' => $a->getDate()->format('Y-m-d'),
            'heure' => $a->getDuty()->getEvent()->getTime(),
            'poste_id' => $a->getDuty()->getId(),
            'poste' => $a->getDuty()->getLabel(),
            'evenement' => $a->getDuty()->getEvent()->getLabel(),
            'lieu' => $a->getDuty()->getEvent()->getVenue()->getName(),
            'place' => $a->getPosition() + 1,
            // Une note (un programme, un horaire) n'est pas une personne.
            'note' => $a->isNote(),
            'texte_du_sheet' => $a->getNameInSheet(),
            'personne' => self::personneDuPlanning($a->getPerson()),
            'statut' => $a->getStatus()->value,
        ];
    }

    /** @param list<string> $champs « contact », « adresse » : seulement sur demande */
    public static function personne(\App\Entity\Person $p, array $champs = []): array
    {
        $sortie = [
            'id' => $p->getId(),
            'nom' => $p->getName(),
            'prenom' => $p->getEnteredFirstName(),
            'nom_de_famille' => $p->getLastName(),
            'nom_complet' => $p->getFullName(),
            'autres_orthographes' => $p->getAlias(),
            'lieu' => null === $p->getVenue() ? null : self::lieu($p->getVenue()),
            'roles' => array_map(self::role(...), $p->getRoles()),
            'responsable' => $p->isAdmin(),
            'departement' => $p->isAdmin() ? self::departement($p->getDepartment()) : null,
        ];
        if (\in_array('contact', $champs, true)) {
            $sortie['contact'] = ['canal' => $p->getChannel(), 'telephone' => $p->getPhone(), 'email' => $p->getEmail()];
        }
        if (\in_array('adresse', $champs, true)) {
            $sortie['adresse'] = ['rue' => $p->getStreet(), 'code_postal' => $p->getPostcode(), 'commune' => $p->getTown(), 'latitude' => $p->getLatitude(), 'longitude' => $p->getLongitude()];
        }

        return $sortie;
    }
}
