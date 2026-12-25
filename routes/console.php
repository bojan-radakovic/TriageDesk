<?php

use App\Console\Commands\RecoverTickets;
use Illuminate\Support\Facades\Schedule;

Schedule::command(RecoverTickets::class)->everyMinute();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
