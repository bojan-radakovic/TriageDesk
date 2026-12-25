<?php

namespace App;

use App\Models\Ticket;
use Illuminate\Database\Eloquent\Builder;
use Meilisearch\Exceptions\ExceptionInterface;

/** Meilisearch only says which tickets match. What an agent gets is always read from the database. */
final class TicketSearch
{
    /** The search returns this many best matches. The other filters choose from them. */
    private const int MAX_MATCHES = 200;

    /**
     * The tickets of a team that match, the best match first.
     *
     * @return Builder<Ticket>
     */
    public static function query(string $text, int $teamId): Builder
    {
        $ids = self::ids($text, $teamId);
        $tickets = Ticket::query()->where('team_id', $teamId)->whereIn('id', $ids);

        return $ids === [] ? $tickets : $tickets->orderByRaw('FIELD(id'.str_repeat(', ?', count($ids)).')', $ids);
    }

    /** @return list<int> */
    private static function ids(string $text, int $teamId): array
    {
        try {
            $keys = Ticket::search($text)->where('team_id', $teamId)->take(self::MAX_MATCHES)->keys();
        } catch (ExceptionInterface $e) {
            report($e);
            throw new SearchUnavailable($e);
        }

        $ids = [];
        foreach ($keys as $key) {
            if (is_numeric($key)) {
                $ids[] = (int) $key;
            }
        }

        return $ids;
    }
}
