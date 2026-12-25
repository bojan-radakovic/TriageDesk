<?php

use App\Jobs\TriageTicket;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use App\WebhookSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

use function Pest\Laravel\call;
use function Pest\Laravel\json;

pest()->beforeEach(function (): void {
    Http::preventStrayRequests();
})->in('Feature');
pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

/**
 * Sends a message to the webhook of a team, signed with its secret. Every part can be replaced.
 *
 * @param  array<string, mixed>|string  $content
 * @param  array<string, string|null>  $headers  Null leaves a header out.
 * @return TestResponse<Response>
 */
function deliver(Team $team, array|string $content = [], string $id = 'm1', ?int $signedAt = null, array $headers = [], ?string $to = null): TestResponse
{
    $body = is_string($content) ? $content : json_encode([...message(), ...$content], JSON_THROW_ON_ERROR);
    $timestamp = (string) ($signedAt ?? now()->getTimestamp());

    $server = ['CONTENT_TYPE' => 'application/json'];
    $headers += [
        'webhook-id' => $id,
        'webhook-timestamp' => $timestamp,
        'webhook-signature' => WebhookSignature::sign($team->webhook_secret, $id, $timestamp, $body),
    ];
    foreach (array_filter($headers, is_string(...)) as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return call('POST', '/api/inbound/'.($to ?? $team->id), server: $server, content: $body);
}

/** @return array<string, string> */
function message(): array
{
    return ['subject' => 'Invoice is wrong', 'body' => 'I was charged twice.', 'customer_email' => 'ana@example.com'];
}

/**
 * An answer of the Anthropic API.
 *
 * @param  array<string, mixed>|string  $changes  Fields to replace in a valid answer, or the whole text
 * @return array<string, mixed>
 */
function answer(array|string $changes = [], string $stopReason = 'end_turn', int $input = 1500, int $output = 600): array
{
    $text = is_string($changes) ? $changes : json_encode([
        'category' => 'billing',
        'priority' => 'P2',
        'language' => 'en',
        'summary' => 'The customer was charged twice.',
        'suggested_reply' => 'Hello, which invoice is it about?',
        'confidence' => 0.9,
        ...$changes,
    ], JSON_THROW_ON_ERROR);

    return [
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
        'content' => $text === '' ? [] : [['type' => 'text', 'text' => $text]],
        'stop_reason' => $stopReason,
        'usage' => ['input_tokens' => $input, 'output_tokens' => $output],
    ];
}

/** @param array<string, mixed> ...$answers One for every expected call, in their order */
function fakeAi(array ...$answers): void
{
    $sequence = Http::sequence();
    foreach ($answers as $answer) {
        $sequence->push($answer);
    }
    Http::fake(['https://api.anthropic.com/v1/messages' => $sequence]);
}

function triage(Ticket $ticket): Ticket
{
    try {
        TriageTicket::dispatch($ticket);
    } catch (Throwable) {
        // The queue of the tests passes an exception on after the job was marked as failed. A worker logs it.
    }

    return $ticket->refresh();
}

/** @param list<string> $abilities */
function tokenOf(User $agent, array $abilities = ['api'], ?DateTimeInterface $expires = null): string
{
    return $agent->createToken('test', $abilities, $expires)->plainTextToken;
}

/**
 * Sends a request as an agent.
 *
 * @param  array<string, mixed>  $data
 * @param  array<string, string>  $headers
 * @return TestResponse<Response>
 */
function agent(User $agent, string $method, string $path, array $data = [], array $headers = []): TestResponse
{
    Auth::forgetGuards(); // they remember the agent of the last request

    return json($method, "/api/$path", $data, ['Authorization' => 'Bearer '.tokenOf($agent), ...$headers]);
}

/**
 * Every test goes over HTTP with a real token, because the test helper of the package skips the middleware.
 *
 * @param  array<array-key, mixed>  $params
 * @return TestResponse<Response>
 */
function mcp(string $token, string $method, array $params = []): TestResponse
{
    Auth::forgetGuards();

    return json('POST', '/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], $token === '' ? [] : ['Authorization' => "Bearer $token"]);
}

/**
 * @param  array<array-key, mixed>  $arguments
 * @return array{error: bool, text: string}
 */
function useTool(User $agent, string $tool, array $arguments, bool $write = true): array
{
    $token = tokenOf($agent, $write ? ['mcp:read', 'mcp:write'] : ['mcp:read']);
    $response = mcp($token, 'tools/call', ['name' => $tool, 'arguments' => $arguments])->assertOk();

    /** @var array{error: bool, text: string} */
    return ['error' => $response->json('result.isError') ?? $response->json('error') !== null, 'text' => $response->json('result.content.0.text') ?? $response->json('error.message')];
}

/**
 * @param  array<array-key, mixed>  $arguments
 * @return array<array-key, mixed>
 */
function resultOf(User $agent, string $tool, array $arguments): array
{
    $answer = useTool($agent, $tool, $arguments);
    expect($answer['error'])->toBeFalse($answer['text']);

    /** @var array<array-key, mixed> */
    return json_decode($answer['text'], true);
}

/** The text that was sent to the model. */
function prompt(int $call = 0): string
{
    $request = Http::recorded()[$call][0] ?? null;
    $content = data_get($request?->data(), 'messages.0.content');
    $text = is_string($content) ? $content : data_get($content, '0.text');

    return is_string($text) ? $text : '';
}
