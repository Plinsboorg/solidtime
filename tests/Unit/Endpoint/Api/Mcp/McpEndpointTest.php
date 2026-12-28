<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\Mcp;

use App\Enums\Role;
use App\Http\Controllers\Api\Mcp\McpController;
use App\Models\PlanItem;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Service\Mcp\McpTools;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Unit\Endpoint\Api\V1\ApiEndpointTestAbstract;

#[CoversClass(McpController::class)]
#[CoversClass(McpTools::class)]
class McpEndpointTest extends ApiEndpointTestAbstract
{
    /**
     * @param  array<string, mixed>  $arguments
     */
    private function tool(string $name, array $arguments = []): TestResponse
    {
        return $this->postJson(route('api.mcp.handle'), [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $arguments],
        ]);
    }

    public function test_endpoint_needs_authentication(): void
    {
        $this->postJson(route('api.mcp.handle'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertUnauthorized();
    }

    public function test_initialize_ping_and_notifications(): void
    {
        $data = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);

        $this->postJson(route('api.mcp.handle'), [
            'jsonrpc' => '2.0', 'id' => 'a', 'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-03-26', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1']],
        ])->assertStatus(200)
            ->assertJsonPath('id', 'a')
            ->assertJsonPath('result.protocolVersion', '2025-03-26')
            ->assertJsonPath('result.serverInfo.name', 'solidtime')
            ->assertJsonPath('result.capabilities.tools.listChanged', false);
        $this->postJson(route('api.mcp.handle'), ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])->assertStatus(202);
        $this->postJson(route('api.mcp.handle'), ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping'])->assertStatus(200)->assertJsonPath('result', []);
        $this->postJson(route('api.mcp.handle'), ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'does/not-exist'])->assertStatus(200)->assertJsonPath('error.code', -32601);
        $this->call('POST', route('api.mcp.handle'), [], [], [], ['CONTENT_TYPE' => 'application/json'], '{broken')->assertStatus(400)->assertJsonPath('error.code', -32700);
        $this->getJson(route('api.mcp.stream'))->assertStatus(405);
    }

    public function test_tools_list_describes_all_tools_with_schemas(): void
    {
        $data = $this->createUserWithRole(Role::Employee);
        Passport::actingAs($data->user);

        $response = $this->postJson(route('api.mcp.handle'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);

        $response->assertStatus(200);
        $tools = collect($response->json('result.tools'));
        foreach (['get_day', 'list_categories', 'plan_create', 'plan_update', 'plan_delete', 'plan_restore', 'plan_history', 'track_from_plan', 'plan_link', 'plan_unlink', 'time_entry_create', 'time_entry_update', 'time_entry_delete'] as $name) {
            $tool = $tools->firstWhere('name', $name);
            $this->assertNotNull($tool, $name);
            $this->assertSame('object', $tool['inputSchema']['type']);
            $this->assertNotEmpty($tool['description']);
        }
    }

    public function test_agent_can_plan_track_move_and_read_a_day_in_the_timezone_of_the_user(): void
    {
        $data = $this->createUserWithRole(Role::Employee);
        $data->user->timezone = 'Europe/Warsaw';
        $data->user->save();
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create(['name' => 'Website']);
        Carbon::setTestNow(Carbon::parse('2026-01-05 07:00:00', 'UTC'));
        Passport::actingAs($data->user);

        // Local time of the user (UTC+1 in January)
        $created = $this->tool('plan_create', [
            'title' => 'Design review',
            'start' => '2026-01-05T10:00',
            'end' => '2026-01-05T11:00',
            'project_id' => $project->getKey(),
        ]);
        $created->assertStatus(200)->assertJsonPath('result.isError', false);
        $planItemId = $created->json('result.structuredContent.plan_item.id');
        $created->assertJsonPath('result.structuredContent.plan_item.start', '2026-01-05T09:00:00Z');
        $created->assertJsonPath('result.structuredContent.plan_item.start_local', '2026-01-05T10:00:00+01:00');

        // It happened in the evening instead
        $tracked = $this->tool('track_from_plan', ['id' => $planItemId, 'start' => '2026-01-05T18:00']);
        $tracked->assertJsonPath('result.isError', false);
        $tracked->assertJsonPath('result.structuredContent.time_entry.start', '2026-01-05T17:00:00Z');
        $tracked->assertJsonPath('result.structuredContent.time_entry.end', '2026-01-05T18:00:00Z');
        $tracked->assertJsonPath('result.structuredContent.time_entry.project_id', $project->getKey());
        $timeEntryId = $tracked->json('result.structuredContent.time_entry.id');

        $moved = $this->tool('plan_update', ['id' => $planItemId, 'start' => '2026-01-05T11:00', 'end' => '2026-01-05T12:00']);
        $moved->assertJsonPath('result.structuredContent.plan_item.start', '2026-01-05T10:00:00Z');

        $this->tool('time_entry_update', ['id' => $timeEntryId, 'description' => 'Design review (done)'])
            ->assertJsonPath('result.structuredContent.time_entry.description', 'Design review (done)');

        $day = $this->tool('get_day', ['date' => '2026-01-05']);
        $day->assertJsonPath('result.isError', false);
        $day->assertJsonPath('result.structuredContent.timezone', 'Europe/Warsaw');
        $day->assertJsonCount(1, 'result.structuredContent.plan_items');
        $day->assertJsonCount(1, 'result.structuredContent.time_entries');
        $day->assertJsonPath('result.structuredContent.plan_items.0.time_entry_ids', [$timeEntryId]);
        $day->assertJsonPath('result.structuredContent.time_entries.0.plan_item_id', $planItemId);
        $day->assertJsonPath('result.structuredContent.time_entries.0.start_local', '2026-01-05T18:00:00+01:00');
        // The text content is the same data as JSON
        $this->assertSame($day->json('result.structuredContent'), json_decode($day->json('result.content.0.text'), true));
        // Moving the plan did not move the tracked time
        $this->assertSame('2026-01-05 17:00:00', TimeEntry::query()->findOrFail($timeEntryId)->start->toDateTimeString());
    }

    public function test_agent_can_delete_restore_link_and_create_time_entries(): void
    {
        $data = $this->createUserWithRole(Role::Employee);
        $item = PlanItem::factory()->forMember($data->member)->between(Carbon::parse('2026-01-05 10:00'), Carbon::parse('2026-01-05 11:00'))->create();
        Passport::actingAs($data->user);

        $this->tool('plan_delete', ['id' => $item->getKey()])->assertJsonPath('result.structuredContent.deleted', true);
        $this->assertSoftDeleted($item);
        $this->tool('plan_restore', ['id' => $item->getKey()])->assertJsonPath('result.structuredContent.plan_item.id', $item->getKey());
        $this->assertNotSoftDeleted($item);

        $created = $this->tool('time_entry_create', [
            'start' => '2026-01-05T10:00:00Z',
            'end' => '2026-01-05T10:45:00Z',
            'description' => 'Call',
            'plan_item_id' => $item->getKey(),
        ]);
        $created->assertJsonPath('result.isError', false);
        $timeEntryId = $created->json('result.structuredContent.time_entry.id');
        $this->assertSame([$timeEntryId], $item->timeEntries()->pluck('id')->all());
        $this->assertSame($data->member->getKey(), TimeEntry::query()->findOrFail($timeEntryId)->member_id);

        $this->tool('plan_unlink', ['plan_item_id' => $item->getKey(), 'time_entry_id' => $timeEntryId])->assertJsonPath('result.structuredContent.unlinked', true);
        $this->assertSame(0, $item->timeEntries()->count());
        $this->tool('plan_link', ['plan_item_id' => $item->getKey(), 'time_entry_id' => $timeEntryId])->assertJsonPath('result.isError', false);
        $this->tool('time_entry_delete', ['id' => $timeEntryId])->assertJsonPath('result.structuredContent.deleted', true);
        $this->assertDatabaseMissing(TimeEntry::class, ['id' => $timeEntryId]);
    }

    public function test_all_day_items_use_dates(): void
    {
        $data = $this->createUserWithRole(Role::Employee);
        $data->user->timezone = 'America/New_York';
        $data->user->save();
        Passport::actingAs($data->user);

        $response = $this->tool('plan_create', ['title' => 'Conference', 'start' => '2026-01-05', 'end' => '2026-01-06', 'all_day' => true]);

        $response->assertJsonPath('result.isError', false);
        $response->assertJsonPath('result.structuredContent.plan_item.start', '2026-01-05T00:00:00Z');
        $response->assertJsonPath('result.structuredContent.plan_item.end', '2026-01-07T00:00:00Z');
        $response->assertJsonPath('result.structuredContent.plan_item.start_date', '2026-01-05');
        $response->assertJsonPath('result.structuredContent.plan_item.last_date', '2026-01-06');
    }

    public function test_tool_errors_are_readable_and_privacy_holds(): void
    {
        $data = $this->createUserWithRole(Role::Employee);
        $foreign = PlanItem::factory()->forMember($data->ownerMember)->create();
        $privateProject = Project::factory()->forOrganization($data->organization)->isPrivate()->create(['name' => 'Secret']);
        $publicProject = Project::factory()->forOrganization($data->organization)->isPublic()->create(['name' => 'Open']);
        Passport::actingAs($data->user);

        $this->tool('plan_update', ['id' => $foreign->getKey(), 'title' => 'Hacked'])
            ->assertStatus(200)->assertJsonPath('result.isError', true);
        $this->assertSame($foreign->title, $foreign->refresh()->title);
        $invalid = $this->tool('plan_create', ['title' => 'A', 'start' => '2026-01-05T10:00', 'end' => '2026-01-05T09:00']);
        $invalid->assertJsonPath('result.isError', true);
        $this->assertStringContainsString('end', $invalid->json('result.content.0.text'));
        $this->tool('plan_create', ['title' => 'A'])->assertJsonPath('result.isError', true);
        $this->tool('plan_create', ['title' => 'A', 'start' => 'tomorrow-ish?', 'end' => 'x'])->assertJsonPath('result.isError', true);
        $this->tool('get_day', ['organization_id' => $this->createUserWithRole(Role::Employee)->organization->getKey()])
            ->assertJsonPath('result.isError', true);
        $this->tool('no_such_tool')->assertJsonPath('error.code', -32602);

        $categories = $this->tool('list_categories');
        $categories->assertJsonPath('result.isError', false);
        $this->assertSame(['Open'], collect($categories->json('result.structuredContent.projects'))->pluck('name')->all());
        $this->assertSame($data->member->getKey(), $categories->json('result.structuredContent.member_id'));
        $this->assertNotNull($privateProject->getKey());
        $this->assertNotNull($publicProject->getKey());
    }
}
