<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Plan;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use Closure;
use Illuminate\Support\Carbon;

/**
 * @property Organization $organization Organization from model binding
 */
class PlanRangeRequest extends BaseFormRequest
{
    public const int MAX_RANGE_DAYS = 400;

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [
            // Return the deleted plan items of the range instead of the existing ones
            'deleted' => [
                'string',
                'in:true,false',
            ],
            // Start of the range (Format: "Y-m-d\TH:i:s\Z", UTC timezone). Convert the user's local day boundary to UTC first
            'start' => [
                'required',
                'date_format:Y-m-d\TH:i:s\Z',
            ],
            // End of the range, exclusive (Format: "Y-m-d\TH:i:s\Z", UTC timezone)
            'end' => [
                'required',
                'date_format:Y-m-d\TH:i:s\Z',
                'after:start',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $start = $this->input('start');
                    if (! is_string($start) || ! is_string($value)) {
                        return;
                    }
                    try {
                        $days = Carbon::parse($start)->diffInDays(Carbon::parse($value));
                    } catch (\Throwable) {
                        return;
                    }
                    if ($days > self::MAX_RANGE_DAYS) {
                        $fail('The range can not be longer than '.self::MAX_RANGE_DAYS.' days.');
                    }
                },
            ],
        ];
    }

    public function getStart(): Carbon
    {
        return Carbon::parse((string) $this->input('start'))->utc();
    }

    public function getEnd(): Carbon
    {
        return Carbon::parse((string) $this->input('end'))->utc();
    }
}
