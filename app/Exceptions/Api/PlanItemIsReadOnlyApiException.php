<?php

declare(strict_types=1);

namespace App\Exceptions\Api;

class PlanItemIsReadOnlyApiException extends ApiException
{
    public const string KEY = 'plan_item_is_read_only';
}
