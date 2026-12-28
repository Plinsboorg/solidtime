<?php

declare(strict_types=1);

namespace App\Service\Plan;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use DateTimeZone;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\ParseException;
use Sabre\VObject\Property\ICalendar\DateTime as ICalDateTime;
use Sabre\VObject\Property\ICalendar\Duration;
use Sabre\VObject\Reader;
use Throwable;

/**
 * Turns an iCal feed into a flat list of occurrences inside a time window.
 * Recurring events (RRULE, EXDATE, changed single occurrences) are expanded by sabre/vobject.
 */
class IcsParser
{
    /**
     * @return list<array{uid: string, recurrence_id: string, title: string, description: string|null, location: string|null, url: string|null, start: CarbonImmutable, end: CarbonImmutable, all_day: bool, hash: string}>
     *
     * @throws IcsFetchException
     */
    public function parse(string $ics, DateTimeInterface $windowStart, DateTimeInterface $windowEnd): array
    {
        try {
            $calendar = Reader::read($ics, Reader::OPTION_FORGIVING | Reader::OPTION_IGNORE_INVALID_LINES);
        } catch (ParseException) {
            throw new IcsFetchException('The calendar feed could not be read (invalid iCal data).');
        }
        if (! $calendar instanceof VCalendar) {
            throw new IcsFetchException('The calendar feed could not be read (not a calendar).');
        }

        try {
            $expanded = $calendar->expand($windowStart, $windowEnd, new DateTimeZone('UTC'));
        } catch (Throwable) {
            throw new IcsFetchException('The calendar feed could not be read (invalid recurring event).');
        }

        $occurrences = [];
        /** @var VEvent $event */
        foreach ($expanded->select('VEVENT') as $event) {
            $occurrence = $this->parseEvent($event);
            if ($occurrence !== null) {
                // A feed can contain the same occurrence twice, the last one wins
                $occurrences[$occurrence['uid'].'|'.$occurrence['recurrence_id']] = $occurrence;
            }
        }

        // Help the garbage collector, the object graph of sabre/vobject is circular
        $calendar->destroy();
        $expanded->destroy();

        return array_values($occurrences);
    }

    /**
     * @return array{uid: string, recurrence_id: string, title: string, description: string|null, location: string|null, url: string|null, start: CarbonImmutable, end: CarbonImmutable, all_day: bool, hash: string}|null
     */
    private function parseEvent(VEvent $event): ?array
    {
        $dtStart = $event->select('DTSTART')[0] ?? null;
        if (! $dtStart instanceof ICalDateTime || ! isset($event->UID)) {
            return null;
        }
        if (isset($event->STATUS) && strtoupper((string) $event->STATUS) === 'CANCELLED') {
            return null;
        }

        $utc = new DateTimeZone('UTC');
        $allDay = ! $dtStart->hasTime();
        try {
            if ($allDay) {
                $start = CarbonImmutable::parse($dtStart->getDateTime()->format('Y-m-d'), 'UTC');
                $dtEnd = $event->select('DTEND')[0] ?? null;
                $end = $dtEnd instanceof ICalDateTime
                    ? CarbonImmutable::parse($dtEnd->getDateTime()->format('Y-m-d'), 'UTC')
                    : $start->addDay();
                if ($end->lessThanOrEqualTo($start)) {
                    $end = $start->addDay();
                }
            } else {
                $start = CarbonImmutable::instance($dtStart->getDateTime($utc))->setTimezone('UTC');
                $dtEnd = $event->select('DTEND')[0] ?? null;
                if ($dtEnd instanceof ICalDateTime) {
                    $end = CarbonImmutable::instance($dtEnd->getDateTime($utc))->setTimezone('UTC');
                } elseif (isset($event->DURATION)) {
                    /** @var Duration $duration */
                    $duration = $event->DURATION;
                    $end = $start->add($duration->getDateInterval());
                } else {
                    $end = $start;
                }
                if ($end->lessThanOrEqualTo($start)) {
                    // Events without a length still need a box in the calendar
                    $end = $start->addMinutes(15);
                }
            }
        } catch (Throwable) {
            return null;
        }
        $start = $start->startOfSecond();
        $end = $end->startOfSecond();

        $recurrenceId = '';
        if (isset($event->{'RECURRENCE-ID'})) {
            $recurrenceId = substr((string) $event->{'RECURRENCE-ID'}, 0, 64);
        }

        $title = $this->text($event, 'SUMMARY', 500) ?? '(No title)';
        $description = $this->text($event, 'DESCRIPTION', 20000);
        $location = $this->text($event, 'LOCATION', 1000);
        $url = $this->url($event);

        $uid = substr((string) $event->UID, 0, 1000);

        return [
            'uid' => $uid,
            'recurrence_id' => $recurrenceId,
            'title' => $title,
            'description' => $description,
            'location' => $location,
            'url' => $url,
            'start' => $start,
            'end' => $end,
            'all_day' => $allDay,
            'hash' => hash('sha256', json_encode([
                $title, $description, $location, $url, $start->toIso8601ZuluString(), $end->toIso8601ZuluString(), $allDay,
            ], JSON_THROW_ON_ERROR)),
        ];
    }

    private function text(VEvent $event, string $property, int $maxLength): ?string
    {
        if (! isset($event->{$property})) {
            return null;
        }
        $value = trim((string) $event->{$property});
        // Strip characters that PostgreSQL can not store
        $value = str_replace("\0", '', $value);
        if ($value === '') {
            return null;
        }

        return mb_substr($value, 0, $maxLength);
    }

    /**
     * The link of the event. Google and Microsoft put the link of the online meeting in their own properties.
     */
    private function url(VEvent $event): ?string
    {
        foreach (['URL', 'X-GOOGLE-CONFERENCE', 'X-MICROSOFT-SKYPETEAMSMEETINGURL', 'X-MICROSOFT-ONLINEMEETINGEXTERNALLINK'] as $property) {
            $value = $this->text($event, $property, 2000);
            if ($value !== null && preg_match('~^https?://~i', $value) === 1) {
                return $value;
            }
        }

        return null;
    }
}
