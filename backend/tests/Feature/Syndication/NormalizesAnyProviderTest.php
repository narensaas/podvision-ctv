<?php

use App\Models\ContentMapping;
use App\Models\Feed;
use App\Services\Syndication\PayloadNormalizer;
use App\Services\Syndication\TransformerRegistry;

/**
 * The claim this file exists to prove:
 *
 *   Two providers that share no field name, no format, and no vocabulary
 *   produce the identical canonical row, and the difference between them is
 *   entirely rows in content_mappings.
 *
 * If that is true, adding provider three is an admin task. If it is not true,
 * everything else in the syndication engine is decoration.
 */
beforeEach(function () {
    $this->normalizer = new PayloadNormalizer(new TransformerRegistry);
});

/*
|--------------------------------------------------------------------------
| Provider A: MRSS. Namespaced, duration as HH:MM:SS, HTML in description.
|--------------------------------------------------------------------------
*/
const MRSS_BODY = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0"
     xmlns:media="http://search.yahoo.com/mrss/"
     xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd">
  <channel>
    <item>
      <guid isPermaLink="false">vp-88213</guid>
      <title>The Long Game, Episode 12</title>
      <description><![CDATA[<p>Marco sits down with <b>three</b> founders.</p>]]></description>
      <pubDate>Tue, 04 Aug 2026 09:00:00 +0000</pubDate>
      <itunes:duration>01:02:05</itunes:duration>
      <media:thumbnail url="http://cdn.provider-a.com/thumbs/88213.jpg" />
      <media:content url="https://cdn.provider-a.com/hls/88213.m3u8" type="application/x-mpegURL" />
      <media:rating scheme="urn:v-chip">TV-14</media:rating>
      <category>Business &amp; Talk</category>
    </item>
    <item>
      <guid isPermaLink="false">vp-88214</guid>
      <!-- No media:content. This item has no stream and must be rejected,
           not saved as a title with a dead play button. -->
      <title>Trailer</title>
      <pubDate>Tue, 04 Aug 2026 10:00:00 +0000</pubDate>
    </item>
  </channel>
</rss>
XML;

/*
|--------------------------------------------------------------------------
| Provider B: JSON. Nested, snake_case, duration in ISO 8601, own vocabulary.
|--------------------------------------------------------------------------
*/
const JSON_BODY = <<<'JSON'
{
  "status": "ok",
  "data": {
    "episodes": [
      {
        "ref": "vp-88213",
        "show": { "name": "The Long Game, Episode 12" },
        "synopsis": "Marco sits down with three founders.",
        "released": "2026-08-04T09:00:00Z",
        "runtime": "PT1H2M5S",
        "artwork": { "large": "https://cdn.provider-b.com/thumbs/88213.jpg" },
        "playback": { "hls": "https://cdn.provider-b.com/hls/88213.m3u8" },
        "maturity": "PG13",
        "genre": "business-talk"
      }
    ]
  }
}
JSON;

function mapProviderA(Feed $feed): void
{
    // Everything below is a database row created from the admin mapping screen.
    // None of it is code. This is what an operator produces by clicking source
    // fields onto canonical fields.
    collect([
        ['external_id', 'guid', null, null, true],
        ['title', 'title', null, null, true],
        ['stream_url', 'media:content/@url', null, null, true],
        ['description', 'description', 'string.strip_tags', ['limit' => 500], false],
        ['duration_seconds', 'itunes:duration', 'duration.hms', null, false],
        ['thumbnail_url', 'media:thumbnail/@url', 'url.https', null, false],
        ['published_at', 'pubDate', 'date.parse', null, false],
        ['content_rating', 'media:rating', 'rating.map', ['map' => ['TV-14' => 'TV-14']], false],
        ['category', 'category', 'enum.map', ['map' => ['Business & Talk' => 'business'], 'default' => 'general'], false],
    ])->each(fn ($m) => ContentMapping::create([
        'feed_id' => $feed->id,
        'target_field' => $m[0],
        'source_expression' => $m[1],
        'transformer' => $m[2],
        'transformer_args' => $m[3],
        'is_required' => $m[4],
    ]));
}

function mapProviderB(Feed $feed): void
{
    collect([
        ['external_id', '$.ref', null, null, true],
        ['title', '$.show.name', null, null, true],
        ['stream_url', '$.playback.hls', null, null, true],
        ['description', '$.synopsis', 'string.strip_tags', ['limit' => 500], false],
        ['duration_seconds', '$.runtime', 'duration.iso8601', null, false],
        ['thumbnail_url', '$.artwork.large', 'url.https', null, false],
        ['published_at', '$.released', 'date.parse', null, false],
        ['content_rating', '$.maturity', 'rating.map', ['map' => ['PG13' => 'TV-14']], false],
        ['category', '$.genre', 'enum.map', ['map' => ['business-talk' => 'business'], 'default' => 'general'], false],
    ])->each(fn ($m) => ContentMapping::create([
        'feed_id' => $feed->id,
        'target_field' => $m[0],
        'source_expression' => $m[1],
        'transformer' => $m[2],
        'transformer_args' => $m[3],
        'is_required' => $m[4],
    ]));
}

