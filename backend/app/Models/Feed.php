<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Feed extends Model
{
    use HasFactory, SoftDeletes;

    protected $guarded = [];

    protected $casts = [
        'http_headers' => 'array',
        'auth' => 'encrypted:array',
        'namespaces' => 'array',
        'last_synced_at' => 'datetime',
        'sample_captured_at' => 'datetime',
    ];

    protected $hidden = ['auth'];

    public function contentMappings(): HasMany
    {
        return $this->hasMany(ContentMapping::class);
    }

    public function contents(): HasMany
    {
        return $this->hasMany(Content::class);
    }

    /**
     * Removing a feed disables it. It does not delete the content.
     *
     * The post asked for admins to be able to remove feeds, and the obvious
     * implementation orphans everything that feed ever published, including
     * items already scheduled into the Live Guide. Soft delete plus archive
     * keeps the guide intact and keeps the action reversible.
     */
    public function deactivate(): void
    {
        $this->update(['status' => 'paused']);
        $this->contents()->update(['status' => 'archived']);
    }

    public function isDueForSync(): bool
    {
        if ($this->status !== 'active') {
            return false;
        }

        // Back off a failing provider instead of hammering it on every tick.
        // Capped so a provider that recovers is picked up within the hour.
        if ($this->consecutive_failures > 0) {
            $backoff = min(2 ** $this->consecutive_failures, 60);

            return $this->last_synced_at?->addMinutes($backoff)->isPast() ?? true;
        }

        return true;
    }
}
