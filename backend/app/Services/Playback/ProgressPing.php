<?php

namespace App\Services\Playback;

use Illuminate\Support\Carbon;

/**
 * One playhead report from one device at one moment.
 */
readonly class ProgressPing
{
    public function __construct(
        public int $contentId,
        public int $positionSeconds,
        public int $durationSeconds,
        public Carbon $clientRecordedAt,
        public ?string $deviceId = null,
        public ?string $deviceType = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(array $payload, ?string $deviceId, ?string $deviceType): self
    {
        return new self(
            contentId: (int) $payload['content_id'],
            positionSeconds: (int) $payload['position_seconds'],
            durationSeconds: (int) ($payload['duration_seconds'] ?? 0),
            clientRecordedAt: Carbon::parse($payload['client_recorded_at']),
            deviceId: $deviceId,
            deviceType: $deviceType,
        );
    }
}
