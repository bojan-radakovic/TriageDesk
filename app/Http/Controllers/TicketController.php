<?php

namespace App\Http\Controllers;

use App\Enums\Priority;
use App\Enums\TicketStatus;
use App\Events\TicketAssigned;
use App\Http\Resources\TicketResource;
use App\Models\Ticket;
use App\Models\User;
use App\Sla;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Meilisearch\Exceptions\ExceptionInterface;

class TicketController
{
    /** The search returns this many best matches. The other filters choose from them. */
    private const int MAX_MATCHES = 200;

    public function index(Request $request, #[CurrentUser] User $user): AnonymousResourceCollection
    {
        /** @var array{status?: string, priority?: string, category?: string, assigned_to?: int|string, search?: string, per_page?: int|string} $filters */
        $filters = $request->validate([
            'status' => [Rule::enum(TicketStatus::class)],
            'priority' => [Rule::enum(Priority::class)],
            'category' => ['string', 'max:255'],
            'assigned_to' => ['integer'],
            'search' => ['string', 'max:200'],
            'per_page' => ['integer', 'between:1,100'],
        ]);

        $tickets = Ticket::query()
            ->where('team_id', $user->team_id)
            ->where(Arr::only($filters, ['status', 'priority', 'category', 'assigned_to']));

        if (isset($filters['search'])) {
            $ids = $this->search($filters['search'], $user->team_id);
            $tickets->whereIn('id', $ids);
            if ($ids !== []) {
                // The best match first.
                $tickets->orderByRaw('FIELD(id'.str_repeat(', ?', count($ids)).')', $ids);
            }
        }

        return TicketResource::collection(
            $tickets->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 25))->withQueryString(),
        );
    }

    public function show(Ticket $ticket): TicketResource
    {
        return new TicketResource($ticket->load('replies'));
    }

    public function update(Request $request, Ticket $ticket): TicketResource
    {
        /** @var array{status?: string, priority?: string, assigned_to?: int|string|null} $changes */
        $changes = $request->validate([
            'status' => [Rule::in([TicketStatus::Open, TicketStatus::Waiting, TicketStatus::Resolved])],
            'priority' => [Rule::enum(Priority::class)],
            'assigned_to' => ['nullable', 'integer', Rule::exists('users', 'id')->where('team_id', $ticket->team_id)],
        ]);
        abort_if($changes === [], 422, 'Nothing to change: send status, priority or assigned_to.');

        $ticket = DB::transaction(function () use ($ticket, $changes): Ticket {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            $ticket->fill($changes);
            if ($ticket->isDirty('priority')) {
                $ticket->sla_due_at = Sla::dueAt($ticket->priority, $ticket->created_at);
            }
            $ticket->save();

            return $ticket;
        });

        if ($ticket->wasChanged('assigned_to')) {
            TicketAssigned::announce($ticket);
        }

        return new TicketResource($ticket);
    }

    /** @return list<int> */
    private function search(string $text, int $teamId): array
    {
        try {
            $keys = Ticket::search($text)->where('team_id', $teamId)->take(self::MAX_MATCHES)->keys();
        } catch (ExceptionInterface $e) {
            report($e);
            abort(503, 'The search does not work at the moment.');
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
