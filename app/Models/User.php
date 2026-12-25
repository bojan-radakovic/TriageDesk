<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * A support agent. Agents have no password, only API tokens.
 *
 * @property int $id
 * @property int $team_id
 * @property string $name
 * @property string $email
 * @property-read Team $team
 */
#[Fillable(['name', 'email'])]
class User extends Authenticatable
{
    /** @use HasApiTokens<PersonalAccessToken> */
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    public const int TOKEN_DAYS = 90;

    /** @param list<string> $abilities */
    public function issueToken(string $name, array $abilities): string
    {
        return $this->createToken($name, $abilities, now()->addDays(self::TOKEN_DAYS))->plainTextToken;
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }
}
