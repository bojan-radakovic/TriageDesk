<?php

use App\Enums\TicketStatus;
use App\Jobs\SendReply;
use App\Models\Reply;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;

use function Pest\Laravel\freezeSecond;

/** @return list<string> Every mail as "address | subject | text" */
function mails(): array
{
    $transport = Mail::mailer()->getSymfonyTransport();
    assert($transport instanceof ArrayTransport);
    $mails = [];
    foreach ($transport->messages() as $sent) {
        assert($sent instanceof SentMessage);
        $mail = $sent->getOriginalMessage();
        assert($mail instanceof Email);
        $text = $mail->getTextBody();
        $mails[] = "{$mail->getTo()[0]->getAddress()} | {$mail->getSubject()} | ".(is_string($text) ? $text : '');
    }

    return $mails;
}

/**
 * @param  array<string, mixed>  $data
 * @return TestResponse<Response>
 */
function reply(User $agent, Ticket $ticket, array $data = [], string $key = 'r1'): TestResponse
{
    return agent($agent, 'POST', "tickets/{$ticket->id}/reply", $data, $key === '' ? [] : ['Idempotency-Key' => $key]);
}

test('a reply goes to the customer, and the ticket waits', function (array $data, string $text): void {
    freezeSecond();
    $agent = User::factory()->create();
    $ticket = Ticket::factory()->for($agent->team)->create([
        'subject' => 'Invoice', 'customer_email' => 'ana@example.com', 'suggested_reply' => 'The suggestion', 'status' => 'triaged',
    ]);

    /** @var array<string, mixed> $data */
    reply($agent, $ticket, $data)->assertCreated()->assertJsonPath('data.body', $text)->assertJsonPath('data.user_id', $agent->id);

    expect(mails())->toBe(["ana@example.com | Re: Invoice | $text"])
        ->and($ticket->refresh()->status)->toBe(TicketStatus::Waiting)
        ->and($ticket->first_replied_at?->equalTo(now()))->toBeTrue()
        ->and(Reply::query()->sole()->sent_at)->not->toBeNull();
})->with(['own text' => [['body' => 'My text'], 'My text'], 'the suggestion' => [[], 'The suggestion']]);

test('the same reply twice is one mail with the same answer', function (): void {
    $agent = User::factory()->create();
    $ticket = Ticket::factory()->for($agent->team)->create();

    $first = reply($agent, $ticket, ['body' => 'Hello'])->assertCreated();
    $ticket->update(['status' => 'resolved']);
    $second = reply($agent, $ticket, ['body' => 'Hello'])->assertCreated();

    expect($second->getContent())->toBe($first->getContent())
        ->and(mails())->toHaveCount(1)
        ->and($ticket->refresh()->status)->toBe(TicketStatus::Resolved);
});

test('the same key with another text is refused', function (): void {
    $agent = User::factory()->create();
    $ticket = Ticket::factory()->for($agent->team)->create();

    reply($agent, $ticket, ['body' => 'Hello'])->assertCreated();
    reply($agent, $ticket, ['body' => 'Goodbye'])->assertConflict();

    expect(mails())->toHaveCount(1);
});

test('another key is another reply, and the first one counts for the SLA', function (): void {
    $agent = User::factory()->create();
    $ticket = Ticket::factory()->for($agent->team)->create(['first_replied_at' => '2026-05-05']);

    reply($agent, $ticket, ['body' => 'Hello'], 'r1')->assertCreated();
    reply($agent, $ticket, ['body' => 'Hello'], 'R1')->assertCreated();

    expect(mails())->toHaveCount(2)->and($ticket->refresh()->first_replied_at?->toDateString())->toBe('2026-05-05');
});

test('two tickets can use the same key', function (): void {
    $agent = User::factory()->create();
    [$one, $two] = Ticket::factory(2)->for($agent->team)->create();

    reply($agent, $one, ['body' => 'One'])->assertCreated();
    reply($agent, $two, ['body' => 'Two'])->assertCreated();

    expect(mails())->toHaveCount(2);
});

test('a wrong reply is refused', function (array $data, string $key): void {
    $agent = User::factory()->create();
    $ticket = Ticket::factory()->for($agent->team)->create(['suggested_reply' => 'The suggestion']);

    /** @var array<string, mixed> $data */
    reply($agent, $ticket, $data, $key)->assertUnprocessable();

    expect(mails())->toBe([])->and($ticket->refresh()->status)->toBe(TicketStatus::New);
})->with([
    'no key' => [[], ''],
    'long key' => [[], str_repeat('k', 256)],
    'empty body, which is not the suggestion' => [['body' => ''], 'r1'],
    'long body' => [['body' => str_repeat('a', 50001)], 'r1'],
    'body is a list' => [['body' => ['a']], 'r1'],
]);

test('without a suggestion a body is needed', function (): void {
    $agent = User::factory()->create();

    reply($agent, Ticket::factory()->for($agent->team)->create())->assertUnprocessable();
});

test('a ticket of another team cannot be answered', function (): void {
    reply(User::factory()->create(), Ticket::factory()->create(), ['body' => 'Hello'])->assertNotFound();

    expect(Reply::query()->count())->toBe(0);
});

test('a reply that could not be queued is sent later, and only once', function (): void {
    $agent = User::factory()->create();
    $ticket = Ticket::factory()->for($agent->team)->create();
    config(['queue.default' => 'broken', 'queue.connections.broken' => ['driver' => 'redis', 'connection' => 'missing']]);

    reply($agent, $ticket, ['body' => 'Hello'])->assertCreated();
    config(['queue.default' => 'sync']);
    cache()->lock('laravel_unique_job:'.SendReply::class.':'.Reply::query()->sole()->id)->forceRelease();
    Reply::query()->update(['created_at' => now()->subSeconds(119)]);
    Artisan::call('replies:send');
    expect(mails())->toBe([]);

    Reply::query()->update(['created_at' => now()->subSeconds(121)]);
    Artisan::call('replies:send');
    Artisan::call('replies:send');
    expect(mails())->toHaveCount(1);
});

test('a job for a reply that was sent does nothing', function (): void {
    $agent = User::factory()->create();
    $reply = Ticket::factory()->for($agent->team)->create()->replies()
        ->create(['user_id' => $agent->id, 'idempotency_key' => 'r1', 'body' => 'Hello', 'sent_at' => now()]);

    SendReply::dispatch($reply);

    expect(mails())->toBe([]);
});

test('the mail waits in the queue once', function (): void {
    Queue::fake();
    $agent = User::factory()->create();
    reply($agent, Ticket::factory()->for($agent->team)->create(), ['body' => 'Hello'])->assertCreated();
    Reply::query()->update(['created_at' => now()->subHour()]);

    Artisan::call('replies:send');

    Queue::assertPushedOn('background', SendReply::class);
    Queue::assertPushedTimes(SendReply::class, 1);
});

test('a reply that was sent is not queued again', function (): void {
    Queue::fake();
    $agent = User::factory()->create();
    Ticket::factory()->for($agent->team)->create()->replies()
        ->create(['user_id' => $agent->id, 'idempotency_key' => 'r1', 'body' => 'Hello', 'sent_at' => now()]);
    Reply::query()->update(['created_at' => now()->subHour()]);

    Artisan::call('replies:send');

    Queue::assertNotPushed(SendReply::class);
});

test('the commands run every minute', function (string $command): void {
    $event = collect(app(Schedule::class)->events())->sole(fn (Event $event): bool => str_contains((string) $event->command, $command));

    expect($event->expression)->toBe('* * * * *');
})->with(['replies:send', 'sla:check']);
