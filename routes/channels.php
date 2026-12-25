<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('teams.{teamId}', fn (User $user, string $teamId): bool => (string) $user->team_id === $teamId);
