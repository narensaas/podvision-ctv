<?php

namespace App\Services\Syndication\Extractors;

use App\Services\Syndication\Exceptions\UnparsablePayload;

/**
 * A deliberately small JSONPath subset: dot segments, [n], and [*].
 *
 * Full JSONPath brings filter expressions and recursive descent, which read
 * fine in a spec and are a liability in an admin text box: they let a
 * non-technical operator write something that scans an entire 40MB payload per
 * field per item. Everything real feeds need is addressable with these three.
 *
 *   $.data.items[*]
 *   $.show.title
 *   $.media[0].url
 */
class JsonExtractor implements Extractor
{
    public function parse(string $body): mixed
    {
        $decoded = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new UnparsablePayload('Invalid JSON: '.json_last_error_msg());
        }

        return $decoded;
    }

    public function items(mixed $document, string $itemsPath): array
    {
        $matches = $this->query($document, $itemsPath);

        // A path ending in [*] already yields the items. A path pointing at the
        // array itself yields one match that IS the array. Accept both, because
        // admins write both and neither is wrong.
        if (count($matches) === 1 && is_array($matches[0]) && array_is_list($matches[0])) {
            return $matches[0];
        }

        return $matches;
    }

    public function value(mixed $item, string $expression): mixed
    {
        $matches = $this->query($item, $expression);

        if ($matches === []) {
            return null;
        }

        return count($matches) === 1 ? $matches[0] : $matches;
    }

    public function describe(mixed $item): array
    {
        $paths = [];
        $this->walk($item, '$', $paths);

        return $paths;
    }

    /**
     * @return array<int, mixed> every node the expression selects
     */
    private function query(mixed $document, string $expression): array
    {
        $cursors = [$document];

        foreach ($this->segments($expression) as $segment) {
            $next = [];

            foreach ($cursors as $cursor) {
                if (! is_array($cursor)) {
                    continue;
                }

                if ($segment === '*') {
                    foreach ($cursor as $child) {
                        $next[] = $child;
                    }

                    continue;
                }

                if (array_key_exists($segment, $cursor)) {
                    $next[] = $cursor[$segment];
                }
            }

            $cursors = $next;

            // Short circuit. Without this a miss high in the path still walks
            // every remaining segment over an empty set.
            if ($cursors === []) {
                return [];
            }
        }

        return array_values(array_filter($cursors, fn ($v) => $v !== null));
    }

    /**
     * "$.data.items[*].media[0]" => ['data', 'items', '*', 'media', '0']
     *
     * @return array<int, string>
     */
    private function segments(string $expression): array
    {
        $expression = ltrim($expression, '$');
        $expression = ltrim($expression, '.');

        // Rewrite bracket syntax into dot syntax so there is one code path below.
        $expression = preg_replace('/\[(\*|\d+)\]/', '.$1', $expression) ?? '';

        return array_values(array_filter(
            explode('.', $expression),
            fn ($segment) => $segment !== ''
        ));
    }

    /**
     * @param  array<string, scalar|null>  $paths
     */
    private function walk(mixed $node, string $prefix, array &$paths, int $depth = 0): void
    {
        // Feeds nest deeper than anyone expects and a runaway walk on a large
        // payload is the difference between a mapping screen that opens and one
        // that times out.
        if ($depth > 6 || count($paths) > 400) {
            return;
        }

        if (! is_array($node)) {
            $paths[$prefix] = is_scalar($node) ? $node : null;

            return;
        }

        if (array_is_list($node)) {
            // Describe the first element only, addressed as [*]. An admin maps
            // the shape of a repeating node, never element 7 specifically.
            if (isset($node[0])) {
                $this->walk($node[0], $prefix.'[*]', $paths, $depth + 1);
            }

            return;
        }

        foreach ($node as $key => $child) {
            $this->walk($child, $prefix.'.'.$key, $paths, $depth + 1);
        }
    }
}
