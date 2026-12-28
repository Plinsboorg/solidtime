<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Plan;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;

/**
 * @property Organization $organization Organization from model binding
 */
class PlanCalendarStoreRequest extends BaseFormRequest
{
    use PlanCalendarRules;

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return $this->calendarRules(true);
    }
}
