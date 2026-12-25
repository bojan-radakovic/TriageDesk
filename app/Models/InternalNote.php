<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A note for the agents. The customer never sees it.
 *
 * @property int $id
 * @property int $ticket_id
 * @property int $user_id
 * @property string $source How the note was written: so far always "mcp", by the AI client of the agent
 * @property string $body
 * @property Carbon $created_at
 */
#[Fillable(['user_id', 'source', 'body'])]
class InternalNote extends Model {}
