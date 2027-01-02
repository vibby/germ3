<?php

namespace App\Planning\History;

/** Where a change of the schedule was made. */
enum Channel: string
{
    /** A coordinator, on the schedule or the filling page. */
    case Schedule = 'schedule';
    /** A program, with an API token. */
    case Api = 'api';
    /** The volunteer, with a reply button or their personal page. */
    case Reply = 'reply';
    /** A volunteer who took a freed slot. */
    case Replacement = 'replacement';
    /** Two volunteers who swapped their services. */
    case Swap = 'swap';
    /** A change written in the Google Sheet, read at a sync. */
    case Sheet = 'sheet';
    /** germ itself: the automatic filling. */
    case Automatic = 'automatic';

    public function label(): string
    {
        return match ($this) {
            self::Schedule => 'Schedule',
            self::Api => 'API',
            self::Reply => 'Reply',
            self::Replacement => 'Replacement',
            self::Swap => 'Swap',
            self::Sheet => 'Google Sheet',
            self::Automatic => 'Automatic filling',
        };
    }
}
