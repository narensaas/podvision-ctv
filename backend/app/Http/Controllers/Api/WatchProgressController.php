<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SyncProgressRequest;
use App\Services\Playback\ProgressPing;
use App\Services\Playback\ProgressSynchronizer;
use App\Services\Playback\ProgressWriteBuffer;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/**
 * The write path for Continue Watching.
 *
 * Throttling happens in three places, deliberately, because any single one of
 * them fails on its own:
 *
 *   1. On the client. A 20 second heartbeat, batched into one request, plus an
 *      immediate flush on pause, exit and app background. Per-second position
 *      reporting from six platforms is the version of this that melts the
 *      database, and no amount of server-side defence makes that request volume
 *      free.
 *
 *   2. At the edge, as a rate limit. Protects against a client bug or a
 *      modified app, which the first defence cannot.
 *
 *   3. At the write, via ProgressWriteBuffer. Even a well-behaved 20 second
 *      heartbeat from 50k concurrent viewers is 2,500 writes a second to one
 *      hot table. The buffer absorbs those in Redis and lets only meaningful
 *      changes through to Postgres.
 */
class WatchProgressController extends Controller
{
    public function __construct(
        private readonly ProgressSynchronizer $synchronizer,
        private readonly ProgressWriteBuffer $buffer,
    ) {}

    /**
     * POST /api/v1/progress
     *
     * Batched on purpose. A TV waking from sleep with six queued pings should
     * cost one request, not six, and the synchronizer needs to see them
     * together to pick the newest per title.
     */
    public function store(SyncProgressRequest $request): JsonResponse
    {
        $receivedAt = Carbon::now();

        $pings = array_map(
            fn (array $row) => ProgressPing::fromArray(
                $row,
                $request->header('X-Device-Id'),
                $request->header('X-Device-Type'),
            ),
            $request->validated('progress'),
        );

        // Terminal events bypass the buffer. "The user pressed stop" is the one
        // report that must be durable immediately, because it is frequently the
        // last thing that device will ever say.
        $isTerminal = $request->boolean('terminal');

        $outcomes = $isTerminal
            ? $this->synchronizer->sync($request->user()->id, $pings, $receivedAt)
            : $this->buffer->absorb($request->user()->id, $pings, $receivedAt);

        return response()->json([
            // Every ping gets a verdict and an authoritative position. A client
            // whose write lost seeks to what is returned here, which is how the
            // TV corrects itself mid-session instead of at the next cold start.
            'results' => array_map(fn ($outcome) => $outcome->toArray(), $outcomes),
            'server_time' => $receivedAt->toIso8601String(),
        ]);
    }

    /**
     * GET /api/v1/progress/continue-watching
     */
    public function continueWatching(SyncProgressRequest $request): JsonResponse
    {
        $rows = $this->synchronizer->continueWatching($request->user()->id);

        return response()->json([
            'data' => $rows->map(fn ($row) => [
                'content_id' => $row->content_id,
                'title' => $row->content->title,
                'thumbnail_url' => $row->content->thumbnail_url,
                // Sent as both, so a client does not have to divide to draw the
                // progress bar. Roku doing float maths per tile during a row
                // scroll is measurable.
                'position_seconds' => $this->buffer->hottest($row),
                'duration_seconds' => $row->duration_seconds,
                'percent' => $row->duration_seconds > 0
                    ? round($row->position_seconds / $row->duration_seconds * 100)
                    : 0,
            ]),
        ]);
    }
}
