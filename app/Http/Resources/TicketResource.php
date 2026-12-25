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
            'created_at' => $this->created_at,
        ];
    }
}
