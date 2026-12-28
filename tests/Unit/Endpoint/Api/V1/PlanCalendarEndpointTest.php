<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Enums\Role;
use App\Http\Controllers\Api\V1\PlanCalendarController;
use App\Models\PlanCalendar;
use App\Models\PlanItem;
use App\Models\Project;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(PlanCalendarController::class)]
class PlanCalendarEndpointTest extends ApiEndpointTestAbstract
{
    private const array OWN_PERMISSIONS = [
        'time-entries:view:own',
        'time-entries:create:own',
        'time-entries:update:own',
        'time-entries:delete:own',
    ];

    private const string FEED = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\nBEGIN:VEVENT\r\nUID:event-1\r\nSUMMARY:Team call\r\nDTSTART:20260105T100000Z\r\nDTEND:20260105T110000Z\r\nLOCATION:https://meet.google.com/abc-defg-hij\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('plan.ics.allow_private_hosts', true);
        Carbon::setTestNow(Carbon::parse('2026-01-05 08:00:00', 'UTC'));
    }

    public function test_index_endpoint_fails_if_user_has_no_permission(): void
    {
        $data = $this->createUserWithPermission();
        Passport::actingAs($data->user);

        $this->getJson(route('api.v1.plan-calendars.index', [$data->organization->getKey()]))->assertForbidden();
    }

    public function test_index_endpoint_returns_only_own_calendars_and_never_the_feed_url(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $own = PlanCalendar::factory()->forMember($data->member)->ics('https://calendar.example.com/secret-token/basic.ics')->create();
        PlanCalendar::factory()->forMember($data->ownerMember)->create();
        Passport::actingAs($data->user);

        $response = $this->getJson(route('api.v1.plan-calendars.index', [$data->organization->getKey()]));

        $response->assertStatus(200);
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $own->getKey());
        $response->assertJsonPath('data.0.has_ics_url', true);
        $response->assertJsonPath('data.0.ics_host', 'calendar.example.com');
        $response->assertJsonPath('data.0.is_read_only', true);
        $this->assertStringNotContainsString('secret-token', $response->getContent());
        // The address is stored encrypted
        $this->assertStringNotContainsString('secret-token', (string) \DB::table('plan_calendars')->where('id', $own->getKey())->value('ics_url'));
    }

    public function test_owner_of_organization_can_not_access_calendars_of_other_members(): void
    {
        $data = $this->createUserWithRole(Role::Employee);
        $calendar = PlanCalendar::factory()->forMember($data->member)->create();
        Passport::actingAs($data->owner);

        $this->getJson(route('api.v1.plan-calendars.index', [$data->organization->getKey()]))->assertStatus(200)->assertJsonCount(0, 'data');
        $this->putJson(route('api.v1.plan-calendars.update', [$data->organization->getKey(), $calendar->getKey()]), ['name' => 'Hacked'])->assertForbidden();
        $this->deleteJson(route('api.v1.plan-calendars.destroy', [$data->organization->getKey(), $calendar->getKey()]))->assertForbidden();
        $this->postJson(route('api.v1.plan-calendars.sync', [$data->organization->getKey(), $calendar->getKey()]))->assertForbidden();
    }

    public function test_store_endpoint_creates_local_calendar(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        Passport::actingAs($data->user);

        $response = $this->postJson(route('api.v1.plan-calendars.store', [$data->organization->getKey()]), [
            'name' => 'Private',
            'color' => '#ef5350',
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.source', 'local');
        $response->assertJsonPath('data.is_read_only', false);
        $this->assertDatabaseHas(PlanCalendar::class, ['id' => $response->json('data.id'), 'user_id' => $data->user->getKey()]);
    }

    public function test_store_endpoint_creates_ics_calendar_and_imports_the_feed(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        Http::fake(['calendar.example.com/*' => Http::response(self::FEED, 200, ['ETag' => '"v1"'])]);
        Passport::actingAs($data->user);

        $response = $this->postJson(route('api.v1.plan-calendars.store', [$data->organization->getKey()]), [
            'name' => 'Work',
            'color' => '#ef5350',
            'source' => 'ics',
            'ics_url' => 'webcal://calendar.example.com/feed.ics',
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.last_sync_status', 'ok');
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://calendar.example.com/feed.ics');
        $item = PlanItem::query()->where('calendar_id', $response->json('data.id'))->firstOrFail();
        $this->assertSame('Team call', $item->title);
        $this->assertSame('event-1', $item->external_uid);
        $this->assertSame('https://meet.google.com/abc-defg-hij', $item->meetingUrl());
        $this->assertSame($data->user->getKey(), $item->user_id);
    }

    public function test_store_endpoint_rejects_feed_that_can_not_be_read(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        Http::fake(['calendar.example.com/*' => Http::response('<html>Login</html>', 200)]);
        Passport::actingAs($data->user);

        $response = $this->postJson(route('api.v1.plan-calendars.store', [$data->organization->getKey()]), [
            'name' => 'Work',
            'color' => '#ef5350',
            'source' => 'ics',
            'ics_url' => 'https://calendar.example.com/feed.ics',
        ]);

        $response->assertStatus(400);
        $response->assertJsonPath('key', 'plan_calendar_sync_failed');
        $this->assertDatabaseCount('plan_calendars', 0);
    }

    public function test_store_endpoint_refuses_feed_on_private_network(): void
    {
        Config::set('plan.ics.allow_private_hosts', false);
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        Http::fake();
        Passport::actingAs($data->user);

        $response = $this->postJson(route('api.v1.plan-calendars.store', [$data->organization->getKey()]), [
            'name' => 'Work',
            'color' => '#ef5350',
            'source' => 'ics',
            'ics_url' => 'http://127.0.0.1:8014/feed.ics',
        ]);

        $response->assertStatus(400);
        $response->assertJsonPath('key', 'plan_calendar_sync_failed');
        Http::assertNothingSent();
    }

    public function test_store_endpoint_requires_url_for_ics_calendar(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        Passport::actingAs($data->user);

        $this->postJson(route('api.v1.plan-calendars.store', [$data->organization->getKey()]), [
            'name' => 'Work',
            'color' => 'red',
            'source' => 'ics',
        ])->assertStatus(422)->assertJsonValidationErrors(['ics_url', 'color']);
    }

    public function test_update_endpoint_applies_default_category_to_items_without_custom_category(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $project = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $otherProject = Project::factory()->forOrganization($data->organization)->isPublic()->create();
        $calendar = PlanCalendar::factory()->forMember($data->member)->create();
        $plain = PlanItem::factory()->forCalendar($calendar)->create();
        $custom = PlanItem::factory()->forCalendar($calendar)->create(['project_id' => $otherProject->getKey(), 'category_is_custom' => true]);
        Passport::actingAs($data->user);

        $response = $this->putJson(route('api.v1.plan-calendars.update', [$data->organization->getKey(), $calendar->getKey()]), [
            'name' => 'Renamed',
            'project_id' => $project->getKey(),
            'billable' => true,
            'is_visible' => false,
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.name', 'Renamed');
        $response->assertJsonPath('data.is_visible', false);
        $this->assertSame($project->getKey(), $plain->refresh()->project_id);
        $this->assertTrue($plain->billable);
        $this->assertSame($otherProject->getKey(), $custom->refresh()->project_id);
    }

    public function test_destroy_endpoint_deletes_calendar_with_items(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $calendar = PlanCalendar::factory()->forMember($data->member)->create();
        PlanItem::factory()->forCalendar($calendar)->create();
        Passport::actingAs($data->user);

        $this->deleteJson(route('api.v1.plan-calendars.destroy', [$data->organization->getKey(), $calendar->getKey()]))->assertStatus(204);

        $this->assertDatabaseCount('plan_calendars', 0);
        $this->assertDatabaseCount('plan_items', 0);
    }

    public function test_sync_endpoint_reports_errors_without_leaking_the_url(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $calendar = PlanCalendar::factory()->forMember($data->member)->ics('https://calendar.example.com/secret-token/basic.ics')->create();
        Http::fake(['calendar.example.com/*' => Http::response('', 404)]);
        Passport::actingAs($data->user);

        $response = $this->postJson(route('api.v1.plan-calendars.sync', [$data->organization->getKey(), $calendar->getKey()]));

        $response->assertStatus(400);
        $response->assertJsonPath('key', 'plan_calendar_sync_failed');
        $this->assertStringNotContainsString('secret-token', $response->getContent());
        $calendar->refresh();
        $this->assertSame('error', $calendar->last_sync_status);
        $this->assertNotNull($calendar->last_sync_error);
    }
}
