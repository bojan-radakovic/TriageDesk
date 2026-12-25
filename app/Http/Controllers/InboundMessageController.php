<?php

namespace App\Http\Controllers;

use App\Enums\Channel;
use App\Enums\TicketStatus;
use App\Events\TicketCreated;
use App\Jobs\TriageTicket;
use App\Models\Team;
use App\Sla;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

class InboundMessageController
{
    private const int MAX_BYTES = 256 * 1024;

    public function __invoke(Request $request): JsonResponse
    {
        abort_if(strlen($request->getContent()) > self::MAX_BYTES, 413, 'The message is too large.');

        /** @var Team $team Set by VerifyWebhookSignature */
        $team = $request->attributes->get('team');

        // Read from the signed bytes, so the content is stored exactly as it was sent.
        $content = json_decode($request->getContent(), true);
        $id = $request->header('webhook-id');

        /** @var array{webhook-id: string, subject: string, body: string, customer_email: string, channel?: string} $message */
        $message = Validator::validate([...(is_array($content) ? $content : []), 'webhook-id' => $id], [
            'webhook-id' => ['required', 'string', 'max:255', 'ascii'],
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:50000'],
            'customer_email' => ['required', 'string', 'email', 'max:255'],
            'channel' => ['sometimes', 'required', Rule::enum(Channel::class)],
        ]);

        $fields = [
            'channel' => $message['channel'] ?? Channel::Email->value,
            'subject' => $message['subject'],
            'body' => $message['body'],
            'customer_email' => $message['customer_email'],
        ];
        $hash = hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));

        // The unique index decides which of two simultaneous requests creates the ticket.
        $ticket = $team->tickets()->createOrFirst(
            ['external_message_id' => $message['webhook-id']],
            [...$fields, 'content_hash' => $hash, 'status' => TicketStatus::New, 'sla_due_at' => Sla::dueAt(null, now())],
        );

        abort_if($ticket->content_hash !== $hash, 409, 'This webhook-id was already used for another message.');

        if ($ticket->wasRecentlyCreated) {
            TicketCreated::announce($ticket);
            try {
                TriageTicket::dispatch($ticket);
            } catch (Throwable $e) {
                // The ticket is safe in the database, and triage:recover sends it to the queue later.
                report($e);
            }
        }

        return new JsonResponse(['id' => $ticket->id], 202);
    }
}
