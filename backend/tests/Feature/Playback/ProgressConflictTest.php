<?php

use App\Models\Content;
use App\Models\User;
use App\Models\WatchProgress;
use App\Services\Playback\ProgressPing;
use App\Services\Playback\ProgressSynchronizer;
use Illuminate\Support\Carbon;

/**
 * The exact question: what happens when a progress timestamp updates across
 * multiple devices simultaneously.
 *
 * Each test below is a real sequence that happens in production, written so the
 * behaviour is legible without reading the implementation.
 */
beforeEach(function () {
    $this->sync = new ProgressSynchronizer;
    $this->user = User::factory()->create();
    $this->content = Content::factory()->create(['duration_seconds' => 3600]);
});

function ping(int $contentId, int $position, string $device, Carbon $recordedAt): ProgressPing
{
    return new ProgressPing(
        contentId: $contentId,
        positionSeconds: $position,
        durationSeconds: 3600,
        clientRecordedAt: $recordedAt,
        deviceId: $device,
        deviceType: str_contains($device, 'roku') ? 'roku' : 'ios',
    );
}

it('lets the device with the newer playback clock win, not the one that arrives last', function () {
    $now = Carbon::parse('2026-08-11 10:00:00');

    // The phone is genuinely ahead: watched to 12:30, reported at 10:00:00.
    $this->sync->sync($this->user->id, [
        ping($this->content->id, 750, 'phone-1', $now),
    ], $now);

    // The TV's ping was recorded 90 seconds EARLIER but only reaches the server
    // now, because it sat in a retry queue on bad wifi. Under naive
    // last-write-wins this clobbers the phone and rewinds the viewer.
    $outcomes = $this->sync->sync($this->user->id, [
        ping($this->content->id, 190, 'roku-1', $now->copy()->subSeconds(90)),
    ], $now->copy()->addSeconds(30));

    expect($outcomes[0]->status)->toBe('stale')
        ->and(WatchProgress::first()->position_seconds)->toBe(750);

    // And the losing device is told where it actually should be, so it corrects
    // itself immediately rather than at the next cold start.
    expect($outcomes[0]->authoritativePosition)->toBe(750);
});

it('blocks a woken device from rewinding the viewer with its own stale cache', function () {
    $now = Carbon::parse('2026-08-11 10:00:00');

    $this->sync->sync($this->user->id, [
        ping($this->content->id, 1800, 'phone-1', $now),
    ], $now);

    // The TV wakes from sleep, resumes from its own last known position of 03:10
    // and reports it with a perfectly fresh clock. Newer clock, older playhead.
    // Timestamp comparison alone accepts this. It is the wrong answer.
    $outcomes = $this->sync->sync($this->user->id, [
        ping($this->content->id, 190, 'roku-1', $now->copy()->addSeconds(20)),
    ], $now->copy()->addSeconds(20));

    expect($outcomes[0]->status)->toBe('rewind_blocked')
        ->and(WatchProgress::first()->position_seconds)->toBe(1800);
});

it('accepts a rewind once the viewer has clearly moved to the other device', function () {
    $now = Carbon::parse('2026-08-11 10:00:00');

    $this->sync->sync($this->user->id, [
        ping($this->content->id, 1800, 'phone-1', $now),
    ], $now);

    // Five minutes later the TV is still reporting from near the start. That is
    // not a stale cache, that is someone deliberately rewatching, and refusing
    // it forever would be its own bug.
    $later = $now->copy()->addMinutes(5);

    $outcomes = $this->sync->sync($this->user->id, [
        ping($this->content->id, 190, 'roku-1', $later),
    ], $later);

    expect($outcomes[0]->status)->toBe('accept')
        ->and(WatchProgress::first()->position_seconds)->toBe(190);
});

it('always lets a device correct its own position backwards', function () {
    $now = Carbon::parse('2026-08-11 10:00:00');

    $this->sync->sync($this->user->id, [
        ping($this->content->id, 1800, 'roku-1', $now),
    ], $now);

    // The viewer pressed rewind on the device they are holding. Blocking this
    // would make the scrub bar snap forward under their thumb.
    $outcomes = $this->sync->sync($this->user->id, [
        ping($this->content->id, 1500, 'roku-1', $now->copy()->addSeconds(5)),
    ], $now->copy()->addSeconds(5));

    expect($outcomes[0]->status)->toBe('accept')
        ->and(WatchProgress::first()->position_seconds)->toBe(1500);
});

it('ignores a client clock that is implausibly wrong', function () {
    $now = Carbon::parse('2026-08-11 10:00:00');

    $this->sync->sync($this->user->id, [
        ping($this->content->id, 900, 'phone-1', $now),
    ], $now);

    // A TV that cold-booted before NTP settled reports a clock two days ahead.
    // Trusted, it would win every conflict for this title forever.
    $outcomes = $this->sync->sync($this->user->id, [
        ping($this->content->id, 300, 'roku-1', $now->copy()->addDays(2)),
    ], $now->copy()->addSeconds(10));

    expect($outcomes[0]->status)->toBe('rewind_blocked')
        ->and(WatchProgress::first()->position_seconds)->toBe(900);
});

it('collapses a batch of queued pings to the newest per title', function () {
    $now = Carbon::parse('2026-08-11 10:00:00');

    // A TV coming back from sleep flushes five minutes of queued heartbeats in
    // one request. Only the newest can possibly matter, and applying all five
    // would be five locked transactions for one outcome.
    $outcomes = $this->sync->sync($this->user->id, [
        ping($this->content->id, 100, 'roku-1', $now),
        ping($this->content->id, 120, 'roku-1', $now->copy()->addSeconds(20)),
        ping($this->content->id, 140, 'roku-1', $now->copy()->addSeconds(40)),
        ping($this->content->id, 160, 'roku-1', $now->copy()->addSeconds(60)),
    ], $now->copy()->addSeconds(65));

    expect($outcomes)->toHaveCount(1)
        ->and(WatchProgress::first()->position_seconds)->toBe(160)
        ->and(WatchProgress::first()->revision)->toBe(1);
});

it('drops the title out of continue watching once it is effectively finished', function () {
    $now = Carbon::parse('2026-08-11 10:00:00');

    // 96 percent. The rest is credits, and offering it back reads as broken.
    $this->sync->sync($this->user->id, [
        ping($this->content->id, 3456, 'phone-1', $now),
    ], $now);

    expect(WatchProgress::first()->completed)->toBeTrue()
        ->and($this->sync->continueWatching($this->user->id))->toHaveCount(0);
});
