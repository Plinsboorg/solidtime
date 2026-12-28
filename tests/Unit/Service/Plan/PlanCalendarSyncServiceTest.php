<?php

declare(strict_types=1);

namespace Tests\Unit\Service\Plan;

use App\Models\PlanCalendar;
use App\Models\PlanItem;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Service\Plan\IcsFeedFetcher;
use App\Service\Plan\IcsFetchException;
use App\Service\Plan\IcsParser;
use App\Service\Plan\PlanCalendarSyncService;
use App\Service\Plan\PlanService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(PlanCalendarSyncService::class)]
#[CoversClass(IcsParser::class)]
#[CoversClass(IcsFeedFetcher::class)]
class PlanCalendarSyncServiceTest extends TestCaseWithDatabase
{
    private PlanCalendarSyncService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('plan.ics.allow_private_hosts', true);
        Carbon::setTestNow(Carbon::parse('2026-01-05 08:00:00', 'UTC'));
        $this->service = app(PlanCalendarSyncService::class);
    }

    /**
     * @param  list<string>  $events
     */
    private function feed(array $events): string
    {
        $timezone = "BEGIN:VTIMEZONE\r\nTZID:Europe/Warsaw\r\nBEGIN:STANDARD\r\nDTSTART:19701025T030000\r\nRRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nTZNAME:CET\r\nEND:STANDARD\r\nBEGIN:DAYLIGHT\r\nDTSTART:19700329T020000\r\nRRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\nTZNAME:CEST\r\nEND:DAYLIGHT\r\nEND:VTIMEZONE\r\n";

        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\n".$timezone.implode('', array_map(
            fn (string $event): string => "BEGIN:VEVENT\r\n".str_replace("\n", "\r\n", trim($event))."\r\nEND:VEVENT\r\n",
            $events
        ))."END:VCALENDAR\r\n";
    }

    private function calendar(): PlanCalendar
    {
        $data = $this->createUserWithPermission();

        return PlanCalendar::factory()->forMember($data->member)->ics()->create();
    }

    public function test_imports_single_all_day_and_timezone_events(): void
    {
        $calendar = $this->calendar();
        Http::fake(['*' => Http::response($this->feed([
            "UID:single\nSUMMARY:Call\nDESCRIPTION:Agenda\\nLine two\nDTSTART;TZID=Europe/Warsaw:20260105T100000\nDTEND;TZID=Europe/Warsaw:20260105T113000\nX-GOOGLE-CONFERENCE:https://meet.google.com/abc-defg-hij",
            "UID:allday\nSUMMARY:Holiday\nDTSTART;VALUE=DATE:20260106\nDTEND;VALUE=DATE:20260108",
            "UID:notitle\nDTSTART:20260107T120000Z",
            "UID:cancelled\nSUMMARY:Cancelled\nSTATUS:CANCELLED\nDTSTART:20260107T120000Z\nDTEND:20260107T130000Z",
        ]))]);

        $result = $this->service->sync($calendar);

        $this->assertSame(['created' => 3, 'updated' => 0, 'deleted' => 0, 'not_modified' => false], $result);
        $single = PlanItem::query()->where('external_uid', 'single')->firstOrFail();
        $this->assertSame('Call', $single->title);
        $this->assertSame("Agenda\nLine two", $single->description);
        $this->assertSame('2026-01-05 09:00:00', $single->start->toDateTimeString());
        $this->assertSame('2026-01-05 10:30:00', $single->end->toDateTimeString());
        $this->assertFalse($single->all_day);
        $this->assertSame('https://meet.google.com/abc-defg-hij', $single->url);
        $this->assertSame('', $single->external_recurrence_id);
        $this->assertSame($calendar->user_id, $single->user_id);
        $allDay = PlanItem::query()->where('external_uid', 'allday')->firstOrFail();
        $this->assertTrue($allDay->all_day);
        $this->assertSame('2026-01-06 00:00:00', $allDay->start->toDateTimeString());
        $this->assertSame('2026-01-08 00:00:00', $allDay->end->toDateTimeString());
        $noTitle = PlanItem::query()->where('external_uid', 'notitle')->firstOrFail();
        $this->assertSame('(No title)', $noTitle->title);
        $this->assertSame('2026-01-07 12:15:00', $noTitle->end->toDateTimeString());
        $this->assertSame('ok', $calendar->refresh()->last_sync_status);
    }

    public function test_expands_recurring_events_with_exceptions(): void
    {
        $calendar = $this->calendar();
        Http::fake(['*' => Http::response($this->feed([
            "UID:weekly\nSUMMARY:Standup\nDTSTART;TZID=Europe/Warsaw:20260105T090000\nDTEND;TZID=Europe/Warsaw:20260105T091500\nRRULE:FREQ=WEEKLY;COUNT=4\nEXDATE;TZID=Europe/Warsaw:20260112T090000",
            "UID:weekly\nSUMMARY:Standup (moved)\nRECURRENCE-ID;TZID=Europe/Warsaw:20260119T090000\nDTSTART;TZID=Europe/Warsaw:20260119T140000\nDTEND;TZID=Europe/Warsaw:20260119T141500",
        ]))]);

        $this->service->sync($calendar);

        $items = PlanItem::query()->where('external_uid', 'weekly')->orderBy('start')->get();
        $this->assertSame(
            ['2026-01-05 08:00:00', '2026-01-19 13:00:00', '2026-01-26 08:00:00'],
            $items->map(fn (PlanItem $item): string => $item->start->toDateTimeString())->all()
        );
        $this->assertSame('Standup (moved)', $items->get(1)->title);
        $this->assertCount(3, $items->pluck('external_recurrence_id')->unique());
    }

    public function test_sync_is_idempotent_and_keeps_category_reminders_and_links(): void
    {
        $calendar = $this->calendar();
        $project = Project::factory()->forOrganization($calendar->organization)->create();
        $original = $this->feed(["UID:a\nSUMMARY:Call\nDTSTART:20260105T100000Z\nDTEND:20260105T110000Z"]);
        $renamed = $this->feed(["UID:a\nSUMMARY:Call (renamed)\nDTSTART:20260105T120000Z\nDTEND:20260105T130000Z"]);
        Http::fake(['*' => Http::sequence()->push($original)->push($original)->push($renamed)]);
        $this->service->sync($calendar);
        $item = PlanItem::query()->where('external_uid', 'a')->firstOrFail();
        $item->project_id = $project->getKey();
        $item->category_is_custom = true;
        $item->reminders = [10];
        $item->save();
        $timeEntry = TimeEntry::factory()->forOrganization($calendar->organization)->create();
        app(PlanService::class)->link($item, $timeEntry);

        $second = $this->service->sync($calendar, true);
        $third = $this->service->sync($calendar->refresh(), true);

        $this->assertSame(['created' => 0, 'updated' => 0, 'deleted' => 0, 'not_modified' => false], $second);
        $this->assertSame(['created' => 0, 'updated' => 1, 'deleted' => 0, 'not_modified' => false], $third);
        $this->assertSame(1, PlanItem::query()->count());
        $item->refresh();
        $this->assertSame('Call (renamed)', $item->title);
        $this->assertSame('2026-01-05 12:00:00', $item->start->toDateTimeString());
        $this->assertSame($project->getKey(), $item->project_id);
        $this->assertSame([10], $item->reminders);
        $this->assertSame(1, $item->timeEntries()->count());
    }

    public function test_deleted_events_are_soft_deleted_and_restored_with_their_category_when_they_return(): void
    {
        $calendar = $this->calendar();
        $project = Project::factory()->forOrganization($calendar->organization)->create();
        $feedWith = $this->feed([
            "UID:a\nSUMMARY:A\nDTSTART:20260105T100000Z\nDTEND:20260105T110000Z",
            "UID:b\nSUMMARY:B\nDTSTART:20260106T100000Z\nDTEND:20260106T110000Z",
        ]);
        $feedWithout = $this->feed([
            "UID:a\nSUMMARY:A\nDTSTART:20260105T100000Z\nDTEND:20260105T110000Z",
        ]);
        Http::fake(['*' => Http::sequence()->push($feedWith)->push($feedWithout)->push($feedWith)]);

        $this->service->sync($calendar, true);
        PlanItem::query()->where('external_uid', 'b')->update(['project_id' => $project->getKey()]);
        $removed = $this->service->sync($calendar, true);
        $this->assertSoftDeleted(PlanItem::withTrashed()->where('external_uid', 'b')->firstOrFail());
        $returned = $this->service->sync($calendar, true);

        $this->assertSame(1, $removed['deleted']);
        $this->assertSame(1, $returned['updated']);
        $b = PlanItem::query()->where('external_uid', 'b')->firstOrFail();
        $this->assertSame($project->getKey(), $b->project_id);
        $this->assertSame(2, PlanItem::withTrashed()->count());
    }

    public function test_items_outside_the_window_are_kept_as_history(): void
    {
        $calendar = $this->calendar();
        $old = PlanItem::factory()->forCalendar($calendar)->external('old')->between(Carbon::parse('2025-01-05 10:00'), Carbon::parse('2025-01-05 11:00'))->create();
        Http::fake(['*' => Http::response($this->feed([
            "UID:a\nSUMMARY:A\nDTSTART:20260105T100000Z\nDTEND:20260105T110000Z",
        ]))]);

        $this->service->sync($calendar, true);

        $this->assertNotSoftDeleted($old);
    }

    public function test_new_items_get_default_category_of_calendar(): void
    {
        $calendar = $this->calendar();
        $project = Project::factory()->forOrganization($calendar->organization)->create();
        $calendar->project_id = $project->getKey();
        $calendar->billable = true;
        $calendar->save();
        Http::fake(['*' => Http::response($this->feed([
            "UID:a\nSUMMARY:A\nDTSTART:20260105T100000Z\nDTEND:20260105T110000Z",
        ]))]);

        $this->service->sync($calendar, true);

        $item = PlanItem::query()->firstOrFail();
        $this->assertSame($project->getKey(), $item->project_id);
        $this->assertTrue($item->billable);
        $this->assertFalse($item->category_is_custom);
    }

    public function test_uses_conditional_requests_and_skips_unchanged_feeds(): void
    {
        $calendar = $this->calendar();
        Http::fake(['*' => Http::sequence()
            ->push($this->feed(["UID:a\nSUMMARY:A\nDTSTART:20260105T100000Z\nDTEND:20260105T110000Z"]), 200, ['ETag' => '"v1"'])
            ->push('', 304)]);

        $this->service->sync($calendar);
        $result = $this->service->sync($calendar);

        $this->assertTrue($result['not_modified']);
        $this->assertSame(1, PlanItem::query()->count());
        Http::assertSent(fn (Request $request): bool => $request->header('If-None-Match') === ['"v1"']);
    }

    public function test_failed_sync_keeps_existing_items_and_stores_the_error(): void
    {
        $calendar = $this->calendar();
        $item = PlanItem::factory()->forCalendar($calendar)->external('a')->between(Carbon::parse('2026-01-05 10:00'), Carbon::parse('2026-01-05 11:00'))->create();
        Http::fake(['*' => Http::response('Service unavailable', 503)]);

        try {
            $this->service->sync($calendar, true);
            $this->fail('Expected exception');
        } catch (IcsFetchException $exception) {
            $this->assertStringContainsString('503', $exception->getMessage());
        }

        $this->assertNotSoftDeleted($item);
        $this->assertSame('error', $calendar->refresh()->last_sync_status);
    }

    public function test_private_addresses_are_refused(): void
    {
        Config::set('plan.ics.allow_private_hosts', false);
        $fetcher = app(IcsFeedFetcher::class);

        foreach (['127.0.0.1', '10.14.88.90', '192.168.1.1', '169.254.169.254', '::1', '::ffff:10.0.0.1', 'fd00::1'] as $address) {
            $this->assertFalse($fetcher->isPublicAddress($address), $address);
        }
        $this->assertTrue($fetcher->isPublicAddress('8.8.8.8'));
        $this->expectException(IcsFetchException::class);
        $fetcher->assertHostIsAllowed('10.14.88.90');
    }
}
