<?php

declare(strict_types=1);

namespace Reflag\Laravel\Middleware;

use Closure;
use Illuminate\Http\Request;
use Reflag\ReflagClient;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware that responds 404 unless every given flag is enabled for the signed-in user:
 * `->middleware('reflag:new-dashboard')` or `->middleware(EnsureFlagsAreEnabled::using('a', 'b'))`.
 */
final class EnsureFlagsAreEnabled
{
    public function __construct(private readonly ReflagClient $reflag)
    {
    }

    /** The middleware definition for routes that require all of the given flags. */
    public static function using(string ...$flags): string
    {
        return self::class . ':' . implode(',', $flags);
    }

    public function handle(Request $request, Closure $next, string ...$flags): Response
    {
        foreach ($flags as $flag) {
            if ($this->reflag->getFlag($flag) !== true) {
                abort(404);
            }
        }

        return $next($request);
    }
}
