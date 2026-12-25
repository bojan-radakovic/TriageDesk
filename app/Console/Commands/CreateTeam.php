<?php

namespace App\Console\Commands;

use App\Models\Team;
use App\WebhookSignature;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

#[Signature('team:create {name} {agent-name} {agent-email}')]
#[Description('Create a team with its first agent')]
class CreateTeam extends Command
{
    private const int TOKEN_DAYS = 90;

    public function handle(): int
    {
        $validator = Validator::make($this->arguments(), [
            'name' => ['required', 'string', 'max:255'],
            'agent-name' => ['required', 'string', 'max:255'],
            'agent-email' => ['required', 'email', 'max:255', 'unique:users,email'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        [$team, $token] = DB::transaction(function (): array {
            $team = Team::create(['name' => $this->argument('name'), 'webhook_secret' => WebhookSignature::newSecret()]);
            $agent = $team->users()->create(['name' => $this->argument('agent-name'), 'email' => $this->argument('agent-email')]);

            return [$team, $agent->createToken('api', ['api'], now()->addDays(self::TOKEN_DAYS))->plainTextToken];
        });

        $this->line("Team: {$team->id}");
        $this->line("Webhook secret: {$team->webhook_secret}");
        $this->line("API token: {$token}");
        $this->line('The secret and the token are not shown again. The token works for '.self::TOKEN_DAYS.' days.');

        return self::SUCCESS;
    }
}
