<?php

namespace App\Models;

use App\Enums\McpOutcome;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One call of a tool. It does not keep the texts of the call, because they can contain personal data.
 *
 * @property int $id
 * @property int $team_id
 * @property int $user_id
 * @property int $token_id
 * @property string $token_name
 * @property string $tool
 * @property int|null $ticket_id
 * @property McpOutcome $outcome
 * @property int $duration_ms
 * @property Carbon $created_at
 */
#[Fillable(['team_id', 'user_id', 'token_id', 'token_name', 'tool', 'ticket_id', 'outcome', 'duration_ms'])]
class McpCall extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['outcome' => McpOutcome::class];
    }
}
