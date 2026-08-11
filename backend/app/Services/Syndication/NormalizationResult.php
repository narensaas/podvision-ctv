<?php

namespace App\Services\Syndication;

/**
 * What a normalization pass produced, including what it refused.
 *
 * The rejects are the point. A sync that reports "897 imported" and silently
 * drops three is the version of this that generates support tickets nobody can
 * trace, so rejects travel with the result and surface in the admin.
 */
readonly class NormalizationResult
{
    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, RejectedItem>  $rejected
     */
    public function __construct(
        public array $items = [],
        public array $rejected = [],
    ) {}

    public function count(): int
    {
        return count($this->items);
    }

    public function rejectedCount(): int
    {
        return count($this->rejected);
    }

    /**
     * Guards the dry run: a mapping that drops most of the feed is a broken
     * mapping, and it should be caught on the preview screen rather than after
     * an admin activates it against the live library.
     */
    public function rejectionRate(): float
    {
        $total = $this->count() + $this->rejectedCount();

        return $total === 0 ? 0.0 : round($this->rejectedCount() / $total, 4);
    }
}
