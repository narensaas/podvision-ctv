<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Content extends Model
{
    use HasFactory;

    /**
     * The contract every platform reads and every feed writes into.
     *
     * Adding to this list is a real schema decision with six client apps
     * downstream, so it lives in one place and mappings are validated against
     * it rather than accepting any string an admin types.
     */
    public const CANONICAL_FIELDS = [
        'external_id',
        'title',
        'description',
        'thumbnail_url',
        'stream_url',
        'duration_seconds',
        'category',
        'content_rating',
        'published_at',
        'captions',
        'is_premium',
    ];

    protected $guarded = [];

    protected $casts = [
        'captions' => 'array',
        'raw_payload' => 'array',
        'published_at' => 'datetime',
        'is_premium' => 'boolean',
        'duration_seconds' => 'integer',
    ];

    public function feed(): BelongsTo
    {
        return $this->belongsTo(Feed::class);
    }

    public function podcaster(): BelongsTo
    {
        return $this->belongsTo(Podcaster::class);
    }
}
