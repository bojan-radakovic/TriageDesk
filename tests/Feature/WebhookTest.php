<?php

use App\Jobs\TriageTicket;
use App\Models\Team;
use App\Models\Ticket;
use App\WebhookSignature;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\assertDatabaseCount;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\freezeSecond;
use function Pest\Laravel\travel;

beforeEach(function (): void {
    Queue::fake();
});

test('a signed message becomes a ticket', function (): void {
    $team = Team::factory()->create();

    $answer = deliver($team, id: 'm1');

    $ticket = Ticket::sole();
    $answer->assertStatus(202)->assertExactJson(['id' => $ticket->id]);
    assertDatabaseHas('tickets', [
        ...message(), 'team_id' => $team->id, 'external_message_id' => 'm1', 'status' => 'new', 'channel' => 'email',
    ]);
});

test('only a new ticket is sent to the triage', function (): void {
    $team = Team::factory()->create();

    deliver($team);
    travel(1)->hours(); // so that the lock of the first job is gone
    deliver($team);
    deliver($team, ['subject' => 'Something else']);

    Queue::assertPushedTimes(TriageTicket::class, 1);
});

test('a message is accepted when the queue does not work', function (): void {
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('No Redis'));

    deliver(Team::factory()->create())->assertStatus(202);

    assertDatabaseHas('tickets', ['status' => 'new']);
});

test('the signature is the one of the Standard Webhooks specification', function (): void {
    // The example of the specification, so that not only our own signatures are accepted.
    $signature = WebhookSignature::sign(
        'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', 'msg_p5jXN8AQM9LWM0D4loKWxJek', '1614265330', '{"test": 2432232314}',
    );

    expect($signature)->toBe('v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=');
});

test('the content is stored exactly as it was sent', function (): void {
    $content = ['subject' => ' Žao mi je 😀 ', 'body' => "  first line\n\nlast line \n", 'channel' => 'api'];

    deliver(Team::factory()->create(), $content)->assertStatus(202);

    assertDatabaseHas('tickets', $content);
});

test('the same message twice is one ticket and gets the same answer', function (): void {
    $team = Team::factory()->create();

    $first = deliver($team);
    // A later attempt has a new timestamp and so a new signature.
    $second = deliver($team, signedAt: now()->getTimestamp() + 60);

    $second->assertStatus(202)->assertExactJson((array) $first->json());
    assertDatabaseCount('tickets', 1);
});

