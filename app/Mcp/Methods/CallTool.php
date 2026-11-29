<?php

namespace App\Mcp\Methods;

use Generator;
use App\Support\McpTokenScope;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use Laravel\Mcp\Server\Methods\CallTool as BaseCallTool;

/**
 * The one seam every tool call passes through. laravel/mcp has no per-tool
 * middleware, so scope enforcement lives here: `#[IsReadOnly]` tools need
 * mcp:read and everything else needs mcp:write.
 */
class CallTool extends BaseCallTool
{
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        return $this->denyForScope($request, $context) ?? parent::handle($request, $context);
    }

    /**
     * Deny before the tool runs, as a normal tool error rather than an exception.
     */
    private function denyForScope(JsonRpcRequest $request, ServerContext $context): ?JsonRpcResponse
    {
        $name = $request->get('name');

        if (!is_string($name)) {
            return null;
        }

        $tool = $context->tools()->first(fn ($tool): bool => $tool->name() === $name);

        if ($tool === null) {
            return null;
        }

        $isReadOnly = (bool) ($tool->annotations()['readOnlyHint'] ?? false);

        if ($isReadOnly ? McpTokenScope::allowsRead() : McpTokenScope::allowsWrite()) {
            return null;
        }

        $scope = $isReadOnly ? McpTokenScope::READ : McpTokenScope::WRITE;

        return JsonRpcResponse::result($request->id, [
            'content' => [[
                'type' => 'text',
                'text' => "The \"{$name}\" tool needs the \"{$scope}\" scope, which this connection was not granted. "
                    . 'Reconnect and approve without "Only allow read access" to flag secrets.',
            ]],
            'isError' => true,
        ]);
    }
}
