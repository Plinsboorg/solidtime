<?php

declare(strict_types=1);

namespace App\Exceptions\Api;

use Override;

class PlanCalendarSyncFailedApiException extends ApiException
{
    public const string KEY = 'plan_calendar_sync_failed';

    public function __construct(private readonly string $reason)
    {
        parent::__construct();
    }

    #[Override]
    public function getTranslatedMessage(): string
    {
        return __('exceptions.api.'.$this->getKey(), ['reason' => $this->reason]);
    }
}
