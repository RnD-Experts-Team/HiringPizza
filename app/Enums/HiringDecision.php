<?php

namespace App\Enums;

enum HiringDecision: string
{
    /** One or more employees were hired; the request may still need more. */
    case Hired = 'hired';

    /** Refused before anyone was hired. Final. */
    case Rejected = 'rejected';

    /** Finished early: some were hired and the rest are not needed. */
    case Closed = 'closed';
}
