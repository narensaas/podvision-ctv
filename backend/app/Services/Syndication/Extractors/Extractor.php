<?php

namespace App\Services\Syndication\Extractors;

/**
 * The only thing the normalizer knows how to do with a third-party payload.
 *
 * Everything provider-specific in this system reduces to a string expression
 * stored in content_mappings.source_expression, evaluated by one of these.
 * That is the whole reason a new provider needs no code.
 */
interface Extractor
{
    /**
     * Parse a raw HTTP body into whatever document form this extractor works on.
     *
     * @throws \App\Services\Syndication\Exceptions\UnparsablePayload
     */
    public function parse(string $body): mixed;

    /**
     * The repeating items inside the document, located by the feed's items_path.
     *
     * @return array<int, mixed>
     */
    public function items(mixed $document, string $itemsPath): array;

    /**
     * Evaluate one expression against one item.
     *
     * Returns null on a miss so the normalizer can fall through to
     * fallback_expressions and then default_value. Never throws on a miss:
     * a provider dropping an optional field is normal, not exceptional.
     */
    public function value(mixed $item, string $expression): mixed;

    /**
     * Every addressable path in a sample item, with a sample value.
     *
     * Powers the admin mapping screen. The admin clicks a path here and it
     * becomes source_expression, which is why the strings this returns must be
     * valid input to value() above.
     *
     * @return array<string, scalar|null>
     */
    public function describe(mixed $item): array;
}
