<?php

namespace App\Models;

use App\Enums\Channel;
use App\Enums\NeedsHumanReason;
use App\Enums\Priority;
use App\Enums\TicketStatus;
use App\Events\TicketTriaged;
use App\Sla;
use Database\Factories\TicketFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Scout\Searchable;
use Throwable;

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
 * @property int|null $assigned_to
 * @property Carbon $sla_due_at
 * @property Carbon|null $sla_breached_at
 * @property Carbon|null $first_replied_at
 * @property Carbon $created_at
 * @property-read Team $team
 */
#[Fillable([
    'external_message_id', 'content_hash', 'status', 'channel', 'subject', 'body', 'customer_email', 'category', 'priority', 'language',
    'summary', 'suggested_reply', 'triage_confidence', 'needs_human_reason', 'assigned_to', 'sla_due_at', 'first_replied_at',
])]
class Ticket extends Model
{
    /** @use HasFactory<TicketFactory> */
    use HasFactory;

    use Searchable {
        queueMakeSearchable as private dispatchMakeSearchable;
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** @return HasMany<Reply, $this> */
    public function replies(): HasMany
    {
        return $this->hasMany(Reply::class);
    }

    /** @return HasMany<InternalNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(InternalNote::class);
    }

    /**
     * Stores how the triage ended, but only while the ticket is new: what an agent did in the meantime stays.
     *
     * @param  array<string, mixed>  $values
     */
    public function finishTriage(array $values): void
    {
        $done = DB::transaction(function () use ($values): bool {
            $ticket = self::query()->lockForUpdate()->findOrFail($this->id);
            if ($ticket->status !== TicketStatus::New) {
                return false;
            }

            $priority = $ticket->priority;
            $ticket->fill($values);
            $ticket->priority = $priority ?? $ticket->priority;
            $ticket->sla_due_at = Sla::dueAt($ticket->priority, $ticket->created_at);

            return $ticket->save();
        });

        if ($done) {
            TicketTriaged::announce($this);
        }
    }

    /** @return array<string, mixed> */
    public function toSearchableArray(): array
    {
        return $this->only('id', 'team_id', 'subject', 'summary', 'body');
    }

    public function searchIndexShouldBeUpdated(): bool
    {
        return $this->wasRecentlyCreated || $this->wasChanged(['subject', 'summary', 'body']);
    }

    /**
     * The ticket is already stored, so a queue that is down must not turn that into an error.
     *
     * @param  Collection<int, self>  $models
     */
    public function queueMakeSearchable($models): void
    {
        try {
            $this->dispatchMakeSearchable($models);
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected function casts(): array
    {
        return [
            'status' => TicketStatus::class,
            'channel' => Channel::class,
            'priority' => Priority::class,
            'triage_confidence' => 'float',
            'needs_human_reason' => NeedsHumanReason::class,
            'sla_due_at' => 'datetime',
            'sla_breached_at' => 'datetime',
            'first_replied_at' => 'datetime',
        ];
    }
}
