<?php

namespace App\Api;

use App\Entity\Assignment;
use App\Entity\Department;
use App\Entity\Duty;
use App\Entity\Event;
use App\Entity\Person;
use App\Entity\Quarter;
use App\Entity\Role;
use App\Entity\Venue;
use App\Planning\Status;

/**
 * What the API shows of each object, field by field: nothing comes out by
 * default (entities are never serialized). ISO 8601 dates, numeric ids,
 * never HTML.
 */
final class Output
{
    /** The API's words for a status; the stored values stay as they are. */
    public const STATUSES = ['planned' => Status::Planned, 'confirmed' => Status::Confirmed, 'refused' => Status::Refused];

    public static function status(Status $status): string
    {
        return (string) array_search($status, self::STATUSES, true);
    }

    /** @return array<string, mixed> */
    public static function quarter(Quarter $t): array
    {
        $saturdays = $t->getSaturdays();

        return [
            'id' => $t->getId(),
            'label' => $t->getLabel(),
            'saturdays' => $saturdays,
            'start' => $saturdays[0] ?? null,
            'end' => [] === $saturdays ? null : end($saturdays),
            'linked_to_google_sheet' => $t->isLinked(),
            'last_sync' => $t->getLastSync()?->format(\DATE_ATOM),
        ];
    }

    /** @return array<string, mixed> */
    public static function venue(Venue $l): array
    {
        return ['id' => $l->getId(), 'name' => $l->getName(), 'default' => $l->isDefault()];
    }

    /** @return array<string, mixed> */
    public static function role(Role $r): array
    {
        return ['id' => $r->getId(), 'label' => $r->getLabel()];
    }

    /** @return array<string, mixed>|null */
    public static function department(?Department $d): ?array
    {
        return null === $d ? null : ['id' => $d->getId(), 'name' => $d->getName()];
    }

    /** @return array<string, mixed> */
    public static function event(Event $e): array
    {
        return [
            'id' => $e->getId(),
            'label' => $e->getLabel(),
            'venue' => self::venue($e->getVenue()),
            // Days after the week's Saturday: 0 Saturday, 1 Sunday, 4 Wednesday.
            'day_offset' => $e->getDayOffset(),
            'time' => $e->getTime(),
        ];
    }

    /** @return array<string, mixed> */
    public static function duty(Duty $p): array
    {
        return [
            'id' => $p->getId(),
            'key' => $p->getKey(),
            'label' => $p->getLabel(),
            'slots' => $p->getSlots(),
            'role' => self::role($p->getRole()),
            'event_id' => $p->getEvent()->getId(),
            'department' => self::department($p->getDepartment()),
        ];
    }

    /**
     * A person as they appear in the schedule: their name, not their contact details.
     *
     * @return array<string, mixed>|null
     */
    public static function schedulePerson(?Person $p): ?array
    {
        return null === $p ? null : ['id' => $p->getId(), 'name' => $p->getName(), 'full_name' => $p->getFullName()];
    }

    /** @return array<string, mixed> */
    public static function assignment(Assignment $a): array
    {
        return [
            'id' => $a->getId(),
            'date' => $a->getDate()->format('Y-m-d'),
            'time' => $a->getDuty()->getEvent()->getTime(),
            'duty_id' => $a->getDuty()->getId(),
            'duty' => $a->getDuty()->getLabel(),
            'event' => $a->getDuty()->getEvent()->getLabel(),
            'venue' => $a->getDuty()->getEvent()->getVenue()->getName(),
            'position' => $a->getPosition() + 1,
            // A note (a programme, a time) is not a person.
            'note' => $a->isNote(),
            'sheet_text' => $a->getNameInSheet(),
            'person' => self::schedulePerson($a->getPerson()),
            'status' => self::status($a->getStatus()),
        ];
    }

    /**
     * @param list<string> $fields "contact", "address": only on request
     *
     * @return array<string, mixed>
     */
    public static function person(Person $p, array $fields = []): array
    {
        $output = [
            'id' => $p->getId(),
            'name' => $p->getName(),
            'first_name' => $p->getEnteredFirstName(),
            'last_name' => $p->getLastName(),
            'full_name' => $p->getFullName(),
            'aliases' => $p->getAlias(),
            'venue' => null === $p->getVenue() ? null : self::venue($p->getVenue()),
            'roles' => array_map(self::role(...), $p->getRoles()),
            'admin' => $p->isAdmin(),
            'department' => $p->isAdmin() ? self::department($p->getDepartment()) : null,
        ];
        if (\in_array('contact', $fields, true)) {
            $output['contact'] = ['channel' => $p->getChannel(), 'phone' => $p->getPhone(), 'email' => $p->getEmail()];
        }
        if (\in_array('address', $fields, true)) {
            $output['address'] = ['street' => $p->getStreet(), 'postcode' => $p->getPostcode(), 'town' => $p->getTown(), 'latitude' => $p->getLatitude(), 'longitude' => $p->getLongitude()];
        }

        return $output;
    }
}
