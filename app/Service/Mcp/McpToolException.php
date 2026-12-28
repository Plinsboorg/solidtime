<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use Exception;

/**
 * An error that is reported to the agent as the result of a tool call (not as a protocol error),
 * so that the agent can read it and correct its call.
 */
class McpToolException extends Exception {}
