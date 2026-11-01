<?php

namespace App\Models;

use App\Services\Registrars\Registrar;
use App\Services\Registrars\Registrars;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A registrar account (NameSilo, GoDaddy, ...) whose domains can be pointed to Cloudflare. */
class RegistrarAccount extends Model
{
    protected $fillable = ['name', 'provider', 'credentials', 'is_active', 'domain_count', 'checked_at', 'last_error'];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'is_active' => 'boolean',
            'checked_at' => 'datetime',
        ];
    }

    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class);
    }

    public function registrar(): Registrar
    {
        return Registrars::make($this->provider, (array) $this->credentials);
    }

    /** "NameSilo · 主账户" */
    public function label(): string
    {
        $provider = Registrars::PROVIDERS[$this->provider]['label'] ?? $this->provider;

        return $this->name && $this->name !== $provider ? "{$provider} · {$this->name}" : $provider;
    }
}
