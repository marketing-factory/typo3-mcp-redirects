<?php

declare(strict_types=1);

namespace Mfd\McpRedirects\Tests\Unit;

use Mfd\McpRedirects\Redirect\Target;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TargetTest extends TestCase
{
    /**
     * @return array<string, array{string, string, ?int, ?string, ?string}>
     */
    public static function validTargets(): array
    {
        return [
            'page' => ['t3://page?uid=24', Target::PAGE, 24, null, null],
            'page with fragment' => ['t3://page?uid=24#c453', Target::PAGE, 24, null, null],
            'page with parameters' => ['t3://page?uid=24&type=1', Target::PAGE, 24, null, null],
            'file' => ['t3://file?uid=5', Target::FILE, 5, null, null],
            'other link' => ['t3://record?identifier=x&uid=1', Target::OTHER, null, null, null],
            'absolute url' => ['https://Example.com/a/b?x=1', Target::URL, null, 'example.com', '/a/b?x=1'],
            'url without path' => ['http://example.com', Target::URL, null, 'example.com', '/'],
            'path' => ['/new', Target::URL, null, null, '/new'],
        ];
    }

    #[Test]
    #[DataProvider('validTargets')]
    public function parsesTargets(string $target, string $type, ?int $uid, ?string $host, ?string $path): void
    {
        $parsed = Target::parse($target);

        self::assertSame([$type, $uid, $host, $path], [$parsed->type, $parsed->uid, $parsed->host, $parsed->path]);
    }

    #[Test]
    #[DataProvider('invalidTargets')]
    public function rejectsInvalidTargets(string $target): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Target::parse($target);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidTargets(): array
    {
        return ['empty' => [''], 'word' => ['new-page'], 'protocol relative' => ['//example.com/x'], 'mailto' => ['mailto:a@b.de'], 'page without uid' => ['t3://page?id=1']];
    }

    #[Test]
    public function pathsAlwaysStartWithASlash(): void
    {
        self::assertSame('/old', Target::path('old'));
        self::assertSame('/old', Target::path(' /old '));
    }
}
