<?php

declare(strict_types=1);

namespace Mfd\McpRedirects\Redirect;

/**
 * A redirect target as stored in sys_redirect.target: a t3:// link or a URL.
 */
final readonly class Target
{
    public const PAGE = 'page';

    public const FILE = 'file';

    public const URL = 'url';

    public const OTHER = 'other';

    private function __construct(
        public string $type,
        public ?int $uid = null,
        public ?string $host = null,
        public ?string $path = null,
    ) {}

    public static function parse(string $target): self
    {
        $target = trim($target);
        if (preg_match('#^t3://(page|file)\?(?:[^\#]*&)?uid=(\d+)(?:&[^\#]*)?(?:\#.*)?$#', $target, $m) === 1) {
            return new self($m[1], (int)$m[2]);
        }

        if (str_starts_with($target, 't3://') && preg_match('#^t3://(page|file)\b#', $target) !== 1) {
            return new self(self::OTHER);
        }

        if (str_starts_with($target, '/') && !str_starts_with($target, '//')) {
            return new self(self::URL, null, null, self::path($target));
        }

        if (preg_match('#^https?://[^/?\#\s]+#i', $target) === 1) {
            $parts = parse_url($target);
            if ($parts !== false && isset($parts['host'])) {
                return new self(self::URL, null, strtolower($parts['host']), self::path(($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '')));
            }
        }

        throw new \InvalidArgumentException('Target "' . $target . '" is not a t3://page?uid=N or t3://file?uid=N link, an absolute http(s) URL or a path starting with "/".', 1790001001);
    }

    /**
     * Path of a source or URL: always with a leading slash.
     */
    public static function path(string $path): string
    {
        $path = trim($path);

        return str_starts_with($path, '/') ? $path : '/' . $path;
    }
}
