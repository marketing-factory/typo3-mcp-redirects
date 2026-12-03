<?php

declare(strict_types=1);

namespace Mfd\McpRedirects\Redirect;

/**
 * Follows a redirect chain hop by hop and detects loops. Pure logic: the caller says what
 * "the next hop" is (database lookup, in-memory candidates, or the real RedirectService).
 */
final class ChainResolver
{
    public const MAX_HOPS = 10;

    /**
     * @param callable(string, string): ?array{uid: int, host: ?string, path: ?string} $next
     *        Given a host and path, returns the redirect that matches it and the host/path it points to
     *        (null where the target is not a plain URL, e.g. a file), or null when nothing matches.
     * @return array{hops: list<int>, loop: bool, truncated: bool}
     */
    public static function follow(string $host, string $path, callable $next): array
    {
        $seen = [self::key($host, $path) => true];
        $hops = [];
        $truncated = false;
        $loop = false;

        while (true) {
            $match = $next($host, $path);
            if ($match === null) {
                break;
            }

            $hops[] = $match['uid'];
            if ($match['path'] === null) {
                break;
            }

            $host = $match['host'] ?? $host;
            $path = $match['path'];
            if (isset($seen[self::key($host, $path)])) {
                $loop = true;
                break;
            }

            $seen[self::key($host, $path)] = true;
            if (count($hops) >= self::MAX_HOPS) {
                $truncated = true;
                break;
            }
        }

        return ['hops' => $hops, 'loop' => $loop, 'truncated' => $truncated];
    }

    /**
     * Same address regardless of host case and a trailing slash, like the redirect matching.
     */
    public static function key(string $host, string $path): string
    {
        return strtolower($host) . '|' . rtrim($path, '/') . '/';
    }
}
