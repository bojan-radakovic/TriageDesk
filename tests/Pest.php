<?php

use App\Models\Team;
use App\WebhookSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

use function Pest\Laravel\call;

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
