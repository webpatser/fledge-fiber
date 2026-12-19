<?php

declare(strict_types=1);

namespace Fledge\Async\Uri;

/**
 * Thrown when a URI, URI component or query pair cannot be parsed or built.
 *
 * Extends \InvalidArgumentException as PSR-7 requires for the with*() methods, so callers catching
 * \Exception or \InvalidArgumentException (as they did with league/uri's SyntaxError) keep working.
 */
final class UriSyntaxError extends \InvalidArgumentException
{
}
