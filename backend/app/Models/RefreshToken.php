<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Laravel\Sanctum\PersonalAccessToken;

#[Fillable(['tokenable_type', 'tokenable_id', 'token_hash', 'device_name', 'ip_address', 'last_access_token_id', 'expires_at', 'revoked_at'])]
#[Hidden(['token_hash'])]
class RefreshToken extends Model
{
    use HasFactory;

    protected $table = 'refresh_tokens';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function tokenable(): MorphTo
    {
        return $this->morphTo();
    }

    public function lastAccessToken(): BelongsTo
    {
        return $this->belongsTo(PersonalAccessToken::class, 'last_access_token_id');
    }
}
