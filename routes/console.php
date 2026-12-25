<?php

use App\Console\Commands\CheckSla;
use App\Console\Commands\RecoverTickets;
use App\Console\Commands\SendReplies;
use Illuminate\Support\Facades\Schedule;

Schedule::command(RecoverTickets::class)->everyMinute();
Schedule::command(CheckSla::class)->everyMinute();
Schedule::command(SendReplies::class)->everyMinute();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
