<?php

namespace App\Models;

use App\Enums\AiCallOutcome;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One paid call to the model, also when its answer was of no use.
 *
 * @property int $id
 * @property int $team_id
 * @property int $ticket_id
 * @property string $model
 * @property AiCallOutcome $outcome
 * @property int|null $input_tokens
 * @property int|null $output_tokens
 * @property int|null $cost_nano_usd
 */
#[Fillable(['team_id', 'ticket_id', 'model', 'outcome', 'input_tokens', 'output_tokens', 'cost_nano_usd'])]
class AiCall extends Model
{
    protected function casts(): array
    {
        return ['outcome' => AiCallOutcome::class];
    }
}
