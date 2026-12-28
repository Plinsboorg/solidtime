<?php

declare(strict_types=1);

namespace Tests\Unit\Endpoint\Api\V1;

use App\Http\Controllers\Api\V1\PlanItemController;
use App\Models\Member;
use App\Models\Organization;
use App\Models\PlanItem;
use App\Models\TimeEntry;
use App\Models\User;
use App\Service\Plan\PlanSeriesService;
use App\Service\Plan\PlanService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(PlanItemController::class)]
#[CoversClass(PlanSeriesService::class)]
class PlanItemSeriesEndpointTest extends ApiEndpointTestAbstract
{
    private const array OWN_PERMISSIONS = [
        'time-entries:view:own',
        'time-entries:create:own',
        'time-entries:update:own',
        'time-entries:delete:own',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-03-01 08:00:00', 'UTC'));
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return object{user: User, organization: Organization, member: Member, id: string}
     */
    private function createSeries(string $rule, array $extra = [], string $timezone = 'UTC'): object
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        $data->user->timezone = $timezone;
        $data->user->save();
        Passport::actingAs($data->user);
        $response = $this->postJson(route('api.v1.plan-items.store', [$data->organization->getKey()]), array_merge([
            'title' => 'Standup',
            'start' => '2026-03-02T09:00:00Z',
            'end' => '2026-03-02T09:30:00Z',
            'rrule' => $rule,
        ], $extra));
        $response->assertStatus(201);
        $data->id = $response->json('data.id');

        return $data;
    }

    /**
     * @return list<string>
     */
    private function starts(string $userId): array
    {
        return PlanItem::query()->where('user_id', $userId)->orderBy('start')->get()
            ->map(fn (PlanItem $item): string => $item->start->toDateTimeString())->all();
    }

    public function test_store_endpoint_creates_all_occurrences_of_a_rule_with_count(): void
    {
        $data = $this->createSeries('FREQ=WEEKLY;BYDAY=MO,WE;COUNT=4');

        $this->assertSame(['2026-03-02 09:00:00', '2026-03-04 09:00:00', '2026-03-09 09:00:00', '2026-03-11 09:00:00'], $this->starts($data->user->getKey()));
        $items = PlanItem::query()->where('user_id', $data->user->getKey())->get();
        $this->assertCount(1, $items->pluck('series_id')->unique());
        $this->assertNotNull($items->first()->series_id);
        $this->assertSame(['Standup'], $items->pluck('title')->unique()->all());
        $this->assertSame(1800, (int) $items->last()->start->diffInSeconds($items->last()->end));
        $this->getJson(route('api.v1.plan-items.show', [$data->organization->getKey(), $data->id]))
            ->assertJsonPath('data.rrule', 'FREQ=WEEKLY;BYDAY=MO,WE;COUNT=4');
    }

    public function test_store_endpoint_rejects_invalid_rules(): void
    {
        $data = $this->createUserWithPermission(self::OWN_PERMISSIONS);
        Passport::actingAs($data->user);

        foreach (['every monday', 'FREQ=HOURLY', 'FREQ=WEEKLY;BYDAY=XX'] as $rule) {
            $this->postJson(route('api.v1.plan-items.store', [$data->organization->getKey()]), [
                'title' => 'A',
                'start' => '2026-03-02T09:00:00Z',
                'end' => '2026-03-02T09:30:00Z',
                'rrule' => $rule,
            ])->assertStatus(422)->assertJsonValidationErrors(['rrule']);
        }
        $this->assertDatabaseCount('plan_items', 0);
    }

    public function test_timed_series_keeps_the_local_time_across_daylight_saving_change(): void
    {
        // 09:00 in Warsaw: 08:00 UTC before the change on 2026-03-29, 07:00 UTC after it
        $data = $this->createSeries('FREQ=WEEKLY;COUNT=3', ['start' => '2026-03-23T08:00:00Z', 'end' => '2026-03-23T08:30:00Z'], 'Europe/Warsaw');

        $this->assertSame(['2026-03-23 08:00:00', '2026-03-30 07:00:00', '2026-04-06 07:00:00'], $this->starts($data->user->getKey()));
    }

    public function test_series_without_end_is_generated_up_to_the_horizon_and_extended_later(): void
    {
        Config::set('plan.series.horizon_days', 30);
        $data = $this->createSeries('FREQ=WEEKLY');
        $this->assertCount(5, $this->starts($data->user->getKey()));

        Carbon::setTestNow(Carbon::parse('2026-04-20 08:00:00', 'UTC'));
        $this->artisan('plan:extend-series')->assertSuccessful();

        $starts = $this->starts($data->user->getKey());
        $this->assertSame('2026-05-18 09:00:00', end($starts));
        $this->assertCount(12, $starts);
        $this->assertCount(12, array_unique($starts));
    }

    public function test_update_this_occurrence_only(): void
    {
        $data = $this->createSeries('FREQ=DAILY;COUNT=3');
        $second = PlanItem::query()->where('user_id', $data->user->getKey())->orderBy('start')->skip(1)->firstOrFail();

        $this->putJson(route('api.v1.plan-items.update', [$data->organization->getKey(), $second->getKey()]), [
            'title' => 'Standup (short)',
            'start' => '2026-03-03T14:00:00Z',
            'end' => '2026-03-03T14:15:00Z',
        ])->assertStatus(200);

        $this->assertSame(['2026-03-02 09:00:00', '2026-03-03 14:00:00', '2026-03-04 09:00:00'], $this->starts($data->user->getKey()));
        $this->assertSame(1, PlanItem::query()->where('title', 'Standup (short)')->count());
    }

