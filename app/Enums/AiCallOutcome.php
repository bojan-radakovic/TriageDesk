<?php

namespace App\Enums;

enum AiCallOutcome: string
{
    /** Stays when the worker died during the call. */
    case Started = 'started';
    case Valid = 'valid';
    case Invalid = 'invalid';
    case Refused = 'refused';
    case CutOff = 'cut_off';
    /** No answer came back, so the tokens are not known. */
    case Failed = 'failed';
}
