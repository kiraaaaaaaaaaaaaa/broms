<?php

namespace App\Services;


use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Sabre\VObject\Reader;

class HolidayService
{
    private const CALENDAR_URL =
        'https://calendar.google.com/calendar/ical/en.philippines%23holiday%40group.v.calendar.google.com/public/basic.ics';

    public function getPhilippineHolidays(int $year): array
    {
        return Cache::remember(
            "google.ph.holidays.{$year}",
            now()->addDays(7),
            function () use ($year) {

                $response = Http::timeout(20)
                    ->retry(2, 500)
                    ->get(self::CALENDAR_URL);

                $response->throw();

                $calendar = Reader::read($response->body());

                $holidays = [];

                foreach ($calendar->VEVENT as $event) {

                    if (!isset($event->DTSTART)) {
                        continue;
                    }

                    $date = $event->DTSTART
                        ->getDateTime()
                        ->format('Y-m-d');

                    if ((int) substr($date, 0, 4) !== $year) {
                        continue;
                    }

                    $holidays[] = [
                        'date' => $date,
                        'name' => (string) $event->SUMMARY,
                        'countryCode' => 'PH',
                        'nationalHoliday' => true,
                        'holidayTypes' => ['Public Holiday'],
                    ];
                }

                return $holidays;
            }
        );
    }
}
