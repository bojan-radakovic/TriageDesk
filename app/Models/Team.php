<?php

namespace App\Models;

use Database\Factories\TeamFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string $webhook_secret
 * @property list<string> $categories
 * @property float $confidence_threshold
 * @property int $daily_budget_nano_usd
 */
#[Fillable(['name', 'webhook_secret', 'categories', 'confidence_threshold', 'daily_budget_nano_usd'])]
#[Hidden(['webhook_secret'])]
class Team extends Model
{
    /** @use HasFactory<TeamFactory> */
    use HasFactory;

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** @return HasMany<Ticket, $this> */
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    protected function casts(): array
    {
        return ['webhook_secret' => 'encrypted', 'categories' => 'array', 'confidence_threshold' => 'float'];
    }
}
