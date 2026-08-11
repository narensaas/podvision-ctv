<?php

namespace App\Services\Playback;

use App\Models\WatchProgress;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Conflict resolution for Continue Watching.
 *
 * The scenario, stated exactly: a viewer is at 12:30 on their phone. They walk
 * to the TV, which resumes from its own last known position of 03:10 and starts
 * reporting. Both devices now write to the same row. Two things must be true
 * afterwards: the viewer is never rewound by a device that knows less than they
 * do, and a device that was legitimately ahead is never silently discarded.
 *
 * Plain "last write wins on server receipt time" fails this. Receipt order is
 * not playback order: a TV on hotel wifi retries a queued heartbeat minutes
 * after the fact, and it lands after the phone's newer one and wins. So the
 * clock that decides is the client's, captured at playback, and it is validated
 * rather than trusted.
 */
class ProgressSynchronizer
{
    /**
     * Client clocks are wrong more often than anyone expects. TVs cold-boot
     * before NTP settles, and a device sitting on a wrong timezone is common.
     * Beyond this much skew the client clock is treated as unusable and server
     * receipt time is substituted.
     */
    private const MAX_CLOCK_SKEW_SECONDS = 300;

    /**
     * A backwards jump smaller than this from a different device is treated as
     * the same moment rather than a rewind. Two devices reporting the same
     * playhead a few seconds apart is normal; it is not a conflict.
     */
    private const REWIND_TOLERANCE_SECONDS = 10;

    /**
     * Past this fraction the title counts as watched and leaves Continue
     * Watching. Credits are typically the last few percent, so a viewer who
     * stopped during them does not want the row offering it back.
     */
    private const COMPLETION_THRESHOLD = 0.95;

    /**
     * At or below this the viewer effectively has not started, so it never
     * enters the row at all.
     */
    private const STARTED_THRESHOLD = 0.02;

    /**
     * @param  array<int, ProgressPing>  $pings  one batched heartbeat payload
     * @return array<int, SyncOutcome>
     */
    public function sync(int $userId, array $pings, Carbon $receivedAt): array
    {
        $outcomes = [];

        // Collapse duplicates before touching the database. A 20 second
        // heartbeat batched over five minutes carries fifteen pings for the
        // same title, and only the newest can possibly win.
        foreach ($this->latestPerContent($pings) as $ping) {
            $outcomes[] = $this->apply($userId, $ping, $receivedAt);
        }

        return $outcomes;
    }

    private function apply(int $userId, ProgressPing $ping, Carbon $receivedAt): SyncOutcome
    {
        $effectiveClock = $this->effectiveClock($ping, $receivedAt);

        // Row-level lock for the read-compare-write. Without it the phone and
        // the TV can both read the old row, both decide they win, and the later
        // commit clobbers the correct one. This is the actual race, and it is
        // narrow enough that it only shows up in production.
        return DB::transaction(function () use ($userId, $ping, $effectiveClock) {
            $existing = WatchProgress::query()
                ->where('user_id', $userId)
                ->where('content_id', $ping->contentId)
                ->lockForUpdate()
                ->first();

            if (! $existing) {
                $created = WatchProgress::create([
                    'user_id' => $userId,
                    'content_id' => $ping->contentId,
                    'position_seconds' => $ping->positionSeconds,
                    'duration_seconds' => $ping->durationSeconds,
                    'device_type' => $ping->deviceType,
                    'device_id' => $ping->deviceId,
                    'client_recorded_at' => $effectiveClock,
                    'revision' => 1,
                    'completed' => $this->isComplete($ping),
                ]);

                return new SyncOutcome($ping->contentId, 'created', $created->position_seconds);
            }

            $decision = $this->decide($existing, $ping, $effectiveClock);

            if ($decision !== 'accept') {
                // The rejected device still needs to know the truth, so the
                // authoritative position goes back in the response and the
                // client seeks to it. This is what actually stops the TV from
                // sitting on a stale position for the rest of the session.
                return new SyncOutcome($ping->contentId, $decision, $existing->position_seconds);
            }

            $existing->update([
                'position_seconds' => $ping->positionSeconds,
                'duration_seconds' => $ping->durationSeconds ?: $existing->duration_seconds,
                'device_type' => $ping->deviceType,
                'device_id' => $ping->deviceId,
                'client_recorded_at' => $effectiveClock,
                'revision' => $existing->revision + 1,
                'completed' => $this->isComplete($ping),
            ]);

            return new SyncOutcome($ping->contentId, 'accept', $ping->positionSeconds);
        });
    }

