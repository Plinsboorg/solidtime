<?php

declare(strict_types=1);

namespace App\Service\Plan;

use App\Models\PlanItem;
use App\Service\TimezoneService;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Sabre\VObject\Recur\RRuleIterator;
use Throwable;

/**
 * Recurring local plan items.
 *
 * A series is stored as one row per occurrence. Occurrences are generated up to a horizon; series without an end
 * are extended by the scheduler (plan:extend-series). Timed series repeat at the same local time of their owner,
 * also across daylight saving changes.
 */
class PlanSeriesService
{
    public const string SCOPE_THIS = 'this';

    public const string SCOPE_FOLLOWING = 'following';

    public const string SCOPE_ALL = 'all';

    private const array COPIED_FIELDS = ['title', 'description', 'location', 'url', 'kind', 'reminders', 'calendar_id', 'project_id', 'task_id', 'tags', 'billable', 'category_is_custom', 'all_day'];

    public function __construct(private readonly TimezoneService $timezoneService) {}

    /**
     * Normalizes a recurrence rule and checks that it can be expanded.
     *
     * @throws InvalidArgumentException
     */
    public function normalizeRule(string $rule): string
    {
        $rule = strtoupper(trim($rule));
        if (str_starts_with($rule, 'RRULE:')) {
            $rule = substr($rule, 6);
        }
        if ($rule === '' || ! str_contains($rule, 'FREQ=')) {
            throw new InvalidArgumentException('The recurrence rule needs a FREQ part, for example "FREQ=WEEKLY".');
        }
        if (preg_match('/FREQ=(SECONDLY|MINUTELY|HOURLY)/', $rule) === 1) {
            throw new InvalidArgumentException('Plan items can repeat daily, weekly, monthly or yearly.');
        }
        try {
            new RRuleIterator($rule, new DateTimeImmutable('2026-01-01T00:00:00', new DateTimeZone('UTC')));
        } catch (Throwable $exception) {
            throw new InvalidArgumentException('The recurrence rule is not valid: '.$exception->getMessage());
        }

        return $rule;
    }

    public function hasEnd(string $rule): bool
    {
        return preg_match('/(^|;)(COUNT|UNTIL)=/', $rule) === 1;
    }

    /**
     * Turns a single plan item into the first occurrence of a series and creates the following occurrences.
     *
     * @return int number of occurrences that were created in addition to the given item
     */
    public function startSeries(PlanItem $item, string $rule): int
    {
        $item->series_id = (string) Str::uuid();
        $item->rrule = $rule;
        $item->series_original_start = $item->start->copy();
        $item->save();

        return $this->generate($item, $rule, $item->series_id, $this->horizon());
    }

    /**
     * Creates the occurrences of the rule after the given occurrence, up to the horizon.
     * The given occurrence is the template: its fields are copied, its scheduled start is the anchor of the rule.
     */
    public function generate(PlanItem $template, string $rule, string $seriesId, CarbonImmutable $horizon): int
    {
        $template->loadMissing('user');
        $timezone = $template->all_day ? new DateTimeZone('UTC') : $this->timezoneService->getTimezoneFromUser($template->user);
        $anchorUtc = CarbonImmutable::instance($template->series_original_start ?? $template->start)->setTimezone('UTC');
        $anchor = new DateTimeImmutable($anchorUtc->setTimezone($timezone)->format('Y-m-d\TH:i:s'), $timezone);
        $durationSeconds = (int) $template->start->diffInSeconds($template->end);
        // A moved occurrence keeps its distance to the scheduled start
        $offsetSeconds = (int) CarbonImmutable::instance($template->series_original_start ?? $template->start)->diffInSeconds($template->start);

        $limit = (int) config('plan.series.max_occurrences');
        $iterator = new RRuleIterator($rule, $anchor);
        $rows = [];
        $now = Carbon::now();
        $first = true;
        while ($iterator->valid() && count($rows) < $limit) {
            $occurrence = $iterator->current();
            $iterator->next();
            if ($first) {
                // The anchor itself is the template
                $first = false;

                continue;
            }
            if ($occurrence === null) {
                break;
            }
            $scheduled = CarbonImmutable::instance($occurrence)->setTimezone('UTC');
            if ($scheduled->greaterThan($horizon)) {
                break;
            }
            $start = $scheduled->addSeconds($offsetSeconds);
            $row = [
                'id' => (string) Str::uuid(),
                'user_id' => $template->user_id,
                'organization_id' => $template->organization_id,
                'start' => $start->toDateTimeString(),
                'end' => $start->addSeconds($durationSeconds)->toDateTimeString(),
                'series_id' => $seriesId,
                'rrule' => $rule,
                'series_original_start' => $scheduled->toDateTimeString(),
                'created_at' => $now,
                'updated_at' => $now,
            ];
            foreach (self::COPIED_FIELDS as $field) {
                $value = $template->getAttribute($field);
                $row[$field] = is_array($value) ? json_encode($value) : $value;
            }
            $rows[] = $row;
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('plan_items')->insert($chunk);
        }

        return count($rows);
    }

