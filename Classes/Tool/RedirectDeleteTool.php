<?php

declare(strict_types=1);

namespace Mfd\McpRedirects\Tool;

use Mcp\Types\CallToolResult;

final class RedirectDeleteTool extends AbstractRedirectTool
{
    public function getSchema(): array
    {
        return [
            'description' => 'Delete one or more redirects by uid. This is a soft delete: they can be restored in the TYPO3 recycler.' . self::LIVE,
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'uids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Uids of the redirects (from RedirectList).'],
                ],
                'required' => ['uids'],
            ],
            'annotations' => ['readOnlyHint' => false, 'idempotentHint' => true, 'destructiveHint' => true],
        ];
    }

    protected function doExecute(array $params): CallToolResult
    {
        return $this->json(['deleted' => $this->redirects->delete(array_values((array)($params['uids'] ?? [])))]);
    }
}
