<?php

namespace App\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('add_internal_note')]
#[Description('Adds a note to a ticket. Only the agents of the team can read it, never the customer.')]
class AddInternalNote extends TicketTool
{
    protected const string ABILITY = 'mcp:write';

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Number of the ticket')->required(),
            'note' => $schema->string()->max(5000)->required(),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        /** @var array{id: int, note: string} $input */
        $input = $request->validate(['id' => ['required', 'integer:strict'], 'note' => ['required', 'string', 'max:5000']]);
        $ticket = $this->ticket($input['id'], $user);
        $this->addNote($ticket, $user, $input['note']);

        return ['id' => $ticket->id, 'added' => true];
    }
}