    /**
     * The rules, in the order they are applied.
     *
     * @return 'accept'|'stale'|'rewind_blocked'
     */
    private function decide(WatchProgress $existing, ProgressPing $ping, Carbon $effectiveClock): string
    {
        $sameDevice = $existing->device_id !== null
            && $existing->device_id === $ping->deviceId;

        // 1. A device may always correct itself. The viewer physically seeking
        //    backwards on the device they are holding is not a conflict, and
        //    blocking it would make the scrub bar snap forward again.
        if ($sameDevice) {
            return $effectiveClock->lessThan($existing->client_recorded_at)
                ? 'stale'    // out-of-order retry from the same device
                : 'accept';
        }

        // 2. Different device, older clock. This is the queued-retry case and
        //    the one that causes the "my TV rewound me" complaint.
        if ($effectiveClock->lessThan($existing->client_recorded_at)) {
            return 'stale';
        }

        // 3. Different device, newer clock, but proposing to move the playhead
        //    meaningfully backwards. A device that has been asleep resumes from
        //    its own cached position and reports it with a fresh clock, which
        //    passes rule 2 while being exactly the wrong answer.
        $isRewind = $ping->positionSeconds < ($existing->position_seconds - self::REWIND_TOLERANCE_SECONDS);

        if ($isRewind) {
            // Unless the newer device has been reporting for long enough that
            // the viewer is evidently watching there now, in which case they
            // did deliberately restart.
            $sustained = $effectiveClock->diffInSeconds($existing->client_recorded_at) > 120;

            return $sustained ? 'accept' : 'rewind_blocked';
        }

        return 'accept';
    }

    /**
     * Trust the client clock only as far as it is plausible.
     */
    private function effectiveClock(ProgressPing $ping, Carbon $receivedAt): Carbon
    {
        $skew = abs($ping->clientRecordedAt->diffInSeconds($receivedAt, false));

        if ($skew > self::MAX_CLOCK_SKEW_SECONDS) {
            return $receivedAt;
        }

        // A client clock running ahead would win every subsequent conflict
        // forever, so it is never allowed past the server's own now.
        return $ping->clientRecordedAt->greaterThan($receivedAt)
            ? $receivedAt
            : $ping->clientRecordedAt;
    }

    private function isComplete(ProgressPing $ping): bool
    {
        if ($ping->durationSeconds <= 0) {
            return false;
        }

        return ($ping->positionSeconds / $ping->durationSeconds) >= self::COMPLETION_THRESHOLD;
    }

    /**
     * @param  array<int, ProgressPing>  $pings
     * @return array<int, ProgressPing>
     */
    private function latestPerContent(array $pings): array
    {
        $newest = [];

        foreach ($pings as $ping) {
            $current = $newest[$ping->contentId] ?? null;

            if (! $current || $ping->clientRecordedAt->greaterThan($current->clientRecordedAt)) {
                $newest[$ping->contentId] = $ping;
            }
        }

        return array_values($newest);
    }

    public function continueWatching(int $userId, int $limit = 20)
    {
        return WatchProgress::query()
            ->with('content')
            ->where('user_id', $userId)
            ->where('completed', false)
            ->whereRaw('position_seconds > duration_seconds * ?', [self::STARTED_THRESHOLD])
            ->orderByDesc('updated_at')
            ->limit($limit)
            ->get();
    }
}
