<?php

declare(strict_types=1);

namespace Mfd\McpRedirects\Tests\Unit;

use Mfd\McpRedirects\Redirect\ChainResolver;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ChainResolverTest extends TestCase
{
    /**
     * @param array<string, array{uid: int, host: ?string, path: ?string}> $edges
     */
    private function follow(string $path, array $edges): array
    {
        return ChainResolver::follow('example.com', $path, static fn(string $host, string $p): ?array => $edges[ChainResolver::key($host, $p)] ?? null);
    }

    #[Test]
    public function noMatchGivesAnEmptyChain(): void
    {
        self::assertSame(['hops' => [], 'loop' => false, 'truncated' => false], $this->follow('/a', []));
    }

    #[Test]
    public function followsAChainAndStopsAtTheEnd(): void
    {
        $edges = [
            ChainResolver::key('example.com', '/a') => ['uid' => 1, 'host' => null, 'path' => '/b'],
            ChainResolver::key('example.com', '/b') => ['uid' => 2, 'host' => null, 'path' => '/c'],
        ];

        self::assertSame(['hops' => [1, 2], 'loop' => false, 'truncated' => false], $this->follow('/a', $edges));
    }

    #[Test]
    public function detectsALoop(): void
    {
        $edges = [
            ChainResolver::key('example.com', '/a') => ['uid' => 1, 'host' => null, 'path' => '/b'],
            ChainResolver::key('example.com', '/b') => ['uid' => 2, 'host' => null, 'path' => '/a/'],
        ];

        self::assertTrue($this->follow('/a', $edges)['loop']);
    }

    #[Test]
    public function aRedirectToItselfIsALoop(): void
    {
        $edges = [ChainResolver::key('example.com', '/a') => ['uid' => 1, 'host' => null, 'path' => '/a']];

        self::assertSame(['hops' => [1], 'loop' => true, 'truncated' => false], $this->follow('/a', $edges));
    }

    #[Test]
    public function aTargetWithoutPathEndsTheChain(): void
    {
        $edges = [ChainResolver::key('example.com', '/a') => ['uid' => 1, 'host' => null, 'path' => null]];

        self::assertSame(['hops' => [1], 'loop' => false, 'truncated' => false], $this->follow('/a', $edges));
    }

    #[Test]
    public function aTargetOnAnotherHostIsLookedUpThere(): void
    {
        $edges = [
            ChainResolver::key('example.com', '/a') => ['uid' => 1, 'host' => 'other.org', 'path' => '/b'],
            ChainResolver::key('other.org', '/b') => ['uid' => 2, 'host' => null, 'path' => null],
        ];

        self::assertSame([1, 2], $this->follow('/a', $edges)['hops']);
    }

    #[Test]
    public function longChainsAreCutOff(): void
    {
        $next = static fn(string $host, string $path): array => ['uid' => 1, 'host' => null, 'path' => $path . 'x'];

        $result = ChainResolver::follow('example.com', '/a', $next);

        self::assertTrue($result['truncated']);
        self::assertCount(ChainResolver::MAX_HOPS, $result['hops']);
    }
}
