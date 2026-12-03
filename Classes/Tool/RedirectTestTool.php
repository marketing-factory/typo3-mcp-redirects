<?php

declare(strict_types=1);

namespace Mfd\McpRedirects\Tool;

use Mcp\Types\CallToolResult;

final class RedirectTestTool extends AbstractRedirectTool
{
    public function getSchema(): array
    {
        return [
            'description' => 'Check what a request to a URL does: which redirect matches (regular expressions, query parameters and start/end time included), and the chain of further redirects behind it (up to 10 hops), with loop detection. Changes nothing.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'url' => ['type' => 'string', 'description' => 'Absolute URL, e.g. "https://www.example.com/old-page?x=1".'],
                ],
                'required' => ['url'],
            ],
            'annotations' => ['readOnlyHint' => true, 'idempotentHint' => true],
        ];
    }

    protected function doExecute(array $params): CallToolResult
    {
        return $this->json($this->redirects->test((string)($params['url'] ?? '')));
    }
}
