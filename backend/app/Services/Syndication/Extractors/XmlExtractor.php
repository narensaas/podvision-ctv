<?php

namespace App\Services\Syndication\Extractors;

use App\Services\Syndication\Exceptions\UnparsablePayload;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMNodeList;
use DOMXPath;

/**
 * RSS, MRSS, Atom and plain XML, addressed with real XPath.
 *
 * The part that bites: MRSS puts almost everything an ingest actually wants
 * behind a namespace prefix. //media:content matches nothing unless that prefix
 * is registered against the exact URI the document declares, and a feed that
 * declares media:  as "http://search.yahoo.com/mrss/" versus the trailing-slash
 * variant is a different URI. So prefixes are stored per feed, and anything the
 * document declares itself is auto-registered on top.
 */
class XmlExtractor implements Extractor
{
    /** @var array<string, string> prefix => namespace URI, from the feed record */
    private array $namespaces;

    private ?DOMXPath $xpath = null;

    /**
     * @param  array<string, string>  $namespaces
     */
    public function __construct(array $namespaces = [])
    {
        $this->namespaces = $namespaces + [
            // Registered by default because they cover most podcast feeds and an
            // admin should not have to know what a namespace is to map a title.
            'media' => 'http://search.yahoo.com/mrss/',
            'itunes' => 'http://www.itunes.com/dtds/podcast-1.0.dtd',
            'content' => 'http://purl.org/rss/1.0/modules/content/',
            'atom' => 'http://www.w3.org/2005/Atom',
            'dc' => 'http://purl.org/dc/elements/1.1/',
        ];
    }

    public function parse(string $body): mixed
    {
        // Providers ship malformed XML regularly. libxml's default is to emit
        // warnings into PHP's error handler and return a partial tree, so errors
        // are captured and turned into one decision: usable, or quarantine.
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $document = new DOMDocument;
        // LIBXML_NOCDATA folds <![CDATA[..]]> into text. Without it, half the
        // descriptions in a typical podcast feed extract as an empty string.
        $loaded = $document->loadXML($body, LIBXML_NOCDATA | LIBXML_NONET | LIBXML_COMPACT);

        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            $first = $errors[0]->message ?? 'unknown parse error';
            throw new UnparsablePayload('Invalid XML: '.trim($first));
        }

        $this->xpath = new DOMXPath($document);

        foreach ($this->namespaces as $prefix => $uri) {
            $this->xpath->registerNamespace($prefix, $uri);
        }

        // Whatever the document declares wins over our defaults, because the
        // document is the authority on its own URIs.
        foreach ($this->declaredNamespaces($document) as $prefix => $uri) {
            $this->xpath->registerNamespace($prefix, $uri);
        }

        return $document;
    }

    public function items(mixed $document, string $itemsPath): array
    {
        $nodes = $this->evaluate($itemsPath, null);

        return $nodes instanceof DOMNodeList ? iterator_to_array($nodes) : [];
    }

    public function value(mixed $item, string $expression): mixed
    {
        $result = $this->evaluate($expression, $item);

        if ($result instanceof DOMNodeList) {
            if ($result->length === 0) {
                return null;
            }

            if ($result->length === 1) {
                return $this->scalar($result->item(0));
            }

            return array_map(fn (DOMNode $n) => $this->scalar($n), iterator_to_array($result));
        }

        // count(), string(), concat() and friends come back already evaluated.
        return $result === '' ? null : $result;
    }

    public function describe(mixed $item): array
    {
        $paths = [];
        $this->walk($item, '', $paths);

        return $paths;
    }

    private function evaluate(string $expression, ?DOMNode $context): mixed
    {
        if (! $this->xpath) {
            return null;
        }

        // A bad expression from the mapping screen must not take the worker down.
        $previous = libxml_use_internal_errors(true);
        $result = @$this->xpath->evaluate($expression, $context);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $result === false ? null : $result;
    }

    private function scalar(DOMNode $node): ?string
    {
        $value = trim($node->textContent);

        return $value === '' ? null : $value;
    }

    /**
     * @return array<string, string>
     */
    private function declaredNamespaces(DOMDocument $document): array
    {
        $found = [];
        $xpath = new DOMXPath($document);

        foreach ($xpath->query('//namespace::*') ?: [] as $node) {
            $prefix = $node->localName;

            if ($prefix && $prefix !== 'xmlns' && $prefix !== 'xml') {
                $found[$prefix] = $node->nodeValue;
            }
        }

        return $found;
    }

    /**
     * @param  array<string, scalar|null>  $paths
     */
    private function walk(DOMNode $node, string $prefix, array &$paths, int $depth = 0): void
    {
        if ($depth > 6 || count($paths) > 400) {
            return;
        }

        foreach ($node->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            // nodeName keeps the prefix (media:thumbnail), which is exactly what
            // has to go back into source_expression for it to resolve.
            $path = $prefix === '' ? $child->nodeName : $prefix.'/'.$child->nodeName;

            // Attributes matter more than text in MRSS: the stream URL is
            // media:content/@url, not the element's text.
            foreach ($child->attributes ?? [] as $attribute) {
                $paths[$path.'/@'.$attribute->nodeName] = $attribute->nodeValue;
            }

            $hasElementChildren = false;

            foreach ($child->childNodes as $grandchild) {
                if ($grandchild instanceof DOMElement) {
                    $hasElementChildren = true;
                    break;
                }
            }

            if ($hasElementChildren) {
                $this->walk($child, $path, $paths, $depth + 1);

                continue;
            }

            $text = trim($child->textContent);

            if ($text !== '') {
                $paths[$path] = mb_strimwidth($text, 0, 160, '...');
            }
        }
    }
}
