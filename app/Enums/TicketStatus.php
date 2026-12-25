<?php

namespace App\Enums;

enum TicketStatus: string
{
    case New = 'new';
    case Triaged = 'triaged';
    case NeedsHuman = 'needs_human';
    case Open = 'open';
    case Waiting = 'waiting';
    case Resolved = 'resolved';
}