    /**
     * The other occurrences of the series of the item that a change with the given scope applies to.
     *
     * @return Builder<PlanItem>
     */
    private function others(PlanItem $item, string $scope): Builder
    {
        return PlanItem::query()
            ->where('series_id', '=', $item->series_id)
            ->where('user_id', '=', $item->user_id)
            ->where('id', '!=', $item->getKey())
            ->when($scope === self::SCOPE_FOLLOWING, function (Builder $builder) use ($item): void {
                $builder->where('series_original_start', '>=', $item->series_original_start ?? $item->start);
            });
    }

    /**
     * Applies the change that was made to one occurrence (already saved) to the other occurrences of the scope:
     * fields are copied, a changed time is applied as the same shift and length.
     * A series can have hundreds of occurrences, so this is one statement; the history records the change
     * on the occurrence that was edited.
     *
     * @param  array<string, mixed>  $changedFields  the changed attributes of the edited occurrence
     */
    public function propagate(PlanItem $item, string $scope, array $changedFields, int $shiftSeconds, ?int $durationSeconds): int
    {
        if ($item->series_id === null || $scope === self::SCOPE_THIS) {
            return 0;
        }
        /** @var list<string> $ids */
        $ids = $this->others($item, $scope)->pluck('id')->all();
        if ($ids === []) {
            return 0;
        }

        $update = [];
        foreach ($changedFields as $field => $value) {
            $update[$field] = is_array($value) ? json_encode($value) : $value;
        }
        if ($update !== []) {
            $update['updated_at'] = Carbon::now();
            DB::table('plan_items')->whereIn('id', $ids)->update($update);
        }

        if ($shiftSeconds !== 0 || $durationSeconds !== null) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            // Both expressions read the old start of the row
            $endSql = $durationSeconds !== null
                ? '"start" + make_interval(secs => ?)'
                : '"end" + make_interval(secs => ?)';
            DB::update(
                'update plan_items set "end" = '.$endSql.', "start" = "start" + make_interval(secs => ?), updated_at = ? where id in ('.$placeholders.')',
                array_merge([
                    $durationSeconds !== null ? $shiftSeconds + $durationSeconds : $shiftSeconds,
                    $shiftSeconds,
                    Carbon::now(),
                ], $ids)
            );
        }

        return count($ids);
    }

    /**
     * Changes or removes the rule from the given occurrence onward: the later occurrences are replaced.
     * Later occurrences that already have tracked time are kept as single items, so no link is lost.
     */
    public function changeRule(PlanItem $item, ?string $rule): void
    {
        DB::transaction(function () use ($item, $rule): void {
            if ($item->series_id !== null) {
                $anchor = $item->series_original_start ?? $item->start;
                $later = PlanItem::withTrashed()
                    ->where('series_id', '=', $item->series_id)
                    ->where('user_id', '=', $item->user_id)
                    ->where('series_original_start', '>', $anchor);
                (clone $later)->whereHas('timeEntries')->toBase()->update([
                    'series_id' => null,
                    'rrule' => null,
                    'series_original_start' => null,
                ]);
                (clone $later)->whereDoesntHave('timeEntries')->forceDelete();
                // The earlier occurrences are a finished series of their own now
                PlanItem::withTrashed()
                    ->where('series_id', '=', $item->series_id)
                    ->where('user_id', '=', $item->user_id)
                    ->where('series_original_start', '<', $anchor)
                    ->update(['rrule' => null]);
            }

            if ($rule === null) {
                $item->series_id = null;
                $item->rrule = null;
                $item->series_original_start = null;
                $item->save();

                return;
            }

            $item->series_original_start = $item->start->copy();
            $item->save();
            $this->startSeries($item, $rule);
        });
    }

    /**
     * Deletes the occurrences of the scope (soft delete, like single items, so they can be restored).
     */
    public function delete(PlanItem $item, string $scope): int
    {
        $count = 0;
        if ($item->series_id !== null && $scope !== self::SCOPE_THIS) {
            $now = Carbon::now();
            $count = $this->others($item, $scope)->toBase()->update(['deleted_at' => $now, 'updated_at' => $now]);
        }
        $item->delete();

        return $count + 1;
    }

    /**
     * Series without an end are generated up to the horizon; this moves them forward.
     *
     * @return int number of created occurrences
     */
    public function extendOpenSeries(): int
    {
        $horizon = $this->horizon();
        $created = 0;

        $seriesIds = PlanItem::withTrashed()
            ->whereNotNull('series_id')
            ->whereNotNull('rrule')
            ->groupBy('series_id')
            ->havingRaw('max(series_original_start) < ?', [$horizon->subDays(30)->toDateTimeString()])
            ->pluck('series_id');

        foreach ($seriesIds as $seriesId) {
            /** @var PlanItem|null $last */
            $last = PlanItem::withTrashed()
                ->where('series_id', '=', $seriesId)
                ->whereNotNull('rrule')
                ->orderByDesc('series_original_start')
                ->with('user')
                ->first();
            if ($last === null || $last->rrule === null || $this->hasEnd($last->rrule)) {
                continue;
            }
            try {
                $created += $this->generate($last, $last->rrule, (string) $seriesId, $horizon);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $created;
    }

    public function horizon(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->addDays((int) config('plan.series.horizon_days'));
    }
}
