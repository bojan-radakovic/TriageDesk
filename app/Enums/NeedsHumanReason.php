<?php

namespace App\Enums;

enum NeedsHumanReason: string
{
    case InvalidAnswer = 'invalid_answer';
    case LowConfidence = 'low_confidence';
    case AiUnavailable = 'ai_unavailable';
    case BudgetExceeded = 'budget_exceeded';
    case NotTriaged = 'not_triaged';
}
