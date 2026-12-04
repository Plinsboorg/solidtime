<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Plan;

use App\Models\PlanCalendar;
use App\Rules\ColorRule;
use Illuminate\Validation\Rule;

trait PlanCalendarRules
{
    use PlanCategoryRules;

    /**
     * @return array<string, array<mixed>>
     */
    protected function calendarRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        $rules = [
            'name' => [
                $required,
                'string',
                'min:1',
                'max:255',
            ],
            // Color as hex code, for example "#4caf50"
            'color' => [
                $required,
                'string',
                'max:16',
                new ColorRule,
            ],
            // Whether the items of the calendar are shown
            'is_visible' => [
                'boolean',
            ],
            // Address of the iCal feed (only for calendars with the source "ics"). Use the private/secret iCal address of the calendar
            'ics_url' => [
                $creating ? 'required_if:source,'.PlanCalendar::SOURCE_ICS : 'sometimes',
                'nullable',
                'string',
                'max:4000',
                'url:http,https,webcal',
            ],
        ];
        if ($creating) {
            // "local" (edited here) or "ics" (read-only import of an iCal feed)
            $rules['source'] = [
                'string',
                Rule::in([PlanCalendar::SOURCE_LOCAL, PlanCalendar::SOURCE_ICS]),
            ];
        }

        return array_merge($rules, $this->categoryRules());
    }
}
