<?php

declare(strict_types=1);

namespace Pam\Laravel\Tests;

use Pam\Laravel\Services\McpServer;
use stdClass;

final class McpServerTest extends TestCase
{
    public function test_tools_list_publishes_object_schemas(): void
    {
        $response = $this->app->make(McpServer::class)->handle('{"jsonrpc":"2.0","id":1,"method":"tools/list"}');

        self::assertIsString($response);
        self::assertStringNotContainsString('"properties":[]', $response);
        self::assertStringContainsString('"properties":{}', $response);

        $decoded = json_decode($response, false, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $decoded);
        $tools = $decoded->result->tools;
        self::assertIsArray($tools);
        self::assertNotEmpty($tools);
        foreach ($tools as $tool) {
            self::assertIsString($tool->name);
            self::assertSame('object', $tool->inputSchema->type, $tool->name);
            self::assertInstanceOf(stdClass::class, $tool->inputSchema->properties, $tool->name);
            foreach ($tool->inputSchema->required ?? [] as $required) {
                self::assertObjectHasProperty($required, $tool->inputSchema->properties, $tool->name);
            }
        }
    }

    public function test_notifications_get_no_response_and_unknown_methods_error(): void
    {
        $server = $this->app->make(McpServer::class);

        self::assertNull($server->handle('{"jsonrpc":"2.0","method":"notifications/initialized"}'));
        $error = json_decode((string) $server->handle('{"jsonrpc":"2.0","id":2,"method":"nope"}'), true);
        self::assertIsArray($error);
        self::assertSame(-32603, $error['error']['code'] ?? null);
    }
}
