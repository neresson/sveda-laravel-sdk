<?php

namespace Sveda\LaravelClient\Tests\Feature;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Methods\Discover;
use Sveda\LaravelClient\Contracts\HostTool;
use Sveda\LaravelClient\Facades\SvedaClient;
use Sveda\LaravelClient\Tests\Fixtures\EchoHostTool;
use Sveda\LaravelClient\Tests\TestCase;

final class HostMcpServerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        SvedaClient::host()->resolveToolsUsing(fn () => [new EchoHostTool]);
    }

    public function test_unauthenticated_mcp_request_is_rejected(): void
    {
        $this->mcpJson(null, 'tools/list')->assertUnauthorized();
    }

    public function test_initialize_reports_configured_name_and_instructions(): void
    {
        config()->set('sveda-client.mcp.server_name', 'Playground Feed');
        config()->set('sveda-client.mcp.instructions', 'Feed tools for the current user.');

        $user = $this->createUser();
        $token = $user->createToken('sveda-mcp', ['sveda:mcp'], now()->addHour())->plainTextToken;

        $response = $this->mcpJson($token, 'initialize', [
            'protocolVersion' => '2025-11-25',
            'capabilities' => [],
            'clientInfo' => ['name' => 'sveda-test', 'version' => '0.1.0'],
        ]);

        $response->assertOk();
        $this->assertSame('Playground Feed', $response->json('result.serverInfo.name'));
        $this->assertSame('Feed tools for the current user.', $response->json('result.instructions'));
    }

    public function test_authenticated_user_can_list_and_call_tools(): void
    {
        $user = $this->createUser();
        $token = $user->createToken('sveda-mcp', ['sveda:mcp'], now()->addHour())->plainTextToken;

        $list = $this->mcpJson($token, 'tools/list', ['per_page' => 250]);
        $list->assertOk();

        $names = collect($list->json('result.tools'))->pluck('name')->all();
        $this->assertContains('echo_message', $names);

        $tool = collect($list->json('result.tools'))->firstWhere('name', 'echo_message');
        $this->assertSame('demo', $tool['_meta']['domain'] ?? null);
        $this->assertSame('read', $tool['_meta']['mode'] ?? null);
        $this->assertArrayNotHasKey('confirmation', $tool['_meta']);

        $call = $this->mcpJson($token, 'tools/call', [
            'name' => 'echo_message',
            'arguments' => ['message' => 'hello'],
        ], 2);
        $call->assertOk();
        $this->assertFalse((bool) $call->json('result.isError'));

        $text = (string) data_get($call->json('result.content'), '0.text');
        $decoded = json_decode($text, true);
        $this->assertSame('hello', $decoded['data']['message'] ?? null);
    }

    public function test_confirmation_meta_is_published_when_required(): void
    {
        SvedaClient::host()->resolveToolsUsing(fn () => [
            new EchoHostTool,
            new class implements HostTool
            {
                public function name(): string
                {
                    return 'delete_post';
                }

                public function description(): string
                {
                    return 'Delete a post.';
                }

                public function schema(JsonSchema $schema): array
                {
                    return [
                        'post_id' => $schema->integer()->required(),
                    ];
                }

                public function mode(): string
                {
                    return self::MODE_DELETE;
                }

                public function domain(): string
                {
                    return 'posts';
                }

                public function confirmation(): string
                {
                    return 'required';
                }

                public function handle(array $arguments): mixed
                {
                    return ['success' => true];
                }
            },
        ]);

        $user = $this->createUser();
        $token = $user->createToken('sveda-mcp', ['sveda:mcp'], now()->addHour())->plainTextToken;
        $tools = collect($this->mcpJson($token, 'tools/list')->assertOk()->json('result.tools'))->keyBy('name');

        $this->assertArrayNotHasKey('confirmation', $tools['echo_message']['_meta']);
        $this->assertSame('required', $tools['delete_post']['_meta']['confirmation'] ?? null);
        $this->assertSame('delete', $tools['delete_post']['_meta']['mode'] ?? null);
    }

    public function test_modern_clients_discover_and_use_tools_without_a_session(): void
    {
        if (! class_exists(Discover::class)) {
            $this->markTestSkipped('Discovery requires laravel/mcp 1.x.');
        }

        $user = $this->createUser();
        $token = $user->createToken('sveda-mcp', ['sveda:mcp'], now()->addHour())->plainTextToken;
        $meta = [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => (object) [],
        ];
        $this->withHeader('MCP-Protocol-Version', '2026-07-28');
        $this->withHeader('Mcp-Method', 'server/discover');
        $discovery = $this->mcpJson($token, 'server/discover', ['_meta' => $meta])->assertOk();
        $this->assertContains('2026-07-28', $discovery->json('result.supportedVersions'));
        $this->withHeader('Mcp-Method', 'tools/call');
        $this->withHeader('Mcp-Name', 'echo_message');
        $call = $this->mcpJson($token, 'tools/call', [
            '_meta' => $meta,
            'name' => 'echo_message',
            'arguments' => ['message' => 'stateless'],
        ])->assertOk();
        $this->assertSame('stateless', json_decode($call->json('result.content.0.text'), true)['data']['message']);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    protected function mcpJson(?string $token, string $method, array $params = [], int $id = 1)
    {
        $headers = [
            'Accept' => 'application/json, text/event-stream',
        ];

        if (is_string($token) && $token !== '') {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        return $this->postJson('/mcp/sveda', [
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => $params,
        ], $headers);
    }
}
