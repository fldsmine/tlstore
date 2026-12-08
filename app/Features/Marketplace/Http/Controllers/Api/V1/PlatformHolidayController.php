<?php

declare(strict_types=1);

namespace App\Features\Marketplace\Http\Controllers\Api\V1;

use App\Application\Holidays\HolidayCalendar;
use Illuminate\Http\JsonResponse;

/**
 * Is the platform closed for tasks today, and what does a member read?
 *
 * The listings screen shows the catalog all day; this endpoint is what turns a
 * tap on "Start" into the holiday dialog instead of a claim. It always answers
 * 200 with `active: false` when the day is a normal working day.
 */
final class PlatformHolidayController
{
    public function show(HolidayCalendar $calendar): JsonResponse
    {
        return response()->json(['data' => $calendar->status()]);
    }
}
