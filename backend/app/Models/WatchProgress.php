<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WatchProgress extends Model
{
    use HasFactory;

    protected $table = 'watch_progress';

    protected $guarded = [];

    protected $casts = [
        'client_recorded_at' => 'datetime',
        'completed' => 'boolean',
        'position_seconds' => 'integer',
        'duration_seconds' => 'integer',
        'revision' => 'integer',
    ];

    public function content(): BelongsTo
    {
        return $this->belongsTo(Content::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
