<?php

namespace App\Mcp;

use Generator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Contracts\Method;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\ToolInvoker;
use Laravel\Mcp\Support\ValidationMessages;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/**
 * Calls a tool like the package does, but does not turn every exception into an answer: a tool that breaks
 * halfway must also undo what it changed, see AuditLog.
 */
final class CallTicketTool extends ToolInvoker implements Method
{
    /** @return Generator<JsonRpcResponse>|JsonRpcResponse */
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $name = $request->get('name');
        $tool = $context->tools()->first(fn (Tool $tool): bool => $tool->name() === $name)
            ?? throw new JsonRpcException('There is no such tool.', -32602, $request->id);

        return $this->invoke($tool, $request);
    }

    protected function callHandler(callable $handler, JsonRpcRequest $request): mixed
    {
        try {
            return $handler();
        } catch (ValidationException $e) {
            return Response::error(ValidationMessages::from($e));
        }
    }
}
