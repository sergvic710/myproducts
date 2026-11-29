<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Lidl refused a login: a code that expired or was already used at /lidl, or a
 * refresh token it no longer accepts. Not retryable — only a new /lidl helps.
 */
class LidlAuthException extends RuntimeException {}
