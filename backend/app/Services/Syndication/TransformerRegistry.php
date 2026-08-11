<?php

namespace App\Services\Syndication;

use Carbon\CarbonInterval;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Named, argument-driven value transforms, selected per mapping row.
 *
 * These exist because extraction alone is not normalization. Three providers
 * all "have a duration": one sends 3725, one sends "01:02:05", one sends
 * "PT1H2M5S". The canonical column is an integer of seconds, and which of the
 * three a given feed speaks is configuration, not code.
 *
 * Adding a transform is the one thing here that is a deploy. That is deliberate:
 * arbitrary user-supplied transformation logic is a remote code execution
 * surface, so the set is closed and the admin only ever picks from it.
 */
class TransformerRegistry
{
    /** @var array<string, callable(mixed, array): mixed> */
    private array $transformers = [];

    public function __construct()
    {
        $this->registerDefaults();
    }

    public function register(string $name, callable $handler): void
    {
        $this->transformers[$name] = $handler;
    }

    public function has(string $name): bool
    {
        return isset($this->transformers[$name]);
    }

    /**
     * @return array<int, string> for the mapping screen's transformer dropdown
     */
    public function available(): array
    {
        return array_keys($this->transformers);
    }

    /**
     * @param  array<string, mixed>  $args
     */
    public function apply(?string $name, mixed $value, array $args = []): mixed
    {
        if ($name === null || $name === '' || $value === null) {
            return $value;
        }

        if (! $this->has($name)) {
            // An unknown transform must not silently pass the raw value through.
            // That is how a feed ends up with "PT1H2M5S" in an integer column.
            throw new \InvalidArgumentException("Unknown transformer [{$name}].");
        }

        return ($this->transformers[$name])($value, $args);
    }

    private function registerDefaults(): void
    {
        // ---- duration -> integer seconds ---------------------------------
        $this->register('duration.seconds', fn ($v) => (int) $v);

        $this->register('duration.iso8601', function ($v) {
            // PT1H2M5S. Providers also emit P0DT0H45M0S, which CarbonInterval
            // handles, and bare "3725", which it does not.
            if (is_numeric($v)) {
                return (int) $v;
            }

            try {
                return (int) CarbonInterval::make((string) $v)?->totalSeconds;
            } catch (\Throwable) {
                return null;
            }
        });

        $this->register('duration.hms', function ($v) {
            // "01:02:05" and "62:05" are both in the wild. Parse right to left so
            // the missing leading unit is the one that gets dropped, not seconds.
            $parts = array_reverse(explode(':', (string) $v));
            $seconds = 0;

            foreach ($parts as $index => $part) {
                $seconds += (int) $part * (60 ** $index);
            }

            return $seconds;
        });

        // ---- dates -------------------------------------------------------
        $this->register('date.parse', function ($v, $args) {
            try {
                $date = isset($args['format'])
                    ? Carbon::createFromFormat($args['format'], (string) $v)
                    : Carbon::parse((string) $v);

                // Feeds carry mixed offsets (RFC 2822 from RSS, ISO from JSON).
                // Everything is stored UTC so the Live Guide can sort across
                // providers without per-feed timezone knowledge.
                return $date?->utc();
            } catch (\Throwable) {
                return null;
            }
        });

        // ---- strings -----------------------------------------------------
        $this->register('string.trim', fn ($v) => trim((string) $v));

        $this->register('string.strip_tags', function ($v, $args) {
            // Podcast descriptions arrive as HTML far more often than not, and
            // a 10-foot TV label renders the tags literally if they survive.
            $clean = strip_tags(html_entity_decode((string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $clean = preg_replace('/\s+/u', ' ', $clean) ?? '';
            $clean = trim($clean);

            return isset($args['limit']) ? Str::limit($clean, (int) $args['limit']) : $clean;
        });

        $this->register('string.template', fn ($v, $args) => str_replace(
            '{value}', (string) $v, (string) ($args['template'] ?? '{value}')
        ));

        // ---- urls --------------------------------------------------------
        $this->register('url.https', function ($v) {
            // A single http asset on an https page blocks playback in the browser
            // and fails outright on tvOS ATS.
            return preg_replace('#^http://#i', 'https://', (string) $v);
        });

        $this->register('url.absolute', fn ($v, $args) => str_starts_with((string) $v, 'http')
            ? (string) $v
            : rtrim((string) ($args['base'] ?? ''), '/').'/'.ltrim((string) $v, '/'));

        // ---- vocabularies ------------------------------------------------
        $this->register('enum.map', function ($v, $args) {
            // Provider vocabularies never match ours. "Comedy & Talk" => comedy.
            $map = $args['map'] ?? [];
            $key = (string) $v;

            return $map[$key]
                ?? $map[Str::lower($key)]
                ?? ($args['default'] ?? null);
        });

        $this->register('rating.map', function ($v, $args) {
            // TV Content Ratings are a store-review requirement, and every
            // provider spells them differently. Default is the safe direction:
            // over-restrict rather than under-restrict.
            $map = $args['map'] ?? [];

            return $map[Str::upper((string) $v)] ?? ($args['default'] ?? 'TV-MA');
        });

        // ---- shapes ------------------------------------------------------
        $this->register('array.first', fn ($v) => is_array($v) ? ($v[0] ?? null) : $v);

        $this->register('array.join', fn ($v, $args) => is_array($v)
            ? implode($args['glue'] ?? ', ', $v)
            : $v);

        $this->register('cast.int', fn ($v) => (int) $v);

        $this->register('cast.bool', fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false);
    }
}
