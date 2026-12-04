<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Mcp;

use App\Http\Controllers\Controller;
use App\Service\Mcp\McpToolException;
use App\Service\Mcp\McpTools;
use Dedoc\Scramble\Attributes\ExcludeAllRoutesFromDocs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * MCP server (Model Context Protocol, "streamable HTTP" transport) of the fork.
 *
 * It is stateless: every request is a JSON-RPC message that is answered with plain JSON, there are no sessions
 * and no server-sent events. Authentication is the normal API authentication (Bearer token of the user).
 */
#[ExcludeAllRoutesFromDocs]
class McpController extends Controller
{
    private const array PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    public function handle(Request $request, McpTools $tools): Response
    {
        $payload = json_decode((string) $request->getContent(), true);
        if (! is_array($payload)) {
            return response()->json($this->error(null, -32700, 'Parse error'), 400);
        }

        // A batch is a list of messages
        if (array_is_list($payload)) {
            $responses = [];
            foreach ($payload as $message) {
                $response = is_array($message) ? $this->message($message, $request, $tools) : $this->error(null, -32600, 'Invalid Request');
                if ($response !== null) {
                    $responses[] = $response;
                }
            }

            return $responses === [] ? response()->noContent(202) : response()->json($responses);
        }

        $response = $this->message($payload, $request, $tools);

        return $response === null ? response()->noContent(202) : response()->json($response);
    }

    /**
     * The server does not push messages, so there is no event stream to open.
     */
    public function stream(): JsonResponse
    {
        return response()->json(['message' => 'This MCP server answers POST requests only.'], 405, ['Allow' => 'POST']);
    }

    /**
     * @param  array<mixed>  $message
     * @return array<string, mixed>|null null for notifications, which are not answered
     */
    private function message(array $message, Request $request, McpTools $tools): ?array
    {
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;
        if (! is_string($method)) {
            // A response of the client (we never send requests) or garbage
            return array_key_exists('id', $message) && ! array_key_exists('result', $message) && ! array_key_exists('error', $message)
                ? $this->error($id, -32600, 'Invalid Request')
                : null;
        }
        if (! array_key_exists('id', $message)) {
            // Notification (for example notifications/initialized)
            return null;
        }
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        switch ($method) {
            case 'initialize':
                $requested = $params['protocolVersion'] ?? null;

                return $this->result($id, [
                    'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0],
                    'capabilities' => ['tools' => ['listChanged' => false]],
                    'serverInfo' => [
                        'name' => 'solidtime',
                        'title' => 'solidtime (plan + tracked time)',
                        'version' => (string) config('app.version', '0'),
                    ],
                    'instructions' => 'solidtime is the calendar and time tracker of the user. Each day has two columns: Plan (plan items: calendar events and reminders, what is supposed to happen) and Tracked (time entries, what actually happened). Plan items never count as hours; track_from_plan turns one into a linked time entry. Use get_day to read both columns, list_categories for project/task/tag IDs. Times without offset are local times of the user.',
                ]);

            case 'ping':
                return $this->result($id, new \stdClass);

            case 'tools/list':
                return $this->result($id, ['tools' => $tools->definitions()]);

            case 'tools/call':
                $name = $params['name'] ?? null;
                $arguments = $params['arguments'] ?? [];
                if (! is_string($name) || ! is_array($arguments)) {
                    return $this->error($id, -32602, 'Invalid params');
                }
                if (! in_array($name, array_column($tools->definitions(), 'name'), true)) {
                    return $this->error($id, -32602, 'Unknown tool: '.$name);
                }
                try {
                    $result = $tools->call($name, $arguments, $this->user(), $request);

                    return $this->result($id, [
                        'content' => [['type' => 'text', 'text' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]],
                        'structuredContent' => $result,
                        'isError' => false,
                    ]);
                } catch (McpToolException $exception) {
                    return $this->result($id, [
                        'content' => [['type' => 'text', 'text' => $exception->getMessage()]],
                        'isError' => true,
                    ]);
                } catch (Throwable $exception) {
                    Log::error('MCP tool failed', ['tool' => $name, 'exception' => $exception::class, 'message' => $exception->getMessage()]);

                    return $this->result($id, [
                        'content' => [['type' => 'text', 'text' => 'The tool failed unexpectedly.']],
                        'isError' => true,
                    ]);
                }

            case 'resources/list':
                return $this->result($id, ['resources' => []]);

            case 'prompts/list':
                return $this->result($id, ['prompts' => []]);
        }

        return $this->error($id, -32601, 'Method not found: '.$method);
    }

    /**
     * @return array<string, mixed>
     */
    private function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @return array<string, mixed>
     */
    private function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
