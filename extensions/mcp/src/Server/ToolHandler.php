<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mcp\Server;

use Flarum\Mcp\Capability\McpContext;
use Flarum\Mcp\Capability\Tool;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\ClientGateway;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Server\Handler\ToolHandlerInterface;

/**
 * @internal
 */
class ToolHandler implements ToolHandlerInterface
{
    public function __construct(
        protected Tool $tool,
        protected McpContext $context,
        protected Invoker $invoker,
    ) {
    }

    public function execute(array $arguments, ClientGateway $gateway): mixed
    {
        // SDK validation preserves JSON objects; Flarum handlers receive nested arrays.
        $arguments = array_map($this->normalizeArgument(...), $arguments);

        $result = $this->invoker->run(
            fn (): mixed => $this->tool->handle($arguments, $this->context),
            fn (string $message): ToolCallException => new ToolCallException($message),
        );

        // The SDK extracts and validates structured content for the negotiated
        // revision, including composed schemas and modern array/scalar results.
        if ($this->tool->outputSchema() !== null) {
            return $result;
        }

        return new CallToolResult([new TextContent(is_string($result) ? $result : Json::encode($result))]);
    }

    protected function normalizeArgument(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }

        return is_array($value) ? array_map($this->normalizeArgument(...), $value) : $value;
    }
}
