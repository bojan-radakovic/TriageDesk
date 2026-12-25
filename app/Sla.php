<?php

namespace App;

use App\Enums\Priority;
use Illuminate\Support\Carbon;

/** The time a customer may wait for the first reply. */
final class Sla
{
    public static function dueAt(?Priority $priority, Carbon $receivedAt): Carbon
    {
        return $receivedAt->copy()->addHours(match ($priority) {
            Priority::P1 => 1,
            // A ticket without a priority must not be forgotten either.
            Priority::P2, null => 4,
            Priority::P3 => 24,
            Priority::P4 => 72,
        });
    }
}
