<?php

namespace App\Mcp;

use App\Enums\Priority;
use App\Models\User;
use App\Sla;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('set_priority')]
#[Description('Changes the priority of a ticket, and with it the time for the first reply. The reason becomes an internal note.')]
#[IsIdempotent]
class SetPriority extends TicketTool
{
    protected const string ABILITY = 'mcp:write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Number of the ticket')->required(),
            'priority' => $schema->string()->enum(Priority::class)->description('P1 is the most urgent')->required(),
            'reason' => $schema->string()->description('Why, for the other agents')->max(1000)->required(),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        /** @var array{id: int, priority: string, reason: string} $input */
        $input = $request->validate([
            'id' => ['required', 'integer:strict'],
            'priority' => ['required', Rule::enum(Priority::class)],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $ticket = $this->lockedTicket($input['id'], $user);
        $priority = Priority::from($input['priority']);

        // A repeated call changes nothing, and adds no second note.
        if ($ticket->priority !== $priority) {
            $old = $ticket->priority->value ?? 'none';
            $ticket->update(['priority' => $priority, 'sla_due_at' => Sla::dueAt($priority, $ticket->created_at)]);
            $this->addNote($ticket, $user, "Priority changed from {$old} to {$priority->value}: {$input['reason']}");
        }

        return $this->facts($ticket);
    }
}
