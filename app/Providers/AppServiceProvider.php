<?php

namespace App\Providers;

use App\Jobs\TriageTicket;
use GuzzleHttp\Client as HttpClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Horizon\Horizon;
use Meilisearch\Client as MeilisearchClient;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The client of Scout, but with a time limit: the default one waits for ever.
        $this->app->singleton(MeilisearchClient::class, fn (): MeilisearchClient => new MeilisearchClient(
            config()->string('scout.meilisearch.host'),
            config()->string('scout.meilisearch.key'),
            new HttpClient(['timeout' => 3]),
        ));
    }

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
