<?php

namespace App\Console\Commands;

use App\Jobs\SendReply;
use App\Models\Reply;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('replies:send')]
#[Description('Send replies that were stored but not sent, for example because Redis was down')]
class SendReplies extends Command
{
    public function handle(): int
    {
        Reply::query()
            ->whereNull('sent_at')
            ->where('created_at', '<=', now()->subMinutes(2))
            ->lazyById()
            ->each(function (Reply $reply): void {
                SendReply::dispatch($reply);
            });

        return self::SUCCESS;
    }
}