test('the same content written differently is the same message', function (): void {
    $team = Team::factory()->create();
    deliver($team, ['subject' => 'Žao mi je']);

    $body = json_encode(array_reverse([...message(), 'subject' => 'Žao mi je', 'channel' => 'email']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    deliver($team, $body)->assertStatus(202);
});

test('the answer stays the same after the ticket has changed', function (): void {
    $team = Team::factory()->create();
    $first = deliver($team);
    Ticket::sole()->update(['status' => 'resolved', 'subject' => 'Changed by an agent']);

    deliver($team)->assertStatus(202)->assertExactJson((array) $first->json());
});

test('the same id with other content is refused', function (string $field, string $value): void {
    $team = Team::factory()->create();
    deliver($team);

    deliver($team, [$field => $value])->assertStatus(409);

    assertDatabaseCount('tickets', 1);
    assertDatabaseHas('tickets', message());
})->with([
    ['subject', 'Something else'],
    ['body', 'Something else'],
    ['customer_email', 'eva@example.com'],
    ['channel', 'api'],
]);

test('an id is compared byte by byte', function (string $other): void {
    $team = Team::factory()->create();
    deliver($team, id: 'abc');

    deliver($team, id: $other)->assertStatus(202);

    assertDatabaseCount('tickets', 2);
})->with(['ABC', 'abc.']);

test('two teams can receive the same id', function (): void {
    [$a, $b] = Team::factory(2)->create();

    deliver($a);
    deliver($b)->assertStatus(202);

    expect(Ticket::pluck('team_id')->all())->toEqualCanonicalizing([$a->id, $b->id]);
});

test('a message for one team cannot be sent to another', function (): void {
    [$a, $b] = Team::factory(2)->create();

    deliver($a, to: (string) $b->id)->assertStatus(401);

    assertDatabaseCount('tickets', 0);
});

test('a team that does not exist answers like a wrong signature', function (string $to): void {
    $team = Team::factory()->create();
    $wrong = deliver($team, headers: ['webhook-signature' => 'v1,wrong']);

    deliver($team, to: $to)->assertStatus(401)->assertExactJson((array) $wrong->json());
})->with(['999999', 'acme', '-1']);

test('a team number with something after it is not a team', function (): void {
    $team = Team::factory()->create();

    deliver($team, to: "{$team->id}abc")->assertStatus(401);
});

test('a changed or missing header is refused', function (string $header, ?string $value): void {
    deliver(Team::factory()->create(), headers: [$header => $value])->assertStatus(401);

    assertDatabaseCount('tickets', 0);
})->with([
    ['webhook-id', 'm2'],
    ['webhook-id', null],
    ['webhook-timestamp', fn (): string => (string) (now()->getTimestamp() - 1)],
    ['webhook-timestamp', 'now'],
    ['webhook-timestamp', null],
    ['webhook-signature', 'v1,'],
    ['webhook-signature', ''],
    ['webhook-signature', null],
]);

test('a changed body is refused', function (): void {
    $team = Team::factory()->create();
    $timestamp = (string) now()->getTimestamp();
    $signature = WebhookSignature::sign($team->webhook_secret, 'm1', $timestamp, '{}');

    deliver($team, headers: ['webhook-signature' => $signature])->assertStatus(401);
});

test('a signature works for five minutes, in both directions', function (int $seconds, int $status): void {
    freezeSecond();

    deliver(Team::factory()->create(), signedAt: now()->getTimestamp() + $seconds)->assertStatus($status);
})->with([[-300, 202], [-301, 401], [300, 202], [301, 401]]);

test('one valid signature of several is enough', function (): void {
    $team = Team::factory()->create();
    $timestamp = (string) now()->getTimestamp();
    $body = json_encode(message(), JSON_THROW_ON_ERROR);
    $valid = WebhookSignature::sign($team->webhook_secret, 'm1', $timestamp, $body);

    deliver($team, headers: ['webhook-signature' => "v1,b2xk $valid"])->assertStatus(202);
});

test('invalid content is refused', function (array|string $content, string $field): void {
    /** @var array<string, mixed>|string $content */
    deliver(Team::factory()->create(), $content)->assertStatus(422)->assertJsonValidationErrors($field);

    assertDatabaseCount('tickets', 0);
})->with([
    'no JSON' => ['hello', 'subject'],
    'JSON without fields' => ['5', 'subject'],
    'no subject' => [['subject' => ''], 'subject'],
    'a long subject' => [['subject' => str_repeat('ž', 256)], 'subject'],
    'a list as the body' => [['body' => ['a']], 'body'],
    'a long body' => [['body' => str_repeat('a', 50_001)], 'body'],
    'no address' => [['customer_email' => 'ana'], 'customer_email'],
    'an unknown channel' => [['channel' => 'fax'], 'channel'],
]);

test('the longest content fits', function (): void {
    $content = ['subject' => str_repeat('😀', 255), 'body' => str_repeat('😀', 50_000)];
    $body = json_encode([...message(), ...$content], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    deliver(Team::factory()->create(), $body, id: str_repeat('a', 255))->assertStatus(202);

    assertDatabaseHas('tickets', $content);
});

test('an id that is too long or not ASCII is refused', function (string $id): void {
    deliver(Team::factory()->create(), id: $id)->assertStatus(422)->assertJsonValidationErrors('webhook-id');
})->with([
    'too long' => [str_repeat('a', 256)],
    'not ASCII' => ['poruka-ž'],
    'not even UTF-8' => ["\xff"],
]);

test('a body can have 256 KB', function (): void {
    $body = json_encode(message(), JSON_THROW_ON_ERROR);

    deliver(Team::factory()->create(), str_pad($body, 256 * 1024))->assertStatus(202);
});

test('a body over 256 KB is refused, but only after its signature was checked', function (string $large): void {
    $team = Team::factory()->create();

    deliver($team, $large)->assertStatus(413);
    deliver($team, $large, headers: ['webhook-signature' => 'v1,wrong'])->assertStatus(401);
})->with([
    'one byte more' => fn (): string => str_repeat(' ', 256 * 1024 + 1),
    'fewer characters than bytes' => fn (): string => str_repeat('ž', 128 * 1024 + 1),
]);
