<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class UsageController
{
    private const int DAYS = 30;

    /** What the AI did for the team in the last 30 days (UTC), and the budget of today. */
    public function __invoke(#[CurrentUser] User $user): JsonResponse
    {
        $days = DB::table('ai_calls')
            ->where('team_id', $user->team_id)
            ->where('created_at', '>=', now()->startOfDay()->subDays(self::DAYS - 1))
            ->groupByRaw('DATE(created_at)')
            ->orderByRaw('DATE(created_at) DESC')
            ->selectRaw('DATE(created_at) AS day, COUNT(*) AS calls,
                CAST(COALESCE(SUM(input_tokens), 0) AS SIGNED) AS input_tokens,
                CAST(COALESCE(SUM(output_tokens), 0) AS SIGNED) AS output_tokens,
                CAST(COALESCE(SUM(cost_nano_usd), 0) AS SIGNED) AS cost_nano_usd')
            ->get();

        return new JsonResponse(['data' => $days, 'budget' => [
            'daily_nano_usd' => $user->team->daily_budget_nano_usd,
            // With what is reserved for calls that are running, or whose cost never became known.
            'used_today_nano_usd' => DB::table('ai_budgets')
                ->where(['team_id' => $user->team_id, 'day' => now()->toDateString()])->value('used_nano_usd') ?? 0,
        ]]);
    }
}