    public function test_update_this_and_following_occurrences_shifts_them_and_copies_fields(): void
    {
        $data = $this->createSeries('FREQ=DAILY;COUNT=4');
        $second = PlanItem::query()->where('user_id', $data->user->getKey())->orderBy('start')->skip(1)->firstOrFail();

        $this->putJson(route('api.v1.plan-items.update', [$data->organization->getKey(), $second->getKey()]), [
            'title' => 'Sync',
            'start' => '2026-03-03T10:00:00Z',
            'end' => '2026-03-03T11:00:00Z',
            'reminders' => [5],
            'scope' => 'following',
        ])->assertStatus(200);

        $items = PlanItem::query()->where('user_id', $data->user->getKey())->orderBy('start')->get();
        $this->assertSame(['2026-03-02 09:00:00', '2026-03-03 10:00:00', '2026-03-04 10:00:00', '2026-03-05 10:00:00'], $this->starts($data->user->getKey()));
        $this->assertSame(['Standup', 'Sync', 'Sync', 'Sync'], $items->pluck('title')->all());
        $this->assertSame([5], $items->last()->reminders);
        $this->assertSame(3600, (int) $items->last()->start->diffInSeconds($items->last()->end));
        $this->assertSame(1800, (int) $items->first()->start->diffInSeconds($items->first()->end));
    }

    public function test_update_all_occurrences(): void
    {
        $data = $this->createSeries('FREQ=DAILY;COUNT=3');
        $second = PlanItem::query()->where('user_id', $data->user->getKey())->orderBy('start')->skip(1)->firstOrFail();

        $this->putJson(route('api.v1.plan-items.update', [$data->organization->getKey(), $second->getKey()]), [
            'location' => 'Room 4',
            'scope' => 'all',
        ])->assertStatus(200);

        $this->assertSame(3, PlanItem::query()->where('location', 'Room 4')->count());
    }

    public function test_changing_the_rule_replaces_the_following_occurrences_but_keeps_tracked_ones(): void
    {
        $data = $this->createSeries('FREQ=DAILY;COUNT=5');
        $items = PlanItem::query()->where('user_id', $data->user->getKey())->orderBy('start')->get();
        $tracked = $items->get(3);
        $timeEntry = TimeEntry::factory()->forMember($data->member)->create();
        app(PlanService::class)->link($tracked, $timeEntry);

        // From the second occurrence on: weekly instead of daily
        $this->putJson(route('api.v1.plan-items.update', [$data->organization->getKey(), $items->get(1)->getKey()]), [
            'rrule' => 'FREQ=WEEKLY;COUNT=3',
        ])->assertStatus(200)->assertJsonPath('data.rrule', 'FREQ=WEEKLY;COUNT=3');

        $this->assertSame(
            ['2026-03-02 09:00:00', '2026-03-03 09:00:00', '2026-03-05 09:00:00', '2026-03-10 09:00:00', '2026-03-17 09:00:00'],
            $this->starts($data->user->getKey())
        );
        $tracked->refresh();
        $this->assertNull($tracked->series_id);
        $this->assertSame(1, $tracked->timeEntries()->count());
        $this->assertNotSame($items->get(0)->refresh()->series_id, $items->get(1)->refresh()->series_id);
    }

    public function test_removing_the_rule_keeps_this_occurrence_as_single_item(): void
    {
        $data = $this->createSeries('FREQ=DAILY;COUNT=4');
        $second = PlanItem::query()->where('user_id', $data->user->getKey())->orderBy('start')->skip(1)->firstOrFail();

        $this->putJson(route('api.v1.plan-items.update', [$data->organization->getKey(), $second->getKey()]), [
            'rrule' => null,
        ])->assertStatus(200)->assertJsonPath('data.series_id', null)->assertJsonPath('data.rrule', null);

        $this->assertSame(['2026-03-02 09:00:00', '2026-03-03 09:00:00'], $this->starts($data->user->getKey()));
    }

    public function test_destroy_endpoint_respects_scope(): void
    {
        $data = $this->createSeries('FREQ=DAILY;COUNT=5');
        $items = PlanItem::query()->where('user_id', $data->user->getKey())->orderBy('start')->get();

        $this->deleteJson(route('api.v1.plan-items.destroy', [$data->organization->getKey(), $items->get(1)->getKey()]))->assertStatus(204);
        $this->assertCount(4, $this->starts($data->user->getKey()));
        $this->deleteJson(route('api.v1.plan-items.destroy', [$data->organization->getKey(), $items->get(3)->getKey(), 'scope' => 'following']))->assertStatus(204);
        $this->assertSame(['2026-03-02 09:00:00', '2026-03-04 09:00:00'], $this->starts($data->user->getKey()));
        $this->deleteJson(route('api.v1.plan-items.destroy', [$data->organization->getKey(), $items->get(0)->getKey(), 'scope' => 'nope']))->assertStatus(422);
        $this->deleteJson(route('api.v1.plan-items.destroy', [$data->organization->getKey(), $items->get(0)->getKey(), 'scope' => 'all']))->assertStatus(204);
        $this->assertCount(0, $this->starts($data->user->getKey()));
        // Deleted, not destroyed: all of them can be restored
        $this->assertSame(5, PlanItem::onlyTrashed()->count());
    }

    public function test_all_day_series(): void
    {
        $data = $this->createSeries('FREQ=YEARLY;COUNT=2', ['start' => '2026-03-02T00:00:00Z', 'end' => '2026-03-03T00:00:00Z', 'all_day' => true], 'America/New_York');

        $this->assertSame(['2026-03-02 00:00:00', '2027-03-02 00:00:00'], $this->starts($data->user->getKey()));
        $this->assertTrue(PlanItem::query()->orderByDesc('start')->firstOrFail()->all_day);
    }
}
