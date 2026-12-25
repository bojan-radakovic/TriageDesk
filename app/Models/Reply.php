<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $ticket_id
 * @property int $user_id
 * @property string $idempotency_key
 * @property string $body
 * @property Carbon|null $sent_at
 * @property Carbon $created_at
 * @property-read Ticket $ticket
 */
#[Fillable(['user_id', 'idempotency_key', 'body', 'sent_at'])]
class Reply extends Model
{
    /** @return BelongsTo<Ticket, $this> */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }
}
