<?php

declare(strict_types=1);

namespace Mfd\McpRedirects\Tests\Functional;

use Hn\McpServer\MCP\ToolRegistry;
use Mcp\Types\CallToolResult;
use Mfd\McpRedirects\Redirect\RedirectManager;
use Mfd\McpRedirects\Tool\RedirectCreateTool;
use Mfd\McpRedirects\Tool\RedirectDeleteTool;
use Mfd\McpRedirects\Tool\RedirectListTool;
use Mfd\McpRedirects\Tool\RedirectTestTool;
use Mfd\McpRedirects\Tool\RedirectUpdateTool;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class RedirectToolsTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['redirects', 'workspaces'];

    protected array $testExtensionsToLoad = ['hn/typo3-mcp-server', 'mfd/typo3-mcp-redirects'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/base.csv');
        $this->setUpBackendUser(1);
    }

    private function manager(): RedirectManager
    {
        return $this->get(RedirectManager::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function data(CallToolResult $result): array
    {
        self::assertFalse($result->isError, 'unexpected error: ' . $result->content[0]->text);

        return json_decode($result->content[0]->text, true, flags: JSON_THROW_ON_ERROR);
    }

    private function assertError(CallToolResult $result, string $contains): void
    {
        self::assertTrue($result->isError, 'expected an error');
        self::assertStringContainsString($contains, $result->content[0]->text);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function redirect(string $path, string $target = 't3://page?uid=24', array $overrides = []): array
    {
        return ['source_path' => $path, 'target' => $target] + $overrides;
    }

    /**
     * @param list<array<string, mixed>> $redirects
     * @return list<array<string, mixed>>
     */
    private function create(array $redirects): array
    {
        return $this->data((new RedirectCreateTool($this->manager()))->execute(['redirects' => $redirects]))['created'];
    }

    /**
     * Counts rows of sys_redirect including disabled ones (Connection::count() hides them).
     */
    private function redirectCount(int $deleted = 0): int
    {
        $queryBuilder = $this->get(ConnectionPool::class)->getQueryBuilderForTable('sys_redirect');
        $queryBuilder->getRestrictions()->removeAll();

        return (int)$queryBuilder->count('uid')->from('sys_redirect')->where($queryBuilder->expr()->eq('deleted', $deleted))->executeQuery()->fetchOne();
    }

    #[Test]
    public function allToolsAreRegisteredWithAUsableSchema(): void
    {
        $tools = $this->get(ToolRegistry::class)->getTools();

        foreach (['RedirectList', 'RedirectCreate', 'RedirectUpdate', 'RedirectDelete', 'RedirectTest'] as $name) {
            self::assertArrayHasKey($name, $tools);
            $schema = $tools[$name]->getSchema();
            self::assertNotSame('', $schema['description']);
            self::assertSame('object', $schema['inputSchema']['type']);
            self::assertSame([], array_diff($schema['inputSchema']['required'] ?? [], array_keys($schema['inputSchema']['properties'])), $name);
        }
    }

    #[Test]
    public function createsRedirectsWithDefaults(): void
    {
        $created = $this->create([$this->redirect('old', 't3://page?uid=24#c5'), $this->redirect('/ext', 'https://example.org/x', ['target_statuscode' => 302, 'force_https' => true])]);

        self::assertCount(2, $created);
        self::assertSame('*', $created[0]['source_host']);
        self::assertSame('/old', $created[0]['source_path']);
        self::assertSame(301, $created[0]['target_statuscode']);
        self::assertSame(302, $created[1]['target_statuscode']);
        self::assertTrue($created[1]['force_https']);
        self::assertSame(2, $this->redirectCount());
    }

    #[Test]
    public function aCreatedRedirectActuallyMatches(): void
    {
        $this->create([$this->redirect('/old', 't3://page?uid=24', ['source_host' => 'Example.COM'])]);

        $result = $this->data((new RedirectTestTool($this->manager()))->execute(['url' => 'https://example.com/old/']));

        self::assertTrue($result['matched']);
        self::assertSame('/old', $result['redirect']['source_path']);
        self::assertFalse($result['loop']);
    }

    #[Test]
    public function aWriteIsRejectedWhollyIfOneItemIsInvalid(): void
    {
        $result = (new RedirectCreateTool($this->manager()))->execute(['redirects' => [$this->redirect('/ok'), $this->redirect('/bad', 't3://page?uid=999')]]);

        $this->assertError($result, 'uid 999');
        self::assertSame(0, $this->redirectCount());
    }

    #[Test]
    public function rejectsDeletedPagesBadUrlsAndBadRegexps(): void
    {
        $tool = new RedirectCreateTool($this->manager());

        $this->assertError($tool->execute(['redirects' => [$this->redirect('/a', 't3://page?uid=26')]]), 'uid 26');
        $this->assertError($tool->execute(['redirects' => [$this->redirect('/a', 'new-page')]]), 'is not a t3://page');
        $this->assertError($tool->execute(['redirects' => [$this->redirect('/a', 't3://file?uid=77')]]), 'uid 77');
        $this->assertError($tool->execute(['redirects' => [$this->redirect('/a', '/b', ['target_statuscode' => 200])]]), 'target_statuscode');
        $this->assertError($tool->execute(['redirects' => [$this->redirect('/(', '/b', ['is_regexp' => true])]]), 'regular expression');
        $this->assertError($tool->execute(['redirects' => []]), 'at least one');
        self::assertSame(0, $this->redirectCount());
    }

    #[Test]
    public function rejectsDuplicatesAgainstTheDatabaseAndWithinABatch(): void
    {
        $tool = new RedirectCreateTool($this->manager());
        $this->create([$this->redirect('/old')]);

        $this->assertError($tool->execute(['redirects' => [$this->redirect('/old/')]]), 'RedirectUpdate');
        $this->assertError($tool->execute(['redirects' => [$this->redirect('/new'), $this->redirect('/new')]]), 'already exists');
        // another host is another source
        $this->create([$this->redirect('/old', 't3://page?uid=24', ['source_host' => 'example.com'])]);
        self::assertSame(2, $this->redirectCount());
    }

    #[Test]
    public function rejectsSelfReferencesAndLoops(): void
    {
        $tool = new RedirectCreateTool($this->manager());
        $this->create([$this->redirect('/a', '/b')]);

        $this->assertError($tool->execute(['redirects' => [$this->redirect('/self', '/self')]]), 'loop');
        $this->assertError($tool->execute(['redirects' => [$this->redirect('/b', '/a')]]), 'loop');
        // a loop inside one batch
        $this->assertError($tool->execute(['redirects' => [$this->redirect('/x', '/y'), $this->redirect('/y', '/x')]]), 'loop');
        // a loop through a page target: the page /contact redirects to itself
        $this->assertError($tool->execute(['redirects' => [$this->redirect('/contact', 't3://page?uid=24')]]), 'loop');
        self::assertSame(1, $this->redirectCount());
    }

    #[Test]
    public function chainsAreAllowedWithAWarning(): void
    {
        $this->create([$this->redirect('/b', '/c')]);

        $result = $this->data((new RedirectCreateTool($this->manager()))->execute(['redirects' => [$this->redirect('/a', '/b')]]));

        self::assertCount(1, $result['warnings']);
        self::assertStringContainsString('2 hops', $result['warnings'][0]);
        self::assertSame(2, $this->redirectCount());
    }

    #[Test]
    public function testReportsTheChainBehindAMatch(): void
    {
        $this->create([$this->redirect('/a', '/b'), $this->redirect('/b', 'https://example.org/c')]);

        $result = $this->data((new RedirectTestTool($this->manager()))->execute(['url' => 'https://example.com/a']));

        self::assertCount(2, $result['chain']);
        self::assertSame('https://example.org/c', $result['chain'][1]['to']);
        self::assertFalse($result['loop']);
        self::assertFalse($this->data((new RedirectTestTool($this->manager()))->execute(['url' => 'https://example.com/none']))['matched']);
        $this->assertError((new RedirectTestTool($this->manager()))->execute(['url' => 'not a url']), 'absolute URL');
    }

    #[Test]
    public function updatesOnlyTheGivenFields(): void
    {
        $uid = $this->create([$this->redirect('/old', '/new', ['description' => 'keep me'])])[0]['uid'];

        $result = $this->data((new RedirectUpdateTool($this->manager()))->execute(['redirects' => [['uid' => $uid, 'target' => 't3://page?uid=25', 'target_statuscode' => 308, 'disabled' => true]]]));

        $updated = $result['updated'][0];
        self::assertSame('t3://page?uid=25', $updated['target']);
        self::assertSame(308, $updated['target_statuscode']);
        self::assertTrue($updated['disabled']);
        self::assertSame('/old', $updated['source_path']);
        self::assertSame('keep me', $updated['description']);
    }

    #[Test]
    public function updateValidatesAgainstTheOtherRedirects(): void
    {
        $this->create([$this->redirect('/a', '/b'), $this->redirect('/b', '/c')]);
        $rows = $this->data((new RedirectListTool($this->manager()))->execute([]))['items'];
        $tool = new RedirectUpdateTool($this->manager());

        // /b -> /a closes the loop
        $this->assertError($tool->execute(['redirects' => [['uid' => $rows[1]['uid'], 'target' => '/a']]]), 'loop');
        // moving /a to the source of /b is a duplicate
        $this->assertError($tool->execute(['redirects' => [['uid' => $rows[0]['uid'], 'source_path' => '/b']]]), 'already exists');
        $this->assertError($tool->execute(['redirects' => [['uid' => 9999, 'target' => '/a']]]), 'no redirect with uid 9999');
        self::assertSame('/c', $this->data((new RedirectListTool($this->manager()))->execute([]))['items'][1]['target']);
    }

    #[Test]
    public function aDisabledRedirectIsNotPartOfALoop(): void
    {
        $this->create([$this->redirect('/a', '/b', ['disabled' => true])]);

        $this->create([$this->redirect('/b', '/a')]);

        self::assertSame(2, $this->redirectCount());
    }

    #[Test]
    public function deletesSoftly(): void
    {
        $created = $this->create([$this->redirect('/a'), $this->redirect('/b')]);

        $result = $this->data((new RedirectDeleteTool($this->manager()))->execute(['uids' => [$created[0]['uid']]]));

        self::assertSame('/a', $result['deleted'][0]['source_path']);
        self::assertSame(1, $this->redirectCount());
        self::assertSame(1, $this->redirectCount(1));
        $this->assertError((new RedirectDeleteTool($this->manager()))->execute(['uids' => [$created[0]['uid']]]), 'no redirect with uid');
    }

    #[Test]
    public function listFiltersAndPaginates(): void
    {
        $this->create([
            $this->redirect('/blog/a', '/x', ['source_host' => 'a.example']),
            $this->redirect('/blog/b', 'https://example.org/y', ['target_statuscode' => 302]),
            $this->redirect('/shop', '/z', ['disabled' => true]),
        ]);
        $list = fn(array $params): array => json_decode((new RedirectListTool($this->manager()))->execute($params)->content[0]->text, true);

        self::assertSame(3, $list([])['total']);
        self::assertSame(2, $list(['path' => 'blog'])['total']);
        self::assertSame(1, $list(['host' => 'a.example'])['total']);
        self::assertSame(1, $list(['target' => 'example.org'])['total']);
        self::assertSame(1, $list(['statuscode' => 302])['total']);
        self::assertSame(1, $list(['disabled' => true])['total']);
        self::assertSame(2, $list(['disabled' => false])['total']);
        $page = $list(['limit' => 1, 'offset' => 1]);
        self::assertSame(3, $page['total']);
        self::assertCount(1, $page['items']);
        self::assertSame('/shop', $page['items'][0]['source_path']);
    }

    #[Test]
    public function qrCodesAndShortUrlsAreNotTouched(): void
    {
        if (!isset($GLOBALS['TCA']['sys_redirect']['columns']['redirect_type'])) {
            self::markTestSkipped('QR codes and short URLs exist since TYPO3 14.');
        }

        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('sys_redirect');
        $connection->insert('sys_redirect', ['pid' => 0, 'source_host' => 'qr.example', 'source_path' => '/q', 'target' => '/x', 'redirect_type' => 'qrcode']);

        $uid = (int)$connection->lastInsertId();

        self::assertSame(0, $this->data((new RedirectListTool($this->manager()))->execute([]))['total']);
        $this->assertError((new RedirectDeleteTool($this->manager()))->execute(['uids' => [$uid]]), 'QR codes');
    }

    #[Test]
    public function aNonAdminNeedsTablePermissions(): void
    {
        $this->setUpBackendUser(3);
        $this->assertError((new RedirectListTool($this->manager()))->execute([]), 'tables_select');
        $this->assertError((new RedirectCreateTool($this->manager()))->execute(['redirects' => [$this->redirect('/a')]]), 'tables_modify');
        $this->assertError((new RedirectTestTool($this->manager()))->execute(['url' => 'https://example.com/a']), 'tables_select');

        $this->setUpBackendUser(2);
        self::assertSame('/a', $this->create([$this->redirect('/a', '/b')])[0]['source_path']);
    }
}
