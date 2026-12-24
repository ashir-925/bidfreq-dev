<?php

namespace App\Models;

use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\Model;

class RepairAiAttempt extends Model
{
    public const CREDENTIAL_REJECTED = 'Gemini rejected the configured API credential (HTTP 401).';

    protected $guarded = [];

    protected $attributes = ['persistence_failures' => 0];
    protected $hidden = ['input', 'response', 'validated_text', 'lease_token'];

    protected $casts = [
        'input' => 'array', 'run' => 'integer', 'attempt' => 'integer', 'lease_expires_at' => 'datetime',
        'retry_at' => 'datetime', 'persistence_failures' => 'integer',
    ];

    public function waitUntil(): ?Carbon
    {
        return $this->lease_expires_at?->isFuture() ? $this->lease_expires_at : $this->retry_at;
    }

    public function hasCredentialFailure(): bool
    {
        return $this->outcome === 'failed' && in_array($this->error, [self::CREDENTIAL_REJECTED, 'Provider http error (HTTP 401)'], true);
    }
}
