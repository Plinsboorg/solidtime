<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Plan;

use App\Models\PlanCalendar;
use App\Models\PlanItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Korridor\LaravelModelValidationRules\Rules\ExistsEloquent;

trait PlanItemRules
{
    use PlanCategoryRules;

    /**
     * @return array<string, array<mixed>>
     */
    protected function itemRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return array_merge([
            // Title of the plan item
            'title' => [
                $required,
                'string',
                'min:1',
                'max:500',
            ],
            'description' => [
                'nullable',
                'string',
                'max:20000',
            ],
            // Place of the event (free text)
            'location' => [
                'nullable',
                'string',
                'max:1000',
            ],
            // Link that belongs to the event, for example the link of an online meeting
            'url' => [
                'nullable',
                'string',
                'max:2000',
                'url:http,https',
            ],
            // Start of the plan item (Format: "Y-m-d\TH:i:s\Z", UTC timezone, Example: "2000-02-22T14:58:59Z"). For all-day items: midnight (00:00:00Z) of the first day
            'start' => [
                $required,
                'date_format:Y-m-d\TH:i:s\Z',
            ],
            // End of the plan item (Format: "Y-m-d\TH:i:s\Z", UTC timezone). For all-day items: midnight (00:00:00Z) after the last day
            'end' => [
                $required,
                'date_format:Y-m-d\TH:i:s\Z',
                'after:start',
            ],
            // All-day items have no time of day; their start and end are dates that are the same in every timezone
            'all_day' => [
                'boolean',
            ],
            // "event" or "reminder" (a reminder is a note to yourself)
            'kind' => [
                'string',
                Rule::in([PlanItem::KIND_EVENT, PlanItem::KIND_REMINDER]),
            ],
            // Minutes before the start at which you want to be reminded, for example [10]
            'reminders' => [
                'nullable',
                'array',
                'max:5',
            ],
            'reminders.*' => [
                'integer',
                'min:0',
                'max:40320',
            ],
            // Recurrence rule (RFC 5545 RRULE) to repeat the item, for example "FREQ=WEEKLY;BYDAY=MO,WE" or "FREQ=DAILY;COUNT=5". The item is the first occurrence; every occurrence is a plan item of its own. null removes the recurrence from this occurrence on
            'rrule' => [
                'nullable',
                'string',
                'max:500',
            ],
            // ID of one of your local plan calendars
            'calendar_id' => [
                'nullable',
                'string',
                ExistsEloquent::make(PlanCalendar::class, null, function (Builder $builder): Builder {
                    /** @var Builder<PlanCalendar> $builder */
                    return $builder->whereBelongsTo($this->organization, 'organization')
                        ->where('user_id', '=', Auth::id())
                        ->where('source', '=', PlanCalendar::SOURCE_LOCAL);
                })->uuid(),
            ],
        ], $this->categoryRules());
    }
}
