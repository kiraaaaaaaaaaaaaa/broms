<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class HolidayService
{
    public function getPhilippineHolidays(int $year): array
    {
        return Cache::remember(
            "nager.ph.holidays.{$year}",
            now()->addDays(30),
            function () use ($year) {

                $response = Http::acceptJson()
                    ->timeout(15)
                    ->retry(2, 500)
                    ->get(
                        "https://nagerholidays.com/api/v4/Holidays/PH/{$year}"
                    );

                $response->throw();

                $holidays = $response->json();

                if (!is_array($holidays)) {
                    throw new RuntimeException(
                        'Invalid Nager.Date API response.'
                    );
                }

                return collect($holidays)
                    ->map(function ($holiday) {
                        return [
                            'date' => $holiday['date'] ?? null,
                            'name' => $holiday['name'] ?? 'Holiday',
                            'countryCode' => $holiday['countryCode'] ?? 'PH',
                            'nationalHoliday' => $holiday['nationalHoliday'] ?? false,
                            'subdivisionCodes' => $holiday['subdivisionCodes'] ?? [],
                            'holidayTypes' => $holiday['holidayTypes'] ?? [],
                        ];
                    })
                    ->filter(fn ($holiday) => !empty($holiday['date']))
                    ->values()
                    ->all();
            }
        );
    }
}