<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Api\V1\PlanItemController;
use App\Models\PlanCalendar;
use App\Models\PlanItem;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Service\DeletionService;
use App\Service\Plan\PlanService;
use Illuminate\Support\Carbon;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(PlanItemController::class)]
#[UsesClass(PlanService::class)]
class PlanItemEndpointTest extends ApiEndpointTestAbstract
{
    private const array OWN_PERMISSIONS = [
        'time-entries:view:own',
        'time-entries:create:own',
        'time-entries:update:own',
        'time-entries:delete:own',
    ];

    public function test_index_endpoint_fails_if_user_has_no_permission(): void
    {
        $data = $this->createUserWithPermission();
        Passport::actingAs($data->user);

        $response = $this->getJson(route('api.v1.plan-items.index', [
            $data->organization->getKey(),
            'start' => '2026-01-05T00:00:00Z',
            'end' => '2026-01-06T00:00:00Z',
        ]));

        $response->assertForbidden();
    }

    public function test_index_endpoint_fails_if_user_is_not_member_of_organization(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $other = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        Passport::actingAs($data->user);

        $response = $this->getJson(route('api.v1.plan-items.index', [
            $other->organization->getKey(),
            'start' => '2026-01-05T00:00:00Z',
            'end' => '2026-01-06T00:00:00Z',
        ]));

        $response->assertForbidden();
    }

    public function test_index_endpoint_validates_range(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        Passport::actingAs($data->user);

        $this->getJson(route('api.v1.plan-items.index', [$data->organization->getKey()]))
            ->assertStatus(422)->assertJsonValidationErrors(['start', 'end']);
        $this->getJson(route('api.v1.plan-items.index', [
            $data->organization->getKey(),
            'start' => '2026-01-05T00:00:00Z',
            'end' => '2028-01-06T00:00:00Z',
        ]))->assertStatus(422)->assertJsonValidationErrors(['end']);
    }

    public function test_index_endpoint_returns_only_own_items_that_overlap_the_range(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $inside = PlanItem::factory()->forMember($data->member)->between(Carbon::parse('2026-01-05 10:00'), Carbon::parse('2026-01-05 11:00'))->create();
        $overlapsStart = PlanItem::factory()->forMember($data->member)->between(Carbon::parse('2026-01-04 23:00'), Carbon::parse('2026-01-05 01:00'))->create();
        PlanItem::factory()->forMember($data->member)->between(Carbon::parse('2026-01-04 22:00'), Carbon::parse('2026-01-05 00:00'))->create();
        PlanItem::factory()->forMember($data->member)->between(Carbon::parse('2026-01-06 00:00'), Carbon::parse('2026-01-06 01:00'))->create();
        PlanItem::factory()->forMember($data->member)->between(Carbon::parse('2026-01-05 12:00'), Carbon::parse('2026-01-05 13:00'))->create()->delete();
        // Item of the owner of the same organization
        PlanItem::factory()->forMember($data->ownerMember)->between(Carbon::parse('2026-01-05 10:00'), Carbon::parse('2026-01-05 11:00'))->create();
        Passport::actingAs($data->user);

        $response = $this->getJson(route('api.v1.plan-items.index', [
            $data->organization->getKey(),
            'start' => '2026-01-05T00:00:00Z',
            'end' => '2026-01-06T00:00:00Z',
        ]));

        $response->assertStatus(200);
        $response->assertJsonCount(2, 'data');
        $response->assertJsonPath('data.0.id', $overlapsStart->getKey());
        $response->assertJsonPath('data.1.id', $inside->getKey());
        $response->assertJsonPath('data.1.time_entry_ids', []);
    }

