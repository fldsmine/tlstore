<?php

declare(strict_types=1);

namespace App\Features\Admin\Http\Controllers\Web;

use App\Application\Holidays\HolidayCalendar;
use App\Application\Holidays\HolidayCatalog;
use App\Features\Admin\Support\AdminAuditLogger;
use App\Features\Admin\Support\AdminPermissions;
use App\Models\Holiday;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Admin console → Public holidays.
 *
 * The page owns the *days* — weekly breaks, one-off days and days that come
 * round every year — while the wording, the resume time and the master switch
 * stay in System settings (`holidays.*`), because they are copy, not records.
 * Both halves meet in the preview at the top: the same string the app shows.
 *
 * Every write here is a plain form post and a redirect, so the page works with
 * no JavaScript; only the add/edit form's field switcher is scripted.
 */
final class HolidayAdminController
{
    private const AREA = 'holidays';

    public function index(Request $request, HolidayCalendar $calendar): View
    {
        $this->authorizeAccess();

        $holidays = Holiday::query()->inDisplayOrder()->get();
        $editing = $request->filled('edit')
            ? Holiday::query()->find((int) $request->query('edit'))
            : null;

        return view('admin.holidays.index', [
            'title' => 'Public holidays',
            'holidays' => $holidays,
            'weekly' => $holidays->filter(static fn (Holiday $holiday): bool => $holiday->kind() === Holiday::KIND_WEEKLY)->values(),
            'dated' => $holidays->reject(static fn (Holiday $holiday): bool => $holiday->kind() === Holiday::KIND_WEEKLY)->values(),
            'editing' => $editing,
            'status' => $calendar->status(),
            'break' => [
                'enabled' => $calendar->enabled(),
                'title' => $calendar->title(),
                'resume_time' => $calendar->resumeTime(),
                'template' => $calendar->messageTemplate(),
            ],
            'settingsUrl' => route('admin.settings.index', ['tab' => 'holidays']),
            'importYear' => (int) now()->year,
            'nextHoliday' => $this->nextHoliday($holidays, $calendar),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeAccess();

        $data = $this->validatePayload($request);

        $holiday = Holiday::query()->create($this->attributes($data));

        $this->audit()->log('holiday.created', $holiday, null, $this->snapshot($holiday));

        return $this->back('“'.$holiday->name.'” added. It now applies: '.$holiday->repeatLabel().'.');
    }

    public function update(Request $request, Holiday $holiday): RedirectResponse
    {
        $this->authorizeAccess();

        $data = $this->validatePayload($request);
        $before = $this->snapshot($holiday);

        $holiday->forceFill($this->attributes($data))->save();

        $this->audit()->log('holiday.updated', $holiday, $before, $this->snapshot($holiday));

        return $this->back('“'.$holiday->name.'” updated.');
    }

    /** Switch one day on or off without touching the rest of it. */
    public function toggle(Holiday $holiday): RedirectResponse
    {
        $this->authorizeAccess();

        $holiday->forceFill(['is_active' => ! $holiday->is_active])->save();

        $this->audit()->log('holiday.toggled', $holiday, ['is_active' => ! $holiday->is_active], ['is_active' => $holiday->is_active]);

        return $this->back('“'.$holiday->name.'” is now '.($holiday->is_active ? 'observed' : 'ignored').'.');
    }

    public function destroy(Holiday $holiday): RedirectResponse
    {
        $this->authorizeAccess();

        $name = $holiday->name;
        $this->audit()->log('holiday.deleted', $holiday, $this->snapshot($holiday), null);
        $holiday->delete();

        return $this->back('“'.$name.'” removed.');
    }

    /**
     * Add the recognised national holidays for a year.
     *
     * Idempotent: an annual day is matched by name, a dated one by name and
     * date, so importing 2027 next December keeps 2026's Eid rows.
     */
    public function import(Request $request, HolidayCatalog $catalog): RedirectResponse
    {
        $this->authorizeAccess();

        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
        ]);

        $result = $catalog->import((int) $data['year']);

        foreach (Holiday::query()->whereKey($result['created_ids'])->get() as $holiday) {
            $this->audit()->log('holiday.imported', $holiday, null, $this->snapshot($holiday));
        }

        return $this->back(sprintf(
            '%d calendar day(s) for %d imported; %d already existed.',
            $result['created'],
            $result['year'],
            $result['kept'],
        ));
    }

    /**
     * What the app would read on a given day — the console's preview.
     *
     * Returns the same payload `/api/v1/platform-holiday` serves, so an
     * operator can check Christmas before it arrives.
     */
    public function preview(Request $request, HolidayCalendar $calendar): JsonResponse
    {
        $this->authorizeAccess();

        $data = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $day = isset($data['date'])
            ? CarbonImmutable::createFromFormat('Y-m-d', (string) $data['date'])->startOfDay()
            : null;

        return response()->json(['data' => $calendar->status($day)]);
    }

    /**
     * The next day that will close the boards, for the "open today" panel.
     *
     * Walks the loaded days in memory instead of asking the calendar once per
     * day, so a weekly break and a yearly one are found in one pass.
     *
     * @param  \Illuminate\Support\Collection<int, Holiday>  $holidays
     * @return array{date: CarbonImmutable, holiday: Holiday}|null
     */
    private function nextHoliday(\Illuminate\Support\Collection $holidays, HolidayCalendar $calendar): ?array
    {
        if (! $calendar->enabled() || $holidays->isEmpty()) {
            return null;
        }

        $day = CarbonImmutable::now()->startOfDay();

        for ($attempt = 0; $attempt < 400; $attempt++) {
            $day = $day->addDay();

            $holiday = $holidays->first(static fn (Holiday $candidate): bool => $candidate->matchesOn($day));

            if ($holiday !== null) {
                return ['date' => $day, 'holiday' => $holiday];
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ internals

    /**
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:500'],
            'kind' => ['required', 'in:'.implode(',', array_keys(Holiday::KINDS))],
            'weekday' => ['nullable', 'integer', 'between:0,6', 'required_if:kind,'.Holiday::KIND_WEEKLY],
            'observed_on' => ['nullable', 'date_format:Y-m-d', 'required_unless:kind,'.Holiday::KIND_WEEKLY],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return $data;
    }

    /**
     * Map the submitted "repeat" choice onto the three columns.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $kind = (string) $data['kind'];

        return [
            'name' => trim((string) $data['name']),
            'note' => filled($data['note'] ?? null) ? trim((string) $data['note']) : null,
            'weekday' => $kind === Holiday::KIND_WEEKLY ? (int) $data['weekday'] : null,
            'observed_on' => $kind === Holiday::KIND_WEEKLY ? null : (string) $data['observed_on'],
            'recurs_annually' => $kind === Holiday::KIND_ANNUAL,
            'is_active' => (bool) ($data['is_active'] ?? false),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Holiday $holiday): array
    {
        return [
            'name' => $holiday->name,
            'note' => $holiday->note,
            'kind' => $holiday->kind(),
            'weekday' => $holiday->weekday,
            'observed_on' => $holiday->observed_on?->toDateString(),
            'recurs_annually' => $holiday->recurs_annually,
            'is_active' => $holiday->is_active,
        ];
    }

    private function back(string $message): RedirectResponse
    {
        return redirect()->route('admin.holidays.index')->with('success', $message);
    }

    private function audit(): AdminAuditLogger
    {
        return app(AdminAuditLogger::class);
    }

    private function authorizeAccess(): void
    {
        abort_unless(AdminPermissions::allows(Auth::guard('admin')->user()?->role, self::AREA), 403);
    }
}
