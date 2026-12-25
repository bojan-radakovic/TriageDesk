<?php

namespace App\Mcp;

use App\Enums\Priority;
use App\Enums\TicketStatus;
use App\Models\Ticket;
use App\Models\User;
use App\TicketSearch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('search_tickets')]
#[Description('Finds tickets by words in their subject, text and summary. Returns at most 20, the best match first.')]
#[IsReadOnly]
class SearchTickets extends TicketTool
{
    private const int MAX_RESULTS = 20;

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('Words to look for')->max(200)->required(),
            'status' => $schema->string()->enum(TicketStatus::class),
            'priority' => $schema->string()->enum(Priority::class)->description('P1 is the most urgent'),
        ];
    }

    protected function run(Request $request, User $user): array
    {
        /** @var array{query: string, status?: string, priority?: string} $input */
        $input = $request->validate([
            'query' => ['required', 'string', 'max:200'],
            'status' => [Rule::enum(TicketStatus::class)],
            'priority' => [Rule::enum(Priority::class)],
        ]);

        $tickets = TicketSearch::query($input['query'], $user->team_id)
            ->where(Arr::only($input, ['status', 'priority']))
            ->limit(self::MAX_RESULTS)
            ->get();

        return ['tickets' => $tickets->map(fn (Ticket $ticket): array => [
            ...$this->facts($ticket),
            'untrusted' => ['subject' => $this->text($ticket->subject), 'summary' => $this->text($ticket->summary)],
        ])->all()];
    }
}
