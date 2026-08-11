<?php

namespace App\Services\Syndication;

use App\Models\Content;
use App\Models\Feed;
use App\Services\Syndication\Extractors\JsonExtractor;
use App\Services\Syndication\Extractors\XmlExtractor;

/**
 * Powers the mapping screen.
 *
 * The admin never types an expression. They see the provider's actual fields
 * with the provider's actual values beside them, click one, and click the
 * canonical field it belongs to. This class produces the left hand side of that
 * screen, and the string it returns for each path is valid input to
 * Extractor::value(), which is what makes the click safe.
 *
 * Guessing matters more than it looks. An operator who has to hand-map eleven
 * fields for every provider stops adding providers, and the syndicator quietly
 * becomes a thing only the developer touches. Which is the outcome the whole
 * feature exists to prevent.
 */
class FieldTreeInspector
{
    /**
     * Substrings that reliably indicate a canonical field, most specific first.
     *
     * @var array<string, array<int, string>>
     */
    private const HINTS = [
        'title' => ['title', 'name', 'headline'],
        'description' => ['description', 'summary', 'synopsis', 'abstract', 'subtitle'],
        'stream_url' => ['media:content/@url', 'hls', 'stream', 'playback', 'manifest', 'm3u8', 'enclosure/@url'],
        'thumbnail_url' => ['thumbnail', 'artwork', 'poster', 'image', 'cover'],
        'duration_seconds' => ['duration', 'runtime', 'length'],
        'published_at' => ['pubdate', 'published', 'released', 'airdate', 'date'],
        'external_id' => ['guid', 'id', 'ref', 'uid'],
        'category' => ['category', 'genre', 'topic'],
        'content_rating' => ['rating', 'maturity', 'certification'],
    ];

    /**
     * @return array{paths: array<string, mixed>, suggestions: array<int, array<string, mixed>>}
     */
    public function inspect(Feed $feed, string $sampleBody): array
    {
        $extractor = $feed->format === 'xml'
            ? new XmlExtractor($feed->namespaces ?? [])
            : new JsonExtractor;

        $document = $extractor->parse($sampleBody);
        $items = $extractor->items($document, $feed->items_path);

        if ($items === []) {
            // Almost always a wrong items_path rather than an empty provider,
            // and saying so saves a support round trip.
            return [
                'paths' => [],
                'suggestions' => [],
                'warning' => "No items found at [{$feed->items_path}]. Check the item path against the payload.",
            ];
        }

        $paths = $extractor->describe($items[0]);

        return [
            'paths' => $paths,
            'suggestions' => $this->suggest($paths),
        ];
    }

    /**
     * @param  array<string, mixed>  $paths
     * @return array<int, array<string, mixed>>
     */
    private function suggest(array $paths): array
    {
        $suggestions = [];

        foreach (Content::CANONICAL_FIELDS as $field) {
            $match = $this->bestMatch($field, array_keys($paths));

            if ($match === null) {
                continue;
            }

            $suggestions[] = [
                'target_field' => $field,
                'source_expression' => $match,
                'sample_value' => $paths[$match],
                // Suggested, never applied. An auto-mapping that silently gets
                // one field wrong is worse than no auto-mapping, because nobody
                // checks the ones that look right.
                'confirmed' => false,
                'transformer' => $this->guessTransformer($field, $paths[$match]),
            ];
        }

        return $suggestions;
    }

    /**
     * @param  array<int, string>  $paths
     */
    private function bestMatch(string $field, array $paths): ?string
    {
        foreach (self::HINTS[$field] ?? [] as $hint) {
            foreach ($paths as $path) {
                if (str_contains(strtolower($path), $hint)) {
                    return $path;
                }
            }
        }

        return null;
    }

    private function guessTransformer(string $field, mixed $sample): ?string
    {
        if ($field === 'duration_seconds') {
            if (is_numeric($sample)) {
                return 'duration.seconds';
            }

            // PT1H2M5S
            if (is_string($sample) && str_starts_with($sample, 'PT')) {
                return 'duration.iso8601';
            }

            // 01:02:05
            if (is_string($sample) && substr_count($sample, ':') >= 1) {
                return 'duration.hms';
            }
        }

        if ($field === 'published_at') {
            return 'date.parse';
        }

        if ($field === 'description' && is_string($sample) && str_contains($sample, '<')) {
            return 'string.strip_tags';
        }

        if (in_array($field, ['thumbnail_url', 'stream_url'], true)
            && is_string($sample)
            && str_starts_with($sample, 'http://')) {
            return 'url.https';
        }

        return null;
    }
}
