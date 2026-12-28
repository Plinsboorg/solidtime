<?php

declare(strict_types=1);

namespace App\Console\Commands\Plan;

use App\Service\Plan\PlanSeriesService;
use Illuminate\Console\Command;

class PlanExtendSeriesCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'plan:extend-series';

    /**
     * @var string
     */
    protected $description = 'Creates the next occurrences of recurring plan items that have no end.';

    public function handle(PlanSeriesService $seriesService): int
    {
        $created = $seriesService->extendOpenSeries();
        $this->info($created.' occurrence(s) created.');

        return self::SUCCESS;
    }
}
