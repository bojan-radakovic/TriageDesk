<?php

namespace App\Providers;

use App\Jobs\TriageTicket;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Horizon\Horizon;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Model::shouldBeStrict();

        RateLimiter::for('triage', fn (TriageTicket $job) => Limit::perMinute(config()->integer('triage.per_minute'))->by($job->teamId()));

        Horizon::auth(fn (): bool => config()->boolean('horizon.dashboard'));

        Event::listen(function (DiagnosingHealth $event): void {
            DB::select('SELECT 1');
            Queue::size();
        });
    }
}