    public function test_owner_of_organization_can_not_see_plan_items_of_other_members(): void
    {
        $data = $this->createUserWithRole(Role::Employee);
        $item = PlanItem::factory()->forMember($data->member)->between(Carbon::parse('2026-01-05 10:00'), Carbon::parse('2026-01-05 11:00'))->create();
        Passport::actingAs($data->owner);

        $this->getJson(route('api.v1.plan-items.index', [
            $data->organization->getKey(),
            'start' => '2026-01-05T00:00:00Z',
            'end' => '2026-01-06T00:00:00Z',
        ]))->assertStatus(200)->assertJsonCount(0, 'data');
        $this->getJson(route('api.v1.plan.overview', [
            $data->organization->getKey(),
            'start' => '2026-01-05T00:00:00Z',
            'end' => '2026-01-06T00:00:00Z',
        ]))->assertStatus(200)->assertJsonCount(0, 'data.plan_items');
        $this->getJson(route('api.v1.plan-items.show', [$data->organization->getKey(), $item->getKey()]))->assertForbidden();
        $this->putJson(route('api.v1.plan-items.update', [$data->organization->getKey(), $item->getKey()]), ['title' => 'Hacked'])->assertForbidden();
        $this->deleteJson(route('api.v1.plan-items.destroy', [$data->organization->getKey(), $item->getKey()]))->assertForbidden();
        $this->postJson(route('api.v1.plan-items.track', [$data->organization->getKey(), $item->getKey()]))->assertForbidden();
        $this->assertSame($item->title, $item->refresh()->title);
    }

