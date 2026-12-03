<?php

declare(strict_types=1);

namespace Mfd\McpRedirects\Redirect;

use Hn\McpServer\Exception\McpException;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Expression\CompositeExpression;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Redirects\Service\RedirectService;

/**
 * Reads and writes sys_redirect for the MCP tools.
 *
 * sys_redirect is not workspace-capable: every write is live. Writes always go through the
 * DataHandler as the logged-in backend user, so table permissions and the redirects extension's
 * own guards (source host, target) apply as in the backend.
 */
final readonly class RedirectManager
{
    private const TABLE = 'sys_redirect';

    public const STATUS_CODES = [301, 302, 303, 307, 308];

    private const BOOLEAN_FIELDS = ['is_regexp', 'keep_query_parameters', 'respect_query_parameters', 'force_https', 'protected', 'disabled'];

    public function __construct(
        private ConnectionPool $connectionPool,
        private RedirectService $redirectService,
        private Context $context,
    ) {}

    /**
     * @param array{host?: string, path?: string, target?: string, statuscode?: int, disabled?: bool, limit?: int, offset?: int} $filters
     * @return array{total: int, items: list<array<string, mixed>>}
     */
    public function list(array $filters): array
    {
        $this->assertCan('tables_select');
        $queryBuilder = $this->queryBuilder();
        $where = [$this->typeConstraint($queryBuilder)];
        foreach (['host' => 'source_host', 'path' => 'source_path', 'target' => 'target'] as $filter => $field) {
            if (($filters[$filter] ?? '') !== '') {
                $where[] = $queryBuilder->expr()->like($field, $queryBuilder->createNamedParameter('%' . $queryBuilder->escapeLikeWildcards((string)$filters[$filter]) . '%'));
            }
        }

        if (isset($filters['statuscode'])) {
            $where[] = $queryBuilder->expr()->eq('target_statuscode', $queryBuilder->createNamedParameter((int)$filters['statuscode'], Connection::PARAM_INT));
        }

        if (isset($filters['disabled'])) {
            $where[] = $queryBuilder->expr()->eq('disabled', $queryBuilder->createNamedParameter((int)(bool)$filters['disabled'], Connection::PARAM_INT));
        }

        $total = (int)(clone $queryBuilder)->count('uid')->from(self::TABLE)->where(...$where)->executeQuery()->fetchOne();
        $rows = $queryBuilder->select('*')->from(self::TABLE)->where(...$where)
            ->orderBy('source_host')->addOrderBy('source_path')->addOrderBy('uid')
            ->setMaxResults(max(1, min(200, $filters['limit'] ?? 50)))->setFirstResult(max(0, $filters['offset'] ?? 0))
            ->executeQuery()->fetchAllAssociative();

        return ['total' => $total, 'items' => array_map($this->present(...), $rows)];
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array{created: list<array<string, mixed>>, warnings: list<string>}
     */
    public function create(array $items): array
    {
        $this->assertCan('tables_modify');
        $this->requireItems($items);
        $candidates = [];
        foreach ($items as $index => $item) {
            $candidates[$index] = $this->normalize($item, null);
        }

        $warnings = $this->validate($candidates);
        $datamap = [self::TABLE => []];
        foreach ($candidates as $index => $candidate) {
            $datamap[self::TABLE]['NEW' . $index] = ['pid' => 0] + $candidate['fields'];
        }

        $ids = $this->write($datamap, []);

        return ['created' => array_map(fn(string $key): array => $this->present($this->row((int)$ids[$key])), array_keys($datamap[self::TABLE])), 'warnings' => $warnings];
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array{updated: list<array<string, mixed>>, warnings: list<string>}
     */
    public function update(array $items): array
    {
        $this->assertCan('tables_modify');
        $this->requireItems($items);
        $candidates = [];
        foreach ($items as $index => $item) {
            $uid = (int)($item['uid'] ?? 0);
            $existing = $this->row($uid, 'Item ' . $index);
            $candidates[$index] = $this->normalize($item, $existing);
        }

        $warnings = $this->validate($candidates);
        $datamap = [self::TABLE => []];
        foreach ($candidates as $candidate) {
            $datamap[self::TABLE][$candidate['uid']] = $candidate['fields'];
        }

        $this->write($datamap, []);

        return ['updated' => array_map(fn(int $uid): array => $this->present($this->row($uid)), array_keys($datamap[self::TABLE])), 'warnings' => $warnings];
    }

    /**
     * @param list<int> $uids
     * @return list<array<string, mixed>>
     */
    public function delete(array $uids): array
    {
        $this->assertCan('tables_modify');
        $uids = array_values(array_unique(array_map(intval(...), $uids)));
        $this->requireItems($uids);
        $deleted = [];
        foreach ($uids as $uid) {
            $deleted[] = $this->present($this->row($uid));
        }

        $cmdmap = [self::TABLE => array_fill_keys($uids, ['delete' => 1])];
        $this->write([], $cmdmap);

        return $deleted;
    }

    /**
     * What happens for a request to this URL: the matching redirect (the real matching, including
     * regular expressions, start/end time and query parameters) and the chain behind it.
     *
     * @return array<string, mixed>
     */
    public function test(string $url): array
    {
        $this->assertCan('tables_select');
        $parts = parse_url(trim($url));
        if ($parts === false || !isset($parts['host'])) {
            throw new \InvalidArgumentException('Provide an absolute URL with host, e.g. https://example.com/old-path.', 1790001002);
        }

        $GLOBALS['SIM_ACCESS_TIME'] ??= time();
        $host = strtolower($parts['host']);
        $path = $parts['path'] ?? '/';
        $first = true;
        $steps = [];
        $next = function (string $host, string $path) use (&$first, $parts, &$steps): ?array {
            $match = $this->redirectService->matchRedirect($host, $path, $first ? ($parts['query'] ?? '') : '');
            $first = false;
            if ($match === null) {
                return null;
            }

            $steps[] = $match;

            return ['uid' => (int)$match['uid']] + $this->nextAddress((string)$match['target']);
        };
        $chain = ChainResolver::follow($host, $path, $next);

        return [
            'url' => $url,
            'matched' => $steps !== [],
            'redirect' => $steps === [] ? null : $this->present($this->row((int)$steps[0]['uid'])),
            'chain' => array_map(static fn(array $step): array => ['uid' => (int)$step['uid'], 'from' => $step['source_host'] . $step['source_path'], 'to' => $step['target'], 'statusCode' => (int)$step['target_statuscode']], $steps),
            'loop' => $chain['loop'],
            'truncated' => $chain['truncated'],
        ];
    }

    /**
     * Turns tool input into the fields to write. On update only the given keys change.
     *
     * @param array<string, mixed> $item
     * @param array<string, mixed>|null $existing
     * @return array{uid: int, host: string, path: string, isRegexp: bool, target: string, disabled: bool, fields: array<string, mixed>, label: string}
     */
    private function normalize(array $item, ?array $existing): array
    {
        $label = $existing === null ? 'Item' : 'Redirect ' . $existing['uid'];
        $fields = [];
        foreach (['source_host', 'source_path', 'target'] as $required) {
            if ($existing === null && trim((string)($item[$required] ?? ($required === 'source_host' ? '*' : ''))) === '') {
                throw new \InvalidArgumentException($label . ': "' . $required . '" is required.', 1790001003);
            }
        }

        if (isset($item['source_host']) || $existing === null) {
            $fields['source_host'] = strtolower(trim((string)($item['source_host'] ?? '*')));
        }

        $isRegexp = (bool)($item['is_regexp'] ?? $existing['is_regexp'] ?? false);
        if (isset($item['source_path'])) {
            $path = trim((string)$item['source_path']);
            $fields['source_path'] = $isRegexp ? $path : Target::path($path);
        }

        if ($isRegexp && @preg_match((string)($fields['source_path'] ?? $existing['source_path'] ?? ''), '') === false) {
            throw new \InvalidArgumentException($label . ': "source_path" is not a valid regular expression (with delimiters, e.g. #^/old/(.*)$#).', 1790001004);
        }

        if (isset($item['target'])) {
            $this->assertTarget($label, trim((string)$item['target']));
            $fields['target'] = trim((string)$item['target']);
        }

        if (isset($item['target_statuscode'])) {
            if (!in_array((int)$item['target_statuscode'], self::STATUS_CODES, true)) {
                throw new \InvalidArgumentException($label . ': "target_statuscode" must be one of ' . implode(', ', self::STATUS_CODES) . '.', 1790001005);
            }

            $fields['target_statuscode'] = (int)$item['target_statuscode'];
        } elseif ($existing === null) {
            $fields['target_statuscode'] = 301;
        }

        foreach (self::BOOLEAN_FIELDS as $field) {
            if (isset($item[$field])) {
                $fields[$field] = (int)(bool)$item[$field];
            }
        }

        if (isset($item['description'])) {
            $fields['description'] = (string)$item['description'];
        }

        $merged = $fields + ($existing ?? []);

        return [
            'uid' => (int)($existing['uid'] ?? 0),
            'host' => (string)$merged['source_host'],
            'path' => (string)$merged['source_path'],
            'isRegexp' => $isRegexp,
            'target' => (string)$merged['target'],
            'disabled' => (bool)($merged['disabled'] ?? false),
            'fields' => $fields,
            'label' => $label,
        ];
    }

    private function assertTarget(string $label, string $target): void
    {
        try {
            $parsed = Target::parse($target);
        } catch (\InvalidArgumentException $invalidArgumentException) {
            throw new \InvalidArgumentException($label . ': ' . $invalidArgumentException->getMessage(), $invalidArgumentException->getCode(), $invalidArgumentException);
        }

        $table = ['page' => 'pages', 'file' => 'sys_file'][$parsed->type] ?? null;
        if ($table !== null) {
            $queryBuilder = $this->queryBuilder();
            $queryBuilder->getRestrictions()->removeAll();
            $queryBuilder->count('uid')->from($table)->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($parsed->uid, Connection::PARAM_INT)));
            if ($table === 'pages') {
                $queryBuilder->andWhere($queryBuilder->expr()->eq('deleted', 0));
            }

            if ((int)$queryBuilder->executeQuery()->fetchOne() === 0) {
                throw new \InvalidArgumentException($label . ': target ' . $target . ' does not exist (no ' . ($table === 'pages' ? 'page' : 'file') . ' with uid ' . $parsed->uid . ').', 1790001006);
            }
        }
    }

    /**
     * Rejects duplicate sources and loops. Chains are returned as warnings.
     *
     * @param array<int, array{uid: int, host: string, path: string, isRegexp: bool, target: string, disabled: bool, fields: array<string, mixed>, label: string}> $candidates
     * @return list<string>
     */
    private function validate(array $candidates): array
    {
        $overridden = array_filter(array_column($candidates, 'uid'));
        $edges = [];
        $sources = [];
        foreach ($this->queryRows() as $row) {
            if (in_array((int)$row['uid'], $overridden, true)) {
                continue;
            }

            $sources[ChainResolver::key((string)$row['source_host'], (string)$row['source_path']) . '|' . (int)$row['is_regexp']] = true;
            if (!$row['is_regexp'] && !$row['disabled']) {
                $edges[ChainResolver::key((string)$row['source_host'], (string)$row['source_path'])] = ['uid' => (int)$row['uid']] + $this->nextAddress((string)$row['target']);
            }
        }

        // the batch itself: duplicates inside it, and its redirects as edges (negative uid for new ones)
        $errors = [];
        foreach ($candidates as $index => $candidate) {
            $key = ChainResolver::key($candidate['host'], $candidate['path']);
            $sourceKey = $key . '|' . (int)$candidate['isRegexp'];
            if (isset($sources[$sourceKey])) {
                $errors[] = $candidate['label'] . ' (' . $candidate['host'] . $candidate['path'] . '): a redirect for this source already exists. Use RedirectUpdate to change it.';
            }

            $sources[$sourceKey] = true;
            if (!$candidate['isRegexp'] && !$candidate['disabled']) {
                $edges[$key] = ['uid' => $candidate['uid'] ?: -1 - $index] + $this->nextAddress($candidate['target']);
            }
        }

        $warnings = [];
        $next = (static fn(string $host, string $path): ?array => $edges[ChainResolver::key($host, $path)] ?? $edges[ChainResolver::key('*', $path)] ?? null);
        foreach ($candidates as $index => $candidate) {
            if ($candidate['isRegexp'] || $candidate['disabled']) {
                continue;
            }

            $result = ChainResolver::follow($candidate['host'], $candidate['path'], $next);
            $route = $candidate['host'] . $candidate['path'];
            if ($result['loop']) {
                $errors[] = $candidate['label'] . ' (' . $route . '): would form a redirect loop.';
            } elseif (count($result['hops']) > 1) {
                $warnings[] = $candidate['label'] . ' (' . $route . '): redirect chain of ' . count($result['hops']) . ' hops, consider pointing straight at the final target.';
            }
        }

        if ($errors !== []) {
            throw new \InvalidArgumentException("Nothing was written:\n- " . implode("\n- ", $errors), 1790001007);
        }

        return $warnings;
    }

    /**
     * Where a redirect with this target sends the visitor, as address for the next hop.
     * Page targets are resolved by their slug (ponytail: site base paths and languages are not
     * considered), files end the chain.
     *
     * @return array{host: ?string, path: ?string}
     */
    private function nextAddress(string $target): array
    {
        try {
            $parsed = Target::parse($target);
        } catch (\InvalidArgumentException) {
            return ['host' => null, 'path' => null];
        }

        if ($parsed->type === Target::PAGE) {
            $slug = $this->queryBuilder()->select('slug')->from('pages')->where('uid = ' . (int)$parsed->uid)->executeQuery()->fetchOne();

            return ['host' => null, 'path' => is_string($slug) ? $slug : null];
        }

        if ($parsed->type === Target::URL) {
            return ['host' => $parsed->host, 'path' => explode('?', (string)$parsed->path)[0]];
        }

        return ['host' => null, 'path' => null];
    }

    /**
     * @param array<string, mixed> $datamap
     * @param array<string, mixed> $cmdmap
     * @return array<string, int>
     */
    private function write(array $datamap, array $cmdmap): array
    {
        // The MCP server binds the user to a workspace, but sys_redirect has none: write to live
        $beUser = $this->backendUser();
        $previousWorkspace = $beUser->workspace;
        $previousAspect = $this->context->getAspect('workspace');
        if (!$beUser->setTemporaryWorkspace(0)) {
            throw new McpException('Your backend user is not allowed to edit live content (workspace permission "Live" is missing), which redirects need.', '', 403);
        }

        $this->context->setAspect('workspace', new WorkspaceAspect(0));
        $connection = $this->connectionPool->getConnectionForTable(self::TABLE);
        $connection->beginTransaction();
        try {
            $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
            $dataHandler->start($datamap, $cmdmap, $beUser);
            $dataHandler->process_datamap();
            $dataHandler->process_cmdmap();
            if ($dataHandler->errorLog !== []) {
                throw new McpException('TYPO3 refused the change, nothing was written: ' . implode(' | ', $dataHandler->errorLog), '', 403);
            }

            $connection->commit();
        } catch (\Throwable $throwable) {
            $connection->rollBack();
            throw $throwable;
        } finally {
            $beUser->setTemporaryWorkspace($previousWorkspace);
            $this->context->setAspect('workspace', $previousAspect);
        }

        return array_map(intval(...), $dataHandler->substNEWwithIDs);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $uid, string $label = 'Redirect'): array
    {
        $queryBuilder = $this->queryBuilder();
        $row = $queryBuilder->select('*')->from(self::TABLE)
            ->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)), $this->typeConstraint($queryBuilder))
            ->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new \InvalidArgumentException($label . ': no redirect with uid ' . $uid . ' (QR codes and short URLs are not handled here).', 1790001009);
        }

        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function queryRows(): array
    {
        $queryBuilder = $this->queryBuilder();

        return $queryBuilder->select('*')->from(self::TABLE)->where($this->typeConstraint($queryBuilder))->executeQuery()->fetchAllAssociative();
    }

    private function queryBuilder(): QueryBuilder
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));

        return $queryBuilder;
    }

    /**
     * Only "normal" redirects: since TYPO3 14 sys_redirect also holds QR codes and short URLs.
     */
    private function typeConstraint(QueryBuilder $queryBuilder): CompositeExpression|string
    {
        if (!isset($GLOBALS['TCA'][self::TABLE]['columns']['redirect_type'])) {
            return '1 = 1';
        }

        return $queryBuilder->expr()->or(
            $queryBuilder->expr()->eq('redirect_type', $queryBuilder->createNamedParameter('default')),
            $queryBuilder->expr()->isNull('redirect_type'),
            $queryBuilder->expr()->eq('redirect_type', $queryBuilder->createNamedParameter('')),
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        return [
            'uid' => (int)$row['uid'],
            'source_host' => $row['source_host'],
            'source_path' => $row['source_path'],
            'target' => $row['target'],
            'target_statuscode' => (int)$row['target_statuscode'],
            'is_regexp' => (bool)$row['is_regexp'],
            'keep_query_parameters' => (bool)$row['keep_query_parameters'],
            'respect_query_parameters' => (bool)$row['respect_query_parameters'],
            'force_https' => (bool)$row['force_https'],
            'protected' => (bool)$row['protected'],
            'disabled' => (bool)$row['disabled'],
            'description' => $row['description'] ?? '',
            'hitcount' => (int)$row['hitcount'],
            'last_hit' => (int)$row['lasthiton'] > 0 ? date('c', (int)$row['lasthiton']) : null,
            'integrity_status' => $row['integrity_status'] ?? '',
        ];
    }

    /**
     * @param list<mixed> $items
     */
    private function requireItems(array $items): void
    {
        if ($items === []) {
            throw new \InvalidArgumentException('Provide at least one item.', 1790001010);
        }
    }

    private function assertCan(string $permission): void
    {
        if (!$this->backendUser()->check($permission, self::TABLE)) {
            throw new McpException('Your backend user has no ' . $permission . ' permission for sys_redirect (table "Redirects").', '', 403);
        }
    }

    private function backendUser(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }
}
