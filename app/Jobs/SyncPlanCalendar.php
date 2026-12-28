<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\PlanCalendar;
use App\Service\Plan\IcsFetchException;
use App\Service\Plan\PlanCalendarSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SyncPlanCalendar implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 600;

    /**
     * Delete the job if its models no longer exist.
     */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public PlanCalendar $calendar) {}

    public function uniqueId(): string
    {
        return $this->calendar->getKey();
    }

    public function handle(PlanCalendarSyncService $syncService): void
    {
        try {
            $syncService->sync($this->calendar);
        } catch (IcsFetchException) {
            // The error is stored on the calendar and shown to its owner
        }
    }
}
