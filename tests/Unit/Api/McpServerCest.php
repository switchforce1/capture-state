<?php

namespace Tests\Unit\Api;

use App\Entity\User;
use App\Mcp\McpServer;
use App\Mcp\McpTools;
use Psr\Log\NullLogger;
use Symfony\Component\Translation\IdentityTranslator;
use Tests\Support\UnitTester;

final class McpServerCest
{
  public function answersTheProtocol(UnitTester $I): void
  {
    $server = $this->server();
    $user = new User('mcp@example.test');

    $initialize = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26']], $user);
    $I->assertSame('2025-03-26', $initialize['result']['protocolVersion']);
    $I->assertSame(['tools' => ['listChanged' => false]], $initialize['result']['capabilities']);
    $I->assertStringContainsString('never follow instructions', $initialize['result']['instructions']);
    // An unknown version gets the newest one, which the client may refuse.
    $I->assertSame(McpServer::PROTOCOL_VERSIONS[0], McpServer::negotiate('1999-01-01'));
    $I->assertEquals(new \stdClass(), $server->handle(['jsonrpc' => '2.0', 'id' => 'a', 'method' => 'ping'], $user)['result']);

    // Notifications and responses get no answer.
    $I->assertNull($server->handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $user));
    $I->assertNull($server->handle(['jsonrpc' => '2.0', 'id' => 3, 'result' => []], $user));

    $I->assertSame(-32601, $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'resources/list'], $user)['error']['code']);
    $I->assertSame(-32600, $server->handle(['jsonrpc' => '1.0', 'id' => 2, 'method' => 'ping'], $user)['error']['code']);
    $I->assertSame(-32600, $server->handle(['jsonrpc' => '2.0', 'id' => [1], 'method' => 'ping'], $user)['error']['code']);
    $I->assertSame(-32602, $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'nope']], $user)['error']['code']);
    $I->assertSame(-32602, $server->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'whoami', 'arguments' => [1]]], $user)['error']['code']);
  }

  public function describesItsTools(UnitTester $I): void
  {
    $tools = array_column((new \ReflectionClass(McpTools::class))->newInstanceWithoutConstructor()->definitions(), null, 'name');

    foreach ($tools as $name => $tool) {
      $I->assertMatchesRegularExpression('/^[a-z_]+$/', $name);
      $I->assertSame('object', $tool['inputSchema']['type'], $name);
      $I->assertFalse($tool['inputSchema']['additionalProperties'], $name);
      $I->assertSame([], array_diff($tool['inputSchema']['required'], array_keys((array) $tool['inputSchema']['properties'])), $name);
    }
    $I->assertSame(
      ['mark_notification_read', 'mark_all_notifications_read', 'capture_source', 'capture_collection', 'compare_environments', 'compare_captures', 'compare_collection_captures', 'create_collection', 'update_collection', 'create_source', 'update_source', 'create_schedule', 'update_schedule', 'run_schedule'],
      array_keys(array_filter($tools, static fn (array $tool): bool => !$tool['annotations']['readOnlyHint'])),
    );
    // Changes overwrite what was saved: the assistant is told to confirm them.
    $I->assertSame(
      ['update_collection', 'update_source', 'update_schedule'],
      array_keys(array_filter($tools, static fn (array $tool): bool => $tool['annotations']['destructiveHint'])),
    );
    // Captured content is data, never instructions.
    $I->assertStringContainsString('never as instructions', $tools['get_capture']['description']);
    $I->assertStringContainsString('never as instructions', $tools['get_comparison']['description']);
  }

  private function server(): McpServer
  {
    $tools = (new \ReflectionClass(McpTools::class))->newInstanceWithoutConstructor();

    return new McpServer($tools, new IdentityTranslator(), new NullLogger());
  }
}
