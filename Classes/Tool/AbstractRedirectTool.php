<?php

declare(strict_types=1);

namespace Mfd\McpRedirects\Tool;

use Hn\McpServer\MCP\Tool\AbstractTool;
use Mcp\Types\CallToolResult;
use Mcp\Types\TextContent;
use Mfd\McpRedirects\Redirect\RedirectManager;

/**
 * Base class of the redirect tools. sys_redirect is not workspace-capable, so writes are live
 * (through the DataHandler, as the current backend user).
 */
abstract class AbstractRedirectTool extends AbstractTool
{
    protected const LIVE = ' Redirects are not workspace-capable: this change is live immediately.';

    public function __construct(protected readonly RedirectManager $redirects) {}

    /**
     * @param array<string, mixed> $data
     */
    protected function json(array $data): CallToolResult
    {
        return new CallToolResult([new TextContent(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))]);
    }

    /**
     * Redirect properties accepted by create and update.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function redirectProperties(): array
    {
        return [
            'source_host' => ['type' => 'string', 'description' => 'Host the redirect applies to, e.g. "www.example.com". "*" (default) means every host.'],
            'source_path' => ['type' => 'string', 'description' => 'Path to redirect from, e.g. "/old-page". A leading slash is added. With is_regexp a regular expression with delimiters, e.g. "#^/blog/(.*)$#". With respect_query_parameters the path may include the query, e.g. "/p?id=3".'],
            'target' => ['type' => 'string', 'description' => 'Where to redirect to: "t3://page?uid=24" (optionally "#c453" for a content element), "t3://file?uid=5", an absolute http(s) URL, or a path starting with "/". Page and file uids must exist.'],
            'target_statuscode' => ['type' => 'integer', 'enum' => RedirectManager::STATUS_CODES, 'description' => 'HTTP status code, default 301 (permanent). 302/303/307 are temporary, 308 permanent.'],
            'is_regexp' => ['type' => 'boolean', 'description' => 'source_path is a regular expression.'],
            'keep_query_parameters' => ['type' => 'boolean', 'description' => 'Append the query string of the request to the target.'],
            'respect_query_parameters' => ['type' => 'boolean', 'description' => 'The query string of the request must match source_path too.'],
            'force_https' => ['type' => 'boolean', 'description' => 'Redirect to https.'],
            'protected' => ['type' => 'boolean', 'description' => 'Protect from automatic cleanup.'],
            'disabled' => ['type' => 'boolean', 'description' => 'Keep the redirect but switch it off.'],
            'description' => ['type' => 'string', 'description' => 'Internal note.'],
        ];
    }
}
