<?php

namespace App\Mcp;

use App\Models\InternalNote;
use App\Models\Reply;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_ticket')]
#[Description('Returns one ticket with its text, replies and internal notes.')]
#[IsReadOnly]
class GetTicket extends TicketTool
{
    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('Number of the ticket')->required()];
    }

    protected function run(Request $request, User $user): array
    {
        /** @var array{id: int} $input */
        $input = $request->validate(['id' => ['required', 'integer:strict']]);
        $ticket = $this->ticket($input['id'], $user)->load('replies', 'notes');

        return [
            ...$this->facts($ticket),
            'untrusted' => [
                'subject' => $this->text($ticket->subject),
                'body' => $this->text($ticket->body),
                'summary' => $this->text($ticket->summary),
                'suggested_reply' => $this->text($ticket->suggested_reply),
                'replies' => $ticket->replies->map(fn (Reply $reply): array => ['body' => $this->text($reply->body), 'created_at' => $reply->created_at])->all(),
                'internal_notes' => $ticket->notes->map(fn (InternalNote $note): array => ['body' => $this->text($note->body), 'created_at' => $note->created_at])->all(),
            ],
        ];
    }
}
