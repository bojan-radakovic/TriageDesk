<?php

namespace App\Enums;

enum McpOutcome: string
{
    case Done = 'done';
    /** The call was not allowed or not valid, or there is no such ticket. */
    case Refused = 'refused';
    /** Something broke on our side. Nothing was changed. */
    case Failed = 'failed';
}
