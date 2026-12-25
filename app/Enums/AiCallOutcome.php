<?php

namespace App\Enums;

enum AiCallOutcome: string
{
    case Valid = 'valid';
    case Invalid = 'invalid';
    case Refused = 'refused';
    case CutOff = 'cut_off';
    /** No answer came back, so the tokens are not known. */
    case Failed = 'failed';
}
