<?php

namespace App\Services\Syndication;

readonly class RejectedItem
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public int $index,
        public string $reason,
        public array $raw = [],
    ) {}
}
