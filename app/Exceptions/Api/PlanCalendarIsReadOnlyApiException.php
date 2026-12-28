<?php

declare(strict_types=1);

namespace App\Exceptions\Api;

class PlanCalendarIsReadOnlyApiException extends ApiException
{
    public const string KEY = 'plan_calendar_is_read_only';
}
