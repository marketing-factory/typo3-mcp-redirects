<?php

declare(strict_types=1);

namespace Mfd\McpRedirects\Tool;

use Mcp\Types\CallToolResult;

final class RedirectCreateTool extends AbstractRedirectTool
{
    public function getSchema(): array
    {
        return [
            'description' => 'Create one or more redirects. All items are validated first: if any is invalid (unknown target page, duplicate source, loop) nothing is written and every problem is reported. Redirect chains are allowed and reported as warnings.' . self::LIVE,
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'redirects' => [
                        'type' => 'array',
                        'items' => ['type' => 'object', 'properties' => $this->redirectProperties(), 'required' => ['source_path', 'target']],
                        'description' => 'The redirects to create.',
                    ],
                ],
                'required' => ['redirects'],
            ],
            'annotations' => ['readOnlyHint' => false, 'idempotentHint' => false, 'destructiveHint' => false],
        ];
    }

    protected function doExecute(array $params): CallToolResult
    {
        return $this->json($this->redirects->create(array_values((array)($params['redirects'] ?? []))));
    }
}
