<?php

namespace App\Enums;

enum AvailabilityType: string
{
    case WeekDay = 'weekday';
    case WeekEnd = 'weekend';
    /** Retired: not offered on new requests, kept so older ones still load. */
    case OpenAvailability = 'open_availability';
}
