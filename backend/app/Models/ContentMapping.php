<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContentMapping extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'fallback_expressions' => 'array',
        'transformer_args' => 'array',
        'is_required' => 'boolean',
    ];

    protected static function booted(): void
    {
        // Guardrail for the mapping screen. A target_field typo would otherwise
        // save cleanly, extract cleanly, and quietly write to nothing.
        static::saving(function (self $mapping) {
            if (! in_array($mapping->target_field, Content::CANONICAL_FIELDS, true)) {
                throw new \InvalidArgumentException(
                    "[{$mapping->target_field}] is not a canonical field. ".
                    'Allowed: '.implode(', ', Content::CANONICAL_FIELDS)
                );
            }
        });
    }

    public function feed(): BelongsTo
    {
        return $this->belongsTo(Feed::class);
    }
}
