<?php

namespace App\Services\Syndication\Exceptions;

use RuntimeException;

/**
 * The body came back but it is not the format the feed claims to be.
 *
 * Separate from a transport failure on purpose: a 500 from the provider is
 * retried, a broken document is not, because retrying it produces the same
 * broken document and burns the schedule.
 */
class UnparsablePayload extends RuntimeException {}