it('normalizes two unrelated providers into the identical canonical row', function () {
    $a = Feed::factory()->create([
        'format' => 'xml',
        'items_path' => '//channel/item',
    ]);
    mapProviderA($a);

    $b = Feed::factory()->create([
        'format' => 'json',
        'items_path' => '$.data.episodes[*]',
    ]);
    mapProviderB($b);

    $fromXml = $this->normalizer->normalize($a, MRSS_BODY);
    $fromJson = $this->normalizer->normalize($b, JSON_BODY);

    $comparable = fn (array $row) => collect($row)
        ->only(['external_id', 'title', 'description', 'stream_url', 'duration_seconds', 'thumbnail_url', 'content_rating', 'category'])
        ->all();

    expect($comparable($fromXml->items[0]))->toBe([
        'external_id' => 'vp-88213',
        'title' => 'The Long Game, Episode 12',
        'description' => 'Marco sits down with three founders.',
        'stream_url' => 'https://cdn.provider-a.com/hls/88213.m3u8',
        'duration_seconds' => 3725,
        'thumbnail_url' => 'https://cdn.provider-a.com/thumbs/88213.jpg',
        'content_rating' => 'TV-14',
        'category' => 'business',
    ]);

    // Same episode, wholly different payload. Only the stream and thumbnail
    // hosts differ, because they genuinely are different CDNs.
    expect($comparable($fromJson->items[0]))
        ->toBe([
            ...$comparable($fromXml->items[0]),
            'stream_url' => 'https://cdn.provider-b.com/hls/88213.m3u8',
            'thumbnail_url' => 'https://cdn.provider-b.com/thumbs/88213.jpg',
        ]);

    // HH:MM:SS and PT1H2M5S both landed on the same integer.
    expect($fromXml->items[0]['duration_seconds'])
        ->toBe($fromJson->items[0]['duration_seconds']);
});

it('rejects an item missing a required field without failing the whole sync', function () {
    $feed = Feed::factory()->create(['format' => 'xml', 'items_path' => '//channel/item']);
    mapProviderA($feed);

    $result = $this->normalizer->normalize($feed, MRSS_BODY);

    // The trailer has no media:content. One in, one out, sync survives.
    expect($result->count())->toBe(1)
        ->and($result->rejectedCount())->toBe(1)
        ->and($result->rejected[0]->reason)->toContain('stream_url');
});

it('upgrades insecure asset urls because tvOS ATS refuses them outright', function () {
    $feed = Feed::factory()->create(['format' => 'xml', 'items_path' => '//channel/item']);
    mapProviderA($feed);

    $result = $this->normalizer->normalize($feed, MRSS_BODY);

    // The feed sent http. Left alone this is a broken image on Apple TV and a
    // mixed-content block in the browser.
    expect($result->items[0]['thumbnail_url'])->toStartWith('https://');
});

it('falls through to a fallback expression when the primary misses', function () {
    $feed = Feed::factory()->create(['format' => 'xml', 'items_path' => '//channel/item']);

    ContentMapping::create([
        'feed_id' => $feed->id,
        'target_field' => 'title',
        // MRSS in the wild is inconsistent enough that this is routine.
        'source_expression' => 'media:title',
        'fallback_expressions' => ['itunes:title', 'title'],
        'is_required' => true,
    ]);

    $result = $this->normalizer->normalize($feed, MRSS_BODY);

    expect($result->items[0]['title'])->toBe('The Long Game, Episode 12');
});

it('keeps the content hash stable when a provider reorders its keys', function () {
    $feed = Feed::factory()->create(['format' => 'json', 'items_path' => '$.data.episodes[*]']);
    mapProviderB($feed);

    $reordered = json_encode(json_decode(JSON_BODY, true));
    $shuffled = str_replace(
        '"ref": "vp-88213",',
        '',
        str_replace('"synopsis":', '"ref": "vp-88213", "synopsis":', JSON_BODY)
    );

    $first = $this->normalizer->normalize($feed, $reordered);
    $second = $this->normalizer->normalize($feed, $shuffled);

    // Without hashing the canonical form instead of the raw body, an hourly
    // sync rewrites every row every hour and Continue Watching churns with it.
    expect($first->items[0]['content_hash'])->toBe($second->items[0]['content_hash']);
});

it('contains no provider-specific branching anywhere in the engine', function () {
    // The architectural assertion. If someone ever "just adds a quick check for
    // provider X" in the normalizer, this test is what stops it reaching main.
    $engine = collect(glob(app_path('Services/Syndication/**/*.php')))
        ->merge(glob(app_path('Services/Syndication/*.php')))
        ->map(fn ($file) => file_get_contents($file))
        ->implode("\n");

    foreach (['provider-a', 'provider-b', 'videoelephant', 'maestro'] as $providerName) {
        expect(strtolower($engine))->not->toContain($providerName);
    }
});