    public function test_store_endpoint_creates_item_in_default_calendar(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        Passport::actingAs($data->user);

        $response = $this->postJson(route('api.v1.plan-items.store', [$data->organization->getKey()]), [
            'title' => 'Write report',
            'start' => '2026-01-05T09:00:00Z',
            'end' => '2026-01-05T10:30:00Z',
            'location' => 'Office',
            'reminders' => [10],
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.title', 'Write report');
        $response->assertJsonPath('data.start', '2026-01-05T09:00:00Z');
        $response->assertJsonPath('data.end', '2026-01-05T10:30:00Z');
        $response->assertJsonPath('data.is_external', false);
        $response->assertJsonPath('data.reminders', [10]);
        $response->assertJsonPath('data.kind', 'event');
        $calendar = PlanCalendar::query()->where('user_id', $data->user->getKey())->firstOrFail();
        $this->assertSame(PlanCalendar::SOURCE_LOCAL, $calendar->source);
        $response->assertJsonPath('data.calendar_id', $calendar->getKey());
        $this->assertDatabaseHas(PlanItem::class, [
            'id' => $response->json('data.id'),
            'user_id' => $data->user->getKey(),
            'organization_id' => $data->organization->getKey(),
        ]);
    }

    public function test_store_endpoint_uses_default_category_of_calendar_and_custom_category_wins(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $otherProject = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $calendar = PlanCalendar::factory()->forMember($data->member)->create(['project_id' => $project->getKey(), 'billable' => true]);
        Passport::actingAs($data->user);

        $first = $this->postJson(route('api.v1.plan-items.store', [$data->organization->getKey()]), [
            'title' => 'A',
            'start' => '2026-01-05T09:00:00Z',
            'end' => '2026-01-05T10:00:00Z',
            'calendar_id' => $calendar->getKey(),
        ]);
        $second = $this->postJson(route('api.v1.plan-items.store', [$data->organization->getKey()]), [
            'title' => 'B',
            'start' => '2026-01-05T09:00:00Z',
            'end' => '2026-01-05T10:00:00Z',
            'calendar_id' => $calendar->getKey(),
            'project_id' => $otherProject->getKey(),
        ]);

        $first->assertStatus(201)->assertJsonPath('data.project_id', $project->getKey())->assertJsonPath('data.billable', true);
        $second->assertStatus(201)->assertJsonPath('data.project_id', $otherProject->getKey())->assertJsonPath('data.billable', false);
    }

    public function test_store_endpoint_rejects_calendar_of_other_user_and_private_project(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $foreignCalendar = PlanCalendar::factory()->forMember($data->ownerMember)->create();
        $privateProject = Project::factory()->forOrganization($data->organization)->isPrivate()->create();
        Passport::actingAs($data->user);

        $this->postJson(route('api.v1.plan-items.store', [$data->organization->getKey()]), [
            'title' => 'A',
            'start' => '2026-01-05T09:00:00Z',
            'end' => '2026-01-05T10:00:00Z',
            'calendar_id' => $foreignCalendar->getKey(),
        ])->assertStatus(422)->assertJsonValidationErrors(['calendar_id']);
        $this->postJson(route('api.v1.plan-items.store', [$data->organization->getKey()]), [
            'title' => 'A',
            'start' => '2026-01-05T09:00:00Z',
            'end' => '2026-01-05T10:00:00Z',
            'project_id' => $privateProject->getKey(),
        ])->assertStatus(422)->assertJsonValidationErrors(['project_id']);
    }

    public function test_store_endpoint_normalizes_all_day_items_to_whole_days(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        Passport::actingAs($data->user);

        $response = $this->postJson(route('api.v1.plan-items.store', [$data->organization->getKey()]), [
            'title' => 'Conference',
            'start' => '2026-01-05T00:00:00Z',
            'end' => '2026-01-06T12:00:00Z',
            'all_day' => true,
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.start', '2026-01-05T00:00:00Z');
        $response->assertJsonPath('data.end', '2026-01-07T00:00:00Z');
        $response->assertJsonPath('data.all_day', true);
    }

    public function test_update_endpoint_moves_item_without_touching_linked_time_entries(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $item = PlanItem::factory()->forMember($data->member)->between(Carbon::parse('2026-01-05 10:00'), Carbon::parse('2026-01-05 11:00'))->create();
        $timeEntry = TimeEntry::factory()->forMember($data->member)->create([
            'start' => Carbon::parse('2026-01-05 10:00'),
            'end' => Carbon::parse('2026-01-05 11:00'),
        ]);
        app(PlanService::class)->link($item, $timeEntry);
        Passport::actingAs($data->user);

        $response = $this->putJson(route('api.v1.plan-items.update', [$data->organization->getKey(), $item->getKey()]), [
            'start' => '2026-01-06T14:00:00Z',
            'end' => '2026-01-06T15:00:00Z',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.start', '2026-01-06T14:00:00Z');
        $response->assertJsonPath('data.title', $item->title);
        $response->assertJsonPath('data.time_entry_ids', [$timeEntry->getKey()]);
        $timeEntry->refresh();
        $this->assertSame('2026-01-05 10:00:00', $timeEntry->start->toDateTimeString());
        $this->assertSame('2026-01-05 11:00:00', $timeEntry->end->toDateTimeString());
    }

    public function test_update_endpoint_rejects_end_before_start(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $item = PlanItem::factory()->forMember($data->member)->between(Carbon::parse('2026-01-05 10:00'), Carbon::parse('2026-01-05 11:00'))->create();
        Passport::actingAs($data->user);

        $this->putJson(route('api.v1.plan-items.update', [$data->organization->getKey(), $item->getKey()]), [
            'end' => '2026-01-05T09:00:00Z',
        ])->assertStatus(422)->assertJsonValidationErrors(['end']);
    }

    public function test_external_item_only_allows_changing_the_tracking_category(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $calendar = PlanCalendar::factory()->forMember($data->member)->ics()->create();
        $item = PlanItem::factory()->forCalendar($calendar)->external()->create();
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $task = Task::factory()->forOrganization($data->organization)->forProject($project)->create();
        $tag = Tag::factory()->forOrganization($data->organization)->create();
        Passport::actingAs($data->user);

        $this->putJson(route('api.v1.plan-items.update', [$data->organization->getKey(), $item->getKey()]), [
            'title' => 'Changed',
        ])->assertStatus(400)->assertJsonPath('key', 'plan_item_is_read_only');
        $this->deleteJson(route('api.v1.plan-items.destroy', [$data->organization->getKey(), $item->getKey()]))
            ->assertStatus(400)->assertJsonPath('key', 'plan_item_is_read_only');
        $response = $this->putJson(route('api.v1.plan-items.update', [$data->organization->getKey(), $item->getKey()]), [
            'project_id' => $project->getKey(),
            'task_id' => $task->getKey(),
            'tags' => [$tag->getKey()],
            'billable' => true,
            'reminders' => [5],
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.project_id', $project->getKey());
        $response->assertJsonPath('data.task_id', $task->getKey());
        $response->assertJsonPath('data.tags', [$tag->getKey()]);
        $response->assertJsonPath('data.is_external', true);
        $this->assertTrue($item->refresh()->category_is_custom);
    }

    public function test_destroy_endpoint_soft_deletes_item_and_keeps_time_entries(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $item = PlanItem::factory()->forMember($data->member)->create();
        $timeEntry = TimeEntry::factory()->forMember($data->member)->create();
        app(PlanService::class)->link($item, $timeEntry);
        Passport::actingAs($data->user);

        $response = $this->deleteJson(route('api.v1.plan-items.destroy', [$data->organization->getKey(), $item->getKey()]));

        $response->assertStatus(204);
        $this->assertSoftDeleted($item);
        $this->assertDatabaseHas(TimeEntry::class, ['id' => $timeEntry->getKey()]);
        $this->getJson(route('api.v1.plan-items.show', [$data->organization->getKey(), $item->getKey()]))->assertNotFound();
    }

    public function test_track_endpoint_creates_linked_time_entry_with_category_of_item(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $task = Task::factory()->forOrganization($data->organization)->forProject($project)->create();
        $tag = Tag::factory()->forOrganization($data->organization)->create();
        $item = PlanItem::factory()->forMember($data->member)->between(Carbon::parse('2026-01-05 10:00'), Carbon::parse('2026-01-05 11:30'))->create([
            'title' => 'Sprint planning',
            'project_id' => $project->getKey(),
            'task_id' => $task->getKey(),
            'tags' => [$tag->getKey()],
        ]);
        Passport::actingAs($data->user);

        $response = $this->postJson(route('api.v1.plan-items.track', [$data->organization->getKey(), $item->getKey()]));

        $response->assertStatus(200);
        $timeEntryId = $response->json('data.time_entry.id');
        $response->assertJsonPath('data.time_entry.start', '2026-01-05T10:00:00Z');
        $response->assertJsonPath('data.time_entry.end', '2026-01-05T11:30:00Z');
        $response->assertJsonPath('data.time_entry.description', 'Sprint planning');
        $response->assertJsonPath('data.time_entry.project_id', $project->getKey());
        $response->assertJsonPath('data.time_entry.task_id', $task->getKey());
        $response->assertJsonPath('data.time_entry.tags', [$tag->getKey()]);
        $response->assertJsonPath('data.time_entry.plan_item_id', $item->getKey());
        $response->assertJsonPath('data.plan_item.time_entry_ids', [$timeEntryId]);
        $this->assertDatabaseHas(TimeEntry::class, [
            'id' => $timeEntryId,
            'member_id' => $data->member->getKey(),
            'user_id' => $data->user->getKey(),
            'client_id' => $project->client_id,
        ]);
        // The plan item itself is unchanged
        $this->assertSame('2026-01-05 10:00:00', $item->refresh()->start->toDateTimeString());
    }

    public function test_track_endpoint_accepts_a_different_time_than_planned(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $item = PlanItem::factory()->forMember($data->member)->between(Carbon::parse('2026-01-05 10:00'), Carbon::parse('2026-01-05 11:00'))->create();
        Passport::actingAs($data->user);

        $response = $this->postJson(route('api.v1.plan-items.track', [$data->organization->getKey(), $item->getKey()]), [
            'start' => '2026-01-05T18:00:00Z',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.time_entry.start', '2026-01-05T18:00:00Z');
        $response->assertJsonPath('data.time_entry.end', '2026-01-05T19:00:00Z');
    }

    public function test_track_endpoint_needs_explicit_time_for_all_day_items(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $item = PlanItem::factory()->forMember($data->member)->between(Carbon::parse('2026-01-05 00:00'), Carbon::parse('2026-01-06 00:00'))->create(['all_day' => true]);
        Passport::actingAs($data->user);

        $this->postJson(route('api.v1.plan-items.track', [$data->organization->getKey(), $item->getKey()]))
            ->assertStatus(422)->assertJsonValidationErrors(['start']);
    }

    public function test_track_endpoint_respects_overlap_setting_of_organization(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $data->organization->prevent_overlapping_time_entries = true;
        $data->organization->save();
        $item = PlanItem::factory()->forMember($data->member)->between(Carbon::parse('2026-01-05 10:00'), Carbon::parse('2026-01-05 11:00'))->create();
        TimeEntry::factory()->forMember($data->member)->create([
            'start' => Carbon::parse('2026-01-05 10:30'),
            'end' => Carbon::parse('2026-01-05 12:00'),
        ]);
        Passport::actingAs($data->user);

        $this->postJson(route('api.v1.plan-items.track', [$data->organization->getKey(), $item->getKey()]))
            ->assertStatus(400)->assertJsonPath('key', 'overlapping_time_entry');
        $this->assertSame(1, TimeEntry::query()->count());
    }

    public function test_link_and_unlink_endpoints(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $itemA = PlanItem::factory()->forMember($data->member)->create();
        $itemB = PlanItem::factory()->forMember($data->member)->create();
        $timeEntry = TimeEntry::factory()->forMember($data->member)->create();
        $foreignTimeEntry = TimeEntry::factory()->forMember($data->ownerMember)->create();
        Passport::actingAs($data->user);

        $this->postJson(route('api.v1.plan-items.link', [$data->organization->getKey(), $itemA->getKey()]), [
            'time_entry_id' => $foreignTimeEntry->getKey(),
        ])->assertStatus(422)->assertJsonValidationErrors(['time_entry_id']);
        $this->postJson(route('api.v1.plan-items.link', [$data->organization->getKey(), $itemA->getKey()]), [
            'time_entry_id' => $timeEntry->getKey(),
        ])->assertStatus(200)->assertJsonPath('data.plan_item.time_entry_ids', [$timeEntry->getKey()]);
        // Linking the same time entry to another item moves the link
        $this->postJson(route('api.v1.plan-items.link', [$data->organization->getKey(), $itemB->getKey()]), [
            'time_entry_id' => $timeEntry->getKey(),
        ])->assertStatus(200);
        $this->assertSame(0, $itemA->timeEntries()->count());
        $this->assertSame(1, $itemB->timeEntries()->count());

        $this->deleteJson(route('api.v1.plan-items.unlink', [$data->organization->getKey(), $itemB->getKey(), $timeEntry->getKey()]))
            ->assertStatus(204);
        $this->assertSame(0, $itemB->timeEntries()->count());
        $this->assertDatabaseHas(TimeEntry::class, ['id' => $timeEntry->getKey()]);
    }

    public function test_deleting_a_time_entry_removes_its_link(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $item = PlanItem::factory()->forMember($data->member)->create();
        $timeEntry = TimeEntry::factory()->forMember($data->member)->create();
        app(PlanService::class)->link($item, $timeEntry);
        Passport::actingAs($data->user);

        $this->deleteJson(route('api.v1.time-entries.destroy', [$data->organization->getKey(), $timeEntry->getKey()]))->assertStatus(204);

        $this->assertDatabaseCount('plan_item_time_entry', 0);
        $this->assertDatabaseHas(PlanItem::class, ['id' => $item->getKey()]);
    }

    public function test_overview_endpoint_returns_both_columns_with_links(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $calendar = PlanCalendar::factory()->forMember($data->member)->create();
        $item = PlanItem::factory()->forCalendar($calendar)->between(Carbon::parse('2026-01-05 10:00'), Carbon::parse('2026-01-05 11:00'))->create();
        $linked = TimeEntry::factory()->forMember($data->member)->create([
            'start' => Carbon::parse('2026-01-05 18:00'),
            'end' => Carbon::parse('2026-01-05 19:00'),
        ]);
        $unlinked = TimeEntry::factory()->forMember($data->member)->create([
            'start' => Carbon::parse('2026-01-05 08:00'),
            'end' => Carbon::parse('2026-01-05 09:00'),
        ]);
        TimeEntry::factory()->forMember($data->ownerMember)->create([
            'start' => Carbon::parse('2026-01-05 08:00'),
            'end' => Carbon::parse('2026-01-05 09:00'),
        ]);
        TimeEntry::factory()->forMember($data->member)->create([
            'start' => Carbon::parse('2026-01-07 08:00'),
            'end' => Carbon::parse('2026-01-07 09:00'),
        ]);
        app(PlanService::class)->link($item, $linked);
        Passport::actingAs($data->user);

        $response = $this->getJson(route('api.v1.plan.overview', [
            $data->organization->getKey(),
            'start' => '2026-01-05T00:00:00Z',
            'end' => '2026-01-06T00:00:00Z',
        ]));

        $response->assertStatus(200);
        $response->assertJsonCount(1, 'data.plan_items');
        $response->assertJsonCount(2, 'data.time_entries');
        $response->assertJsonCount(1, 'data.calendars');
        $response->assertJsonPath('data.plan_items.0.time_entry_ids', [$linked->getKey()]);
        $response->assertJsonPath('data.time_entries.0.id', $unlinked->getKey());
        $response->assertJsonPath('data.time_entries.0.plan_item_id', null);
        $response->assertJsonPath('data.time_entries.1.id', $linked->getKey());
        $response->assertJsonPath('data.time_entries.1.plan_item_id', $item->getKey());
    }

    public function test_deleted_items_can_be_listed_and_restored_with_their_links(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $item = PlanItem::factory()->forMember($data->member)->between(Carbon::parse('2026-01-05 10:00'), Carbon::parse('2026-01-05 11:00'))->create();
        $foreign = PlanItem::factory()->forMember($data->ownerMember)->between(Carbon::parse('2026-01-05 10:00'), Carbon::parse('2026-01-05 11:00'))->create();
        $foreign->delete();
        $timeEntry = TimeEntry::factory()->forMember($data->member)->create();
        app(PlanService::class)->link($item, $timeEntry);
        Passport::actingAs($data->user);
        $this->deleteJson(route('api.v1.plan-items.destroy', [$data->organization->getKey(), $item->getKey()]))->assertStatus(204);

        $deleted = $this->getJson(route('api.v1.plan-items.index', [
            $data->organization->getKey(),
            'start' => '2026-01-05T00:00:00Z',
            'end' => '2026-01-06T00:00:00Z',
            'deleted' => 'true',
        ]));
        $restored = $this->postJson(route('api.v1.plan-items.restore', [$data->organization->getKey(), $item->getKey()]));

        $deleted->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $item->getKey());
        $restored->assertStatus(200)->assertJsonPath('data.time_entry_ids', [$timeEntry->getKey()]);
        $this->assertNotSoftDeleted($item);
        $this->postJson(route('api.v1.plan-items.restore', [$data->organization->getKey(), $foreign->getKey()]))->assertForbidden();
        $this->assertSoftDeleted($foreign);
    }

    public function test_history_endpoint_returns_recorded_changes_of_own_item_only(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $foreign = PlanItem::factory()->forMember($data->ownerMember)->create();
        Passport::actingAs($data->user);
        $id = $this->postJson(route('api.v1.plan-items.store', [$data->organization->getKey()]), [
            'title' => 'First title',
            'start' => '2026-01-05T09:00:00Z',
            'end' => '2026-01-05T10:00:00Z',
        ])->json('data.id');
        $this->withHeader('User-Agent', 'my-agent/1.0')->putJson(route('api.v1.plan-items.update', [$data->organization->getKey(), $id]), [
            'title' => 'Second title',
        ])->assertStatus(200);

        $response = $this->getJson(route('api.v1.plan-items.history', [$data->organization->getKey(), $id]));

        $response->assertStatus(200);
        $response->assertJsonCount(2, 'data');
        $response->assertJsonPath('data.0.event', 'updated');
        $response->assertJsonPath('data.0.old_values.title', 'First title');
        $response->assertJsonPath('data.0.new_values.title', 'Second title');
        $response->assertJsonPath('data.0.user_agent', 'my-agent/1.0');
        $response->assertJsonPath('data.0.actor_id', $data->user->getKey());
        $response->assertJsonPath('data.1.event', 'created');
        $this->getJson(route('api.v1.plan-items.history', [$data->organization->getKey(), $foreign->getKey()]))->assertForbidden();
    }

    public function test_plan_items_never_count_as_tracked_time(): void
    {
        $data = $this->createUserWithPermission(array_merge(self::OWN_PERMISSIONS, ['time-entries:view:all']));
        PlanItem::factory()->forMember($data->member)->between(Carbon::parse('2026-01-05 10:00'), Carbon::parse('2026-01-05 11:00'))->create();
        Passport::actingAs($data->user);

        $response = $this->getJson(route('api.v1.time-entries.aggregate', [$data->organization->getKey()]));

        $response->assertStatus(200);
        $response->assertJsonPath('data.seconds', 0);
        $this->getJson(route('api.v1.time-entries.index', [$data->organization->getKey()]))->assertJsonCount(0, 'data');
    }

    public function test_deleting_organization_removes_plan_data(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $calendar = PlanCalendar::factory()->forMember($data->member)->create();
        PlanItem::factory()->forCalendar($calendar)->create();
        PlanItem::factory()->forMember($data->ownerMember)->create();

        app(DeletionService::class)->deleteOrganization($data->organization);

        $this->assertDatabaseCount('plan_items', 0);
        $this->assertDatabaseCount('plan_calendars', 0);
    }
}
