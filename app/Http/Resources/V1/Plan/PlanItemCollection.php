<?php

declare(strict_types=1);

namespace App\Http\Resources\V1\Plan;

use Illuminate\Http\Resources\Json\ResourceCollection;

class PlanItemCollection extends ResourceCollection
{
    /**
     * The resource that this resource collects.
     *
     * @var string
     */
    public $collects = PlanItemResource::class;
}
