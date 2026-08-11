<?php

namespace App\Services\Syndication;

use App\Models\Content;
use App\Models\Feed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Fetch, normalize, upsert. The scheduled half of the syndicator.
 */
class FeedIngestor
{
    public function __construct(
        private readonly PayloadNormalizer $normalizer,
    ) {}

    /**
     * Dry run for the admin's preview screen. Normalizes and returns, writes
     * nothing. An operator sees exactly what would land before activating a
     * mapping against the live library.
     */
    public function preview(Feed $feed, int $limit = 5): NormalizationResult
    {
        $result = $this->normalizer->normalize($feed, $this->fetch($feed));

        return new NormalizationResult(
            items: array_slice($result->items, 0, $limit),
            rejected: $result->rejected,
        );
    }

    public function ingest(Feed $feed): NormalizationResult
    {
        try {
            $body = $this->fetch($feed);
            $result = $this->normalizer->normalize($feed, $body);
        } catch (\Throwable $e) {
            $feed->increment('consecutive_failures');
            $feed->update([
                'last_error' => $e->getMessage(),
                'status' => $feed->consecutive_failures >= 5 ? 'failing' : $feed->status,
            ]);

            Log::warning('Feed ingest failed', ['feed' => $feed->slug, 'error' => $e->getMessage()]);

            throw $e;
        }

        // A mapping that suddenly rejects most of a feed means the provider
        // changed their payload. Importing the survivors would quietly shrink
        // the library, so the sync aborts and the feed is flagged instead.
        if ($result->rejectionRate() > 0.5 && $result->rejectedCount() > 5) {
            $feed->update([
                'status' => 'failing',
                'last_error' => sprintf(
                    'Aborted: %d%% of items rejected. The provider payload has probably changed.',
                    (int) ($result->rejectionRate() * 100)
                ),
            ]);

            return $result;
        }

        DB::transaction(function () use ($feed, $result) {
            foreach ($result->items as $item) {
                $this->upsert($feed, $item);
            }
        });

        $feed->update([
            'last_synced_at' => now(),
            'consecutive_failures' => 0,
            'last_error' => null,
            'sample_payload' => mb_substr($body ?? '', 0, 65535),
            'sample_captured_at' => now(),
        ]);

        return $result;
    }

    private function upsert(Feed $feed, array $item): void
    {
        $existing = Content::query()
            ->where('feed_id', $feed->id)
            ->where('external_id', $item['external_id'] ?? null)
            ->first();

        // The hash check. Unchanged items cost one indexed read and no write,
        // which is what lets an hourly sync of a large catalogue stay cheap.
        if ($existing && $existing->content_hash === $item['content_hash']) {
            return;
        }

        Content::updateOrCreate(
            ['feed_id' => $feed->id, 'external_id' => $item['external_id'] ?? null],
            [...$item, 'status' => 'published'],
        );
    }

    private function fetch(Feed $feed): string
    {
        $request = Http::timeout(30)
            ->withHeaders($feed->http_headers ?? []);

        $auth = $feed->auth ?? [];

        $request = match ($auth['driver'] ?? 'none') {
            'bearer' => $request->withToken($auth['token']),
            'basic' => $request->withBasicAuth($auth['username'], $auth['password']),
            default => $request,
        };

        return $request->send($feed->http_method, $feed->source_url)->throw()->body();
    }
}
