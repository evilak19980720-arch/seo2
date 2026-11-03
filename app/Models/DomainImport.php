<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A background 「从域名商接入」 run and its progress. */
class DomainImport extends Model
{
    protected $fillable = ['registrar_account_id', 'names', 'provision', 'status', 'total', 'done', 'ok', 'failed', 'error', 'finished_at'];

    protected function casts(): array
    {
        return ['names' => 'array', 'provision' => 'boolean', 'ok' => 'array', 'failed' => 'array', 'finished_at' => 'datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(RegistrarAccount::class, 'registrar_account_id');
    }

    public function running(): bool
    {
        return in_array($this->status, ['queued', 'running'], true);
    }

    /** No progress for a long while although it is not finished: the queue worker is not running or the job died. */
    public function stalled(): bool
    {
        return $this->running() && $this->updated_at?->lt(now()->subMinutes(20));
    }
}
