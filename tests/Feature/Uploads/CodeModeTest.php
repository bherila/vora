<?php

namespace Tests\Feature\Uploads;

use App\Models\Media;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class CodeModeTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $other;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        if (! is_file(base_path('bootstrap/mcp/runner.cjs'))) {
            $this->markTestSkipped('Run pnpm run build:mcp first. The SQLite CI job builds the runtime.');
        }
        config(['instance.modules.events' => true, 'instance.modules.library' => true]);
        Notification::fake();
        Queue::fake();
        Storage::fake('photos');
        $this->other = User::factory()->admin()->create(['id' => 100]);
        $this->owner = User::factory()->approved()->create();
        $this->token = $this->connect($this->owner);
    }

    private function connect(User $user, bool $admin = false): string
    {
        $html = $this->actingAs($user)->post('/uploads/agent/connect', $admin ? ['admin_photos' => '1'] : [])->assertOk()->getContent();
        $this->assertSame(1, preg_match('/id="agent-token"[^>]+value="([^"]+)"/', $html, $matches));

        return $matches[1];
    }

    private function requestCode(string $code, string $name = 'execute'): TestResponse
    {
        return $this->postJson('/api/mcp/code', ['jsonrpc' => '2.0', 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => ['code' => $code]], 'id' => 1],
            ['Authorization' => 'Bearer '.$this->token]);
    }

    private function program(string $code, string $name = 'execute'): mixed
    {
        $reply = $this->requestCode($code, $name)->assertOk();
        $this->assertFalse($reply->json('result.isError') ?? false, $reply->getContent());

        return json_decode($reply->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR)['result'];
    }

    private function tool(string $name, array $args = []): array
    {
        return $this->program('() => vora.call("'.$name.'",'.json_encode($args).')');
    }

    public function test_only_two_tools_and_the_bearer_owns_all_nested_reads(): void
    {
        $tools = $this->postJson('/api/mcp/code', ['jsonrpc' => '2.0', 'method' => 'tools/list', 'id' => 1],
            ['Authorization' => 'Bearer '.$this->token])->assertOk()->json('result.tools');
        $this->assertSame(['search', 'execute'], array_column($tools, 'name'));
        $this->assertContains('list_uploads', $this->program('() => Object.keys(operations)', 'search'));
        $mine = Media::factory()->for($this->owner)->approved()->create();
        Media::factory()->for($this->other)->approved()->create();
        $this->actingAs($this->other);
        $this->assertSame([$mine->ulid], $this->program('async () => (await vora.call("list_uploads")).files.map(f => f.ulid)'));
        $this->assertSame(['undefined', 'undefined', 'undefined'], $this->program('() => [typeof fetch,typeof process,typeof require]'));
    }

    public function test_runtime_limits_and_generic_failures(): void
    {
        foreach (['() => {while(true){}}', '() => "x".repeat(70000)', '() => vora.call("unknown")',
            '() => {throw Error("private-marker")}', '() => Array.from({length:13},()=>vora.call("list_uploads"))'] as $code) {
            $this->requestCode($code)->assertOk()->assertJsonPath('result.isError', true)->assertDontSee('private-marker');
        }
        $this->requestCode('() => vora.call("list_uploads")', 'search')->assertJsonPath('result.isError', true);
    }
}
