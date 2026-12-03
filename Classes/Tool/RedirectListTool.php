<?php

declare(strict_types=1);

namespace Mfd\McpRedirects\Tool;

use Mcp\Types\CallToolResult;

final class RedirectListTool extends AbstractRedirectTool
{
    public function getSchema(): array
    {
        return [
            'description' => 'List redirects (sys_redirect), sorted by host and path, with hit count and last hit. Filters are combined with AND; host, path and target match as substrings. Returns total and the requested page.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'host' => ['type' => 'string', 'description' => 'Part of the source host.'],
                    'path' => ['type' => 'string', 'description' => 'Part of the source path.'],
                    'target' => ['type' => 'string', 'description' => 'Part of the target.'],
                    'statuscode' => ['type' => 'integer', 'description' => 'Exact HTTP status code.'],
                    'disabled' => ['type' => 'boolean', 'description' => 'Only disabled (true) or only enabled (false) redirects. Default: both.'],
                    'limit' => ['type' => 'integer', 'description' => 'Page size, default 50, max 200.'],
                    'offset' => ['type' => 'integer', 'description' => 'Skip this many redirects.'],
                ],
            ],
            'annotations' => ['readOnlyHint' => true, 'idempotentHint' => true],
        ];
    }

    protected function doExecute(array $params): CallToolResult
    {
        return $this->json($this->redirects->list($params));
    }
}
