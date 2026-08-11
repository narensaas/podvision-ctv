<?php

namespace App\Services\Syndication;

use App\Models\Feed;
use App\Services\Syndication\Extractors\Extractor;
use App\Services\Syndication\Extractors\JsonExtractor;
use App\Services\Syndication\Extractors\XmlExtractor;

/**
 * Third-party payload in, canonical rows out.
 *
 * This class contains no knowledge of any provider. Read it looking for a
 * provider name, a feed slug, or a match/switch on one and there is none. Every
 * provider-specific decision is a row in content_mappings, which is what makes
 * "add a feed" an admin action instead of a release.
 */
class PayloadNormalizer
{
    public function __construct(
        private readonly TransformerRegistry $transformers,
    ) {}

    public function normalize(Feed $feed, string $body): NormalizationResult
    {
        $extractor = $this->extractorFor($feed);
        $document = $extractor->parse($body);
        $items = $extractor->items($document, $feed->items_path);

        // Loaded once, not per item. At 40k items this is the difference between
        // one query and forty thousand.
        $mappings = $feed->contentMappings()->get();

        $normalized = [];
        $rejected = [];

        foreach ($items as $index => $item) {
            try {
                $normalized[] = $this->normalizeItem($feed, $extractor, $item, $mappings);
            } catch (Exceptions\ItemRejected $e) {
                // One malformed item must never fail the sync. A provider with
                // three bad episodes out of nine hundred still publishes the
                // eight hundred and ninety seven.
                $rejected[] = new RejectedItem(
                    index: $index,
                    reason: $e->getMessage(),
                    raw: $this->rawSnapshot($extractor, $item),
                );
            }
        }

        return new NormalizationResult($normalized, $rejected);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, \App\Models\ContentMapping>  $mappings
     *
     * @throws Exceptions\ItemRejected
     */
    private function normalizeItem(Feed $feed, Extractor $extractor, mixed $item, $mappings): array
    {
        $canonical = [];

        foreach ($mappings as $mapping) {
            $value = $this->resolve($extractor, $item, $mapping);

            if ($value === null && $mapping->is_required) {
                throw new Exceptions\ItemRejected(
                    "Required field [{$mapping->target_field}] missing. ".
                    "Tried: {$mapping->source_expression}"
                );
            }

            $canonical[$mapping->target_field] = $value;
        }

        $canonical['feed_id'] = $feed->id;
        $canonical['raw_payload'] = $this->rawSnapshot($extractor, $item);

        // Hash the canonical form, not the raw payload. Providers reorder keys
        // and rewrite whitespace between fetches; hashing raw would report every
        // item as changed on every sync and rewrite the whole table hourly.
        $canonical['content_hash'] = $this->hash($canonical);

        return $canonical;
    }

    /**
     * source_expression, then each fallback in order, then default_value.
     */
    private function resolve(Extractor $extractor, mixed $item, $mapping): mixed
    {
        $expressions = array_filter(array_merge(
            [$mapping->source_expression],
            $mapping->fallback_expressions ?? [],
        ));

        foreach ($expressions as $expression) {
            $raw = $extractor->value($item, $expression);

            if ($raw === null || $raw === '') {
                continue;
            }

            $value = $this->transformers->apply(
                $mapping->transformer,
                $raw,
                $mapping->transformer_args ?? [],
            );

            // A transform can legitimately null a present value: an unparsable
            // duration is not a duration. Keep falling through when it does.
            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return $mapping->default_value;
    }

    private function extractorFor(Feed $feed): Extractor
    {
        return match ($feed->format) {
            'json' => new JsonExtractor,
            'xml' => new XmlExtractor($feed->namespaces ?? []),
            default => throw new \InvalidArgumentException("Unsupported feed format [{$feed->format}]."),
        };
    }

    private function hash(array $canonical): string
    {
        $subject = $canonical;

        // Excluded from the hash or nothing is ever equal to itself.
        unset($subject['raw_payload'], $subject['content_hash']);
        ksort($subject);

        return sha1(json_encode($subject, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '');
    }

    private function rawSnapshot(Extractor $extractor, mixed $item): array
    {
        // Stored so support can answer "why did this episode import with no
        // thumbnail" without asking the provider to resend anything.
        return $extractor->describe($item);
    }
}
