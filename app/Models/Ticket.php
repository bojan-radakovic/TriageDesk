<?php

namespace App\Models;

use App\Enums\Channel;
use App\Enums\NeedsHumanReason;
use App\Enums\Priority;
use App\Enums\TicketStatus;
use Database\Factories\TicketFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $team_id
 * @property string $external_message_id
 * @property string $content_hash
 * @property TicketStatus $status
 * @property Channel $channel
 * @property string $subject
 * @property string $body
 * @property string $customer_email
 * @property string|null $category
 * @property Priority|null $priority
 * @property string|null $language
 * @property string|null $summary
 * @property string|null $suggested_reply
 * @property float|null $triage_confidence
 * @property NeedsHumanReason|null $needs_human_reason
 * @property Carbon $created_at
 * @property-read Team $team
 */
#[Fillable(['external_message_id', 'content_hash', 'status', 'channel', 'subject', 'body', 'customer_email'])]
class Ticket extends Model
{
    /** @use HasFactory<TicketFactory> */
    use HasFactory;

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    protected function casts(): array
    {
        return [
            'status' => TicketStatus::class,
            'channel' => Channel::class,
            'priority' => Priority::class,
            'triage_confidence' => 'float',
            'needs_human_reason' => NeedsHumanReason::class,
        ];
    }
}
