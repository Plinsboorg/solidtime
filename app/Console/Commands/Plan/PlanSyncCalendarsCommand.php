<?php

declare(strict_types=1);

namespace App\Console\Commands\Plan;

use App\Jobs\SyncPlanCalendar;
use App\Models\PlanCalendar;
use Illuminate\Console\Command;

class PlanSyncCalendarsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'plan:sync-calendars
        { --sync : Run the import in this process instead of the queue }';

    /**
     * @var string
     */
    protected $description = 'Refreshes the plan calendars that are imported from iCal feeds.';

    public function handle(): int
    {
        $count = 0;
        PlanCalendar::query()
            ->where('source', '=', PlanCalendar::SOURCE_ICS)
            ->whereNotNull('ics_url')
            ->orderBy('id')
            ->each(function (PlanCalendar $calendar) use (&$count): void {
                if ($this->option('sync')) {
                    SyncPlanCalendar::dispatchSync($calendar);
                } else {
                    SyncPlanCalendar::dispatch($calendar);
                }
                $count++;
            });

        $this->info($count.' plan calendar(s) '.($this->option('sync') ? 'synchronized' : 'queued for synchronization').'.');

        return self::SUCCESS;
    }
}
