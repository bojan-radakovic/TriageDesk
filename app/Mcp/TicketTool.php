<?php

namespace App\Mcp;

use App\Models\Ticket;
use App\Models\User;
use App\Triage\PersonalData;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

abstract class TicketTool extends Tool
{
    protected const string ABILITY = 'mcp:read';

    private const int MAX_CHARACTERS = 20_000;

    final public function handle(Request $request): Response
    {
        $user = self::user();
        if (! $user->tokenCan(static::ABILITY)) {
            return Response::error('This token may not do that. It needs the ability '.static::ABILITY.'.');
        }

        return Response::json($this->run($request, $user));
    }

    /** @return array<string, mixed> */
    abstract protected function run(Request $request, User $user): array;

    /** A ticket of another team answers like one that does not exist. */
    protected function ticket(int $id, User $user): Ticket
    {
        return Ticket::query()->where('team_id', $user->team_id)->find($id)
            ?? throw ValidationException::withMessages(['id' => 'There is no such ticket.']);
    }

    /** For a tool that changes the ticket: nobody else can change it until the call ends. */
    protected function lockedTicket(int $id, User $user): Ticket
    {
        return $this->ticket($id, $user)->newQuery()->lockForUpdate()->findOrFail($id);
    }

    protected function addNote(Ticket $ticket, User $user, string $text): void
    {
        $ticket->notes()->create(['user_id' => $user->id, 'source' => 'mcp', 'body' => $text]);
    }

    /** @return array<string, mixed> */
    protected function facts(Ticket $ticket): array
    {
        return $ticket->only(['id', 'status', 'priority', 'category', 'needs_human_reason', 'assigned_to', 'sla_due_at', 'sla_breached_at', 'created_at']);
    }

    /** Text for the AI client, without email addresses and phone numbers. */
    protected function text(?string $text): ?string
    {
        // Masked before it is cut, because half an address would not be recognized.
        return $text === null ? null : Str::limit(PersonalData::mask($text), self::MAX_CHARACTERS, ' [cut]');
    }

    private static function user(): User
    {
        /** @var User */
        return Auth::user();
    }
}
