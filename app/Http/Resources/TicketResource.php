<?php

namespace App\Http\Resources;

use App\Models\Ticket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Ticket
 */
class TicketResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'channel' => $this->channel,
            'subject' => $this->subject,
            'body' => $this->body,
            'customer_email' => $this->customer_email,
            'category' => $this->category,
            'priority' => $this->priority,
            'language' => $this->language,
            'summary' => $this->summary,
            'suggested_reply' => $this->suggested_reply,
            'triage_confidence' => $this->triage_confidence,
            'needs_human_reason' => $this->needs_human_reason,
            'assigned_to' => $this->assigned_to,
            'sla_due_at' => $this->sla_due_at,
            'sla_breached_at' => $this->sla_breached_at,
            'first_replied_at' => $this->first_replied_at,
            'created_at' => $this->created_at,
            'notes' => $this->whenLoaded('notes', fn () => $this->notes->map->only('id', 'user_id', 'source', 'body', 'created_at')),
            'replies' => $this->whenLoaded('replies', fn () => $this->replies->map->only('id', 'user_id', 'body', 'created_at')),
        ];
    }
}
