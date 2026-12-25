<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('team:mcp-token {email : Address of the agent} {--write : Also allow changes}')]
#[Description('Create a token for the AI client of an agent')]
class CreateMcpToken extends Command
{
    public function handle(): int
    {
        $agent = User::query()->where('email', $this->argument('email'))->first();
        if ($agent === null) {
            $this->error('There is no agent with this address.');

            return self::FAILURE;
        }

        $token = $this->option('write') === true
            ? $agent->issueToken('mcp-write', ['mcp:read', 'mcp:write'])
            : $agent->issueToken('mcp-read', ['mcp:read']);

        $this->line("MCP token: {$token}");
        $this->line('It is not shown again, and works for '.User::TOKEN_DAYS.' days.');

        return self::SUCCESS;
    }
}
