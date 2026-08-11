<?php

namespace App\Services\Playback;

use App\Models\WatchProgress;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;

/**
 * Write-behind buffer in front of watch_progress.
 *
 * The arithmetic that makes this necessary: a 20 second heartbeat across 50,000
 * concurrent viewers is 2,500 writes a second, all UPDATEs, all against one
 * table, most of them changing a single integer by 20. Postgres will do it, and
 * the row-level locks the synchronizer needs for correctness will start queuing
 * behind each other while it does.
 *
 * So the hot value lives in Redis and only meaningful transitions reach the
 * database. "Meaningful" is defined below and is deliberately conservative:
 * losing the last few seconds of someone's position on a hard crash is
 * acceptable, losing the fact that they finished the episode is not.
 */
class ProgressWriteBuffer
{
    /** Seconds of playhead movement that justifies a durable write on its own. */
    private const POSITION_DELTA_SECONDS = 60;

    /** Maximum time a position may live only in Redis. */
    private const MAX_BUFFER_AGE_SECONDS = 120;

    /** Redis retention. Comfortably longer than any plausible session. */
    private const TTL_SECONDS = 86400;

    public function __construct(
        private readonly ProgressSynchronizer $synchronizer,
    ) {}

    /**
     * @param  array<int, ProgressPing>  $pings
     * @return array<int, SyncOutcome>
     */
    public function absorb(int $userId, array $pings, Carbon $receivedAt): array
    {
        $outcomes = [];
        $flush = [];

        foreach ($pings as $ping) {
            $key = $this->key($userId, $ping->contentId);
            $cached = $this->read($key);

            if ($this->mustPersist($ping, $cached, $receivedAt)) {
                $flush[] = $ping;

                continue;
            }

            // Absorbed. Redis holds the truth until one of the conditions above
            // trips, and reads prefer it, so the viewer never sees a stale
            // position even though the database has not been touched.
            $this->write($key, $ping, $receivedAt);

            $outcomes[] = new SyncOutcome($ping->contentId, 'buffered', $ping->positionSeconds);
        }

        if ($flush !== []) {
            $persisted = $this->synchronizer->sync($userId, $flush, $receivedAt);

            foreach ($persisted as $outcome) {
                // Redis is refreshed with whatever the database decided, not
                // with what the client sent. Otherwise a ping that lost a
                // conflict would keep winning in the cache.
                $this->writeResolved($this->key($userId, $outcome->contentId), $outcome, $receivedAt);
            }

            $outcomes = array_merge($outcomes, $persisted);
        }

        return $outcomes;
    }

    /**
     * The buffer's entire decision, in one place.
     */
    private function mustPersist(ProgressPing $ping, ?array $cached, Carbon $receivedAt): bool
    {
        // Nothing cached: first ping of a session, and the row may not exist.
        if ($cached === null) {
            return true;
        }

        // Completion. Never buffered: the Continue Watching row disappearing is
        // the visible outcome and it has to survive a crash.
        if ($ping->durationSeconds > 0 && ($ping->positionSeconds / $ping->durationSeconds) >= 0.95) {
            return true;
        }

        // A jump rather than a drift. Seeks are intent, ticks are not.
        if (abs($ping->positionSeconds - (int) $cached['position']) >= self::POSITION_DELTA_SECONDS) {
            return true;
        }

        // Age ceiling, so a long steady watch still checkpoints.
        if ($receivedAt->diffInSeconds(Carbon::parse($cached['written_at'])) >= self::MAX_BUFFER_AGE_SECONDS) {
            return true;
        }

        // A different device has entered the picture. Cross-device conflicts are
        // exactly what the synchronizer exists to arbitrate, so they never get
        // resolved in the cache.
        if (($cached['device_id'] ?? null) !== $ping->deviceId) {
            return true;
        }

        return false;
    }

    /**
     * Reads prefer Redis, because it is ahead of the database by design.
     */
    public function hottest(WatchProgress $row): int
    {
        $cached = $this->read($this->key($row->user_id, $row->content_id));

        return $cached ? (int) $cached['position'] : $row->position_seconds;
    }

    private function key(int $userId, int $contentId): string
    {
        return "progress:{$userId}:{$contentId}";
    }

    /**
     * @return array<string, mixed>|null
     */
    private function read(string $key): ?array
    {
        $raw = Redis::get($key);

        return $raw ? json_decode($raw, true) : null;
    }

    private function write(string $key, ProgressPing $ping, Carbon $receivedAt): void
    {
        Redis::setex($key, self::TTL_SECONDS, json_encode([
            'position' => $ping->positionSeconds,
            'duration' => $ping->durationSeconds,
            'device_id' => $ping->deviceId,
            'client_recorded_at' => $ping->clientRecordedAt->toIso8601String(),
            'written_at' => $receivedAt->toIso8601String(),
        ]));
    }

    private function writeResolved(string $key, SyncOutcome $outcome, Carbon $receivedAt): void
    {
        $existing = $this->read($key) ?? [];

        Redis::setex($key, self::TTL_SECONDS, json_encode([
            ...$existing,
            'position' => $outcome->authoritativePosition,
            'written_at' => $receivedAt->toIso8601String(),
        ]));
    }
}
