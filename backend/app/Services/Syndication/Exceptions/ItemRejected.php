<?php

namespace App\Services\Syndication\Exceptions;

use RuntimeException;

/**
 * One item failed its required fields. The sync continues without it.
 */
class ItemRejected extends RuntimeException {}
