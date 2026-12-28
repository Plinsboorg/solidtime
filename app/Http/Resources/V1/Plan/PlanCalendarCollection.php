<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Plan;

use Illuminate\Http\Resources\Json\ResourceCollection;

class PlanCalendarCollection extends ResourceCollection
{
    /**
     * The resource that this resource collects.
     *
     * @var string
     */
    public $collects = PlanCalendarResource::class;
}
