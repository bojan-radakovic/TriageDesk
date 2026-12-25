<?php

namespace App\Jobs;

use App\Models\Reply;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;

/** Sends a reply to the customer. The mail driver is "log", so no real mail leaves the system. */
class SendReply implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 600;

    public function __construct(private readonly Reply $reply)
    {
        $this->onQueue('background');
    }

    public function uniqueId(): string
    {
        return (string) $this->reply->id;
    }

    public function handle(): void
    {
        if ($this->reply->sent_at !== null) {
            return;
        }

        $ticket = $this->reply->ticket;
        Mail::raw($this->reply->body, function (Message $mail) use ($ticket): void {
            $mail->to($ticket->customer_email)->subject("Re: {$ticket->subject}");
        });

        $this->reply->update(['sent_at' => now()]);
    }
}
