<?php

namespace App\Http\Controllers;

use App\Enums\TicketStatus;
use App\Jobs\SendReply;
use App\Models\Reply;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class ReplyController
{
    /** Without a body it accepts the suggested reply. */
    public function __invoke(Request $request, Ticket $ticket, #[CurrentUser] User $user): JsonResponse
    {
        /** @var array{Idempotency-Key: string, body?: string} $input */
        $input = Validator::validate([...$request->only('body'), 'Idempotency-Key' => $request->header('Idempotency-Key')], [
            'Idempotency-Key' => ['required', 'string', 'max:255', 'ascii'],
            'body' => ['sometimes', 'required', 'string', 'max:50000'],
        ]);

        $reply = DB::transaction(function () use ($ticket, $user, $input): Reply {
            // The lock lets only one of two identical requests create the reply.
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            $body = $input['body'] ?? $ticket->suggested_reply
                ?? throw ValidationException::withMessages(['body' => 'There is no suggested reply, so a body is needed.']);

            $reply = $ticket->replies()->where('idempotency_key', $input['Idempotency-Key'])->first();
            if ($reply !== null) {
                abort_if($reply->body !== $body, 409, 'This Idempotency-Key was already used for another reply.');

                return $reply;
            }

            $ticket->update(['status' => TicketStatus::Waiting, 'first_replied_at' => $ticket->first_replied_at ?? now()]);

            return $ticket->replies()->create([
                'user_id' => $user->id, 'idempotency_key' => $input['Idempotency-Key'], 'body' => $body,
            ]);
        });

        try {
            SendReply::dispatch($reply); // does nothing when the mail was already sent
        } catch (Throwable $e) {
            // The reply is safe in the database, and replies:send sends it later.
            report($e);
        }

        return new JsonResponse(['data' => $reply->only('id', 'user_id', 'body', 'created_at')], 201);
    }
}
