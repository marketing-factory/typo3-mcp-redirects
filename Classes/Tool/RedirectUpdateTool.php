<?php

declare(strict_types=1);

namespace Mfd\McpRedirects\Tool;

use Mcp\Types\CallToolResult;

final class RedirectUpdateTool extends AbstractRedirectTool
{
    public function getSchema(): array
    {
        return [
            'description' => 'Change one or more redirects, identified by uid (from RedirectList). Only the given properties change. All items are validated first: if any is invalid nothing is written.' . self::LIVE,
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'redirects' => [
                        'type' => 'array',
                        'items' => ['type' => 'object', 'properties' => ['uid' => ['type' => 'integer', 'description' => 'Uid of the redirect.']] + $this->redirectProperties(), 'required' => ['uid']],
                        'description' => 'The changes.',
                    ],
                ],
                'required' => ['redirects'],
            ],
            'annotations' => ['readOnlyHint' => false, 'idempotentHint' => true, 'destructiveHint' => false],
        ];
    }

    protected function doExecute(array $params): CallToolResult
    {
        return $this->json($this->redirects->update(array_values((array)($params['redirects'] ?? []))));
    }
}
