<?php

namespace App\Triage;

use App\Models\Team;
use Illuminate\Support\Facades\DB;

/**
 * Money set aside for one call, so that calls made at the same time cannot spend more than the team has for a day.
 * When the real cost never becomes known, the reservation simply stays until the day (UTC) is over.
 */
final readonly class BudgetReservation
{
    private function __construct(private int $teamId, private string $day, private int $nanoUsd) {}

    /** @return self|null Null when the budget of today is not enough */
    public static function make(Team $team, int $nanoUsd): ?self
    {
        $day = now()->toDateString();
        DB::table('ai_budgets')->insertOrIgnore(['team_id' => $team->id, 'day' => $day]);

        // One statement checks and reserves, so two jobs cannot both take the last money.
        $reserved = DB::table('ai_budgets')
            ->where(['team_id' => $team->id, 'day' => $day])
            ->where('used_nano_usd', '<=', $team->daily_budget_nano_usd - $nanoUsd)
            ->increment('used_nano_usd', $nanoUsd);

        return $reserved === 1 ? new self($team->id, $day, $nanoUsd) : null;
    }

    public function settle(int $costNanoUsd): void
    {
        DB::table('ai_budgets')
            ->where(['team_id' => $this->teamId, 'day' => $this->day])
            ->increment('used_nano_usd', $costNanoUsd - $this->nanoUsd);
    }
}
