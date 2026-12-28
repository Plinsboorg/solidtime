<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Member;
use App\Models\Organization;
use App\Models\PlanCalendar;
use App\Models\PlanItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<PlanItem>
 */
class PlanItemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $start = Carbon::instance($this->faker->dateTimeBetween('-1 week', '+1 week'))->utc()->startOfHour();

        return [
            'title' => $this->faker->sentence(3),
            'description' => null,
            'start' => $start,
            'end' => $start->copy()->addHour(),
            'all_day' => false,
            'kind' => PlanItem::KIND_EVENT,
            'tags' => [],
            'billable' => false,
            'user_id' => User::factory(),
            'organization_id' => Organization::factory(),
            'calendar_id' => null,
        ];
    }

    public function forMember(Member $member): self
    {
        return $this->state(fn (array $attributes): array => [
            'user_id' => $member->user_id,
            'organization_id' => $member->organization_id,
        ]);
    }

    public function forCalendar(PlanCalendar $calendar): self
    {
        return $this->state(fn (array $attributes): array => [
            'calendar_id' => $calendar->getKey(),
            'user_id' => $calendar->user_id,
            'organization_id' => $calendar->organization_id,
        ]);
    }

    public function between(Carbon $start, Carbon $end): self
    {
        return $this->state(fn (array $attributes): array => [
            'start' => $start,
            'end' => $end,
        ]);
    }

    public function external(string $uid = 'uid-1', string $recurrenceId = ''): self
    {
        return $this->state(fn (array $attributes): array => [
            'external_uid' => $uid,
            'external_recurrence_id' => $recurrenceId,
        ]);
    }
}
