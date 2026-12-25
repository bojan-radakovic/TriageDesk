<?php

namespace App\Mcp;

use App\Enums\McpOutcome;
use App\Models\McpCall;
use App\Models\User;
use App\SearchUnavailable;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use Throwable;

/** Writes down every call of a tool, also a refused one. */
final class AuditLog
{
    /**
     * @param  Closure(): (iterable<JsonRpcResponse>|JsonRpcResponse)  $run
     * @return iterable<JsonRpcResponse>|JsonRpcResponse
     */
    public static function record(JsonRpcRequest $request, Closure $run): iterable|JsonRpcResponse
    {
        $start = hrtime(true);

        try {
            // In one transaction, so there is no change without its entry.
            return DB::transaction(function () use ($request, $run, $start): iterable|JsonRpcResponse {
                $response = $run();
                $refused = $response instanceof JsonRpcResponse && data_get($response->content, 'result.isError') === true;
                self::store($request, $refused ? McpOutcome::Refused : McpOutcome::Done, $start);

                return $response;
            });
        } catch (JsonRpcException $e) {
            self::store($request, McpOutcome::Refused, $start);
            throw $e;
        } catch (Throwable $e) {
            report($e);
            self::store($request, McpOutcome::Failed, $start);

            // An answer of the tool, not an error of the protocol, so that the AI client sees the message.
            return JsonRpcResponse::result($request->id, [
                'content' => [['type' => 'text', 'text' => $e instanceof SearchUnavailable ? $e->getMessage() : 'Something went wrong. Nothing was changed.']],
                'isError' => true,
            ]);
        }
    }

    private static function store(JsonRpcRequest $request, McpOutcome $outcome, int $start): void
    {
        /** @var User $user */
        $user = Auth::user();
        $token = $user->currentAccessToken();
        $tool = $request->params['name'] ?? null;
        $ticket = data_get($request->params, 'arguments.id');

        McpCall::create([
            'team_id' => $user->team_id,
            'user_id' => $user->id,
            'token_id' => $token->id,
            'token_name' => $token->name,
            'tool' => is_string($tool) ? Str::limit($tool, 100, '') : '',
            'ticket_id' => is_int($ticket) && $ticket > 0 ? $ticket : null,
            'outcome' => $outcome,
            'duration_ms' => intdiv(hrtime(true) - $start, 1_000_000),
        ]);
    }
}
