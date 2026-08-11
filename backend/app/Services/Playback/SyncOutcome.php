<?php

namespace App\Services\Playback;

/**
 * What the server did with one ping, and what the client should believe.
 *
 * `authoritativePosition` is the important field. A rejected ping still gets an
 * answer, and the client seeks to it. Silently dropping a rejected write leaves
 * the losing device convinced it is right for the rest of the session.
 */
readonly class SyncOutcome
{
    public function __construct(
        public int $contentId,
        public string $status,          // created | accept | stale | rewind_blocked
        public int $authoritativePosition,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'content_id' => $this->contentId,
            'status' => $this->status,
            'position_seconds' => $this->authoritativePosition,
        ];
    }
}
