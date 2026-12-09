<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Application\Money\CurrencyMinorUnits;
use App\Features\Admin\Support\AdminPermissions;
use App\Models\SubscriptionGroup;
use App\Models\SubscriptionPlan;
use App\Models\UserSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Purpose-built subscription group workspace: group CRUD plus the overview
 * report (plans per group, activation, members and monthly recurring value).
 * Replaces the generic `/admin/modules/subscription-groups` screen; plans
 * themselves stay in the subscription-plans passport module.
 */
final class SubscriptionGroupAdminController
{
    private const AREA = 'content';

    public const SORTS = ['order', 'name', 'plans', 'members'];

    public function index(): View
    {
        $this->authorizeAccess();

        return view('admin.subscription-groups.index', [
            'title' => 'Subscription groups',
            'stats' => $this->stats(),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $filters = [
            'q' => trim((string) $request->query('q', '')),
            'status' => (string) $request->query('status', 'all'),
            'sort' => (string) $request->query('sort', 'order'),
        ];
        if (! in_array($filters['status'], ['all', 'active', 'inactive'], true)) {
            $filters['status'] = 'all';
        }
        if (! in_array($filters['sort'], self::SORTS, true)) {
            $filters['sort'] = 'order';
        }

        $query = SubscriptionGroup::query()->with('plans');

        if ($filters['status'] === 'active') {
            $query->where('is_active', true);
        } elseif ($filters['status'] === 'inactive') {
            $query->where('is_active', false);
        }
        if ($filters['q'] !== '') {
            $term = '%'.$filters['q'].'%';
            $query->where(fn ($nested) => $nested
                ->where('name', 'like', $term)
                ->orWhere('group_key', 'like', $term)
                ->orWhere('description', 'like', $term));
        }

        $groups = $query->get();
        $members = $this->memberCounts();
        $monthly = $this->monthlyValues();

        $rows = $groups->map(fn (SubscriptionGroup $group): array => $this->row($group, $members, $monthly))->values();

        $rows = match ($filters['sort']) {
            'name' => $rows->sortBy(fn (array $row): string => mb_strtolower($row['name']))->values(),
            'plans' => $rows->sortByDesc(fn (array $row): int => $row['plans_count'])->values(),
            'members' => $rows->sortByDesc(fn (array $row): int => $row['members'])->values(),
            default => $rows->sortBy(fn (array $row): array => [(int) $row['sort_order'], mb_strtolower($row['name'])])->values(),
        };

        return response()->json([
            'rows' => $rows->all(),
            'meta' => [
                'current_page' => 1,
                'last_page' => 1,
                'per_page' => $rows->count(),
                'total' => $rows->count(),
                'from' => $rows->isEmpty() ? null : 1,
                'to' => $rows->isEmpty() ? null : $rows->count(),
                'paginated' => false,
            ],
            'stats' => $this->stats(),
            'status_counts' => [
                'all' => SubscriptionGroup::query()->count(),
                'active' => SubscriptionGroup::query()->where('is_active', true)->count(),
                'inactive' => SubscriptionGroup::query()->where('is_active', false)->count(),
            ],
            'filters' => $filters,
        ]);
    }

    public function show(int $group): JsonResponse
    {
        $this->authorizeAccess();

        $model = SubscriptionGroup::query()->with('plans')->findOrFail($group);

        return response()->json([
            'record' => $this->row($model, $this->memberCounts(), $this->monthlyValues(), true),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $data = $this->validated($request);
        $group = SubscriptionGroup::query()->create($data);

        return response()->json([
            'message' => 'Group "'.$group->name.'" created.',
            'record' => $this->row($group->load('plans'), $this->memberCounts(), $this->monthlyValues(), true),
            'stats' => $this->stats(),
        ], 201);
    }

    public function update(Request $request, int $group): JsonResponse
    {
        $this->authorizeAccess();

        $model = SubscriptionGroup::query()->findOrFail($group);
        $data = $this->validated($request, $model->id);
        $model->update($data);

        return response()->json([
            'message' => 'Group "'.$model->name.'" updated.',
            'record' => $this->row($model->refresh()->load('plans'), $this->memberCounts(), $this->monthlyValues(), true),
            'stats' => $this->stats(),
        ]);
    }

    public function toggle(int $group): JsonResponse
    {
        $this->authorizeAccess();

        $model = SubscriptionGroup::query()->findOrFail($group);
        $model->update(['is_active' => ! $model->is_active]);

        return response()->json([
            'message' => $model->is_active ? 'Group activated.' : 'Group deactivated.',
            'record' => $this->row($model->refresh()->load('plans'), $this->memberCounts(), $this->monthlyValues(), true),
            'stats' => $this->stats(),
        ]);
    }

    public function destroy(int $group): JsonResponse
    {
        $this->authorizeAccess();

        $model = SubscriptionGroup::query()->withCount('plans')->findOrFail($group);
        if ($model->plans_count > 0) {
            return response()->json([
                'message' => 'This group still has '.$model->plans_count.' plan(s). Move them to another group or deactivate it instead.',
            ], 409);
        }

        $name = $model->name;
        $model->delete();

        return response()->json([
            'message' => 'Group "'.$name.'" deleted.',
            'stats' => $this->stats(),
        ]);
    }

    // -----------------------------------------------------------------------
    // Payloads
    // -----------------------------------------------------------------------

    /**
     * @param  array<int, int>  $members
     * @param  array<int, array<string, float>>  $monthly
     * @return array<string, mixed>
     */
    private function row(SubscriptionGroup $group, array $members, array $monthly, bool $withPlans = true): array
    {
        $plans = $group->plans;
        $activePlans = $plans->where('is_active', true);
        $memberCount = $members[(int) $group->id] ?? 0;
        $value = $monthly[(int) $group->id] ?? [];

        $valueLabel = collect($value)
            ->map(fn (float $amount, string $currency): string => number_format($amount, 2).' '.$currency)
            ->implode(' · ');

        $row = [
            'id' => (int) $group->id,
            'group_key' => (string) $group->group_key,
            'name' => (string) $group->name,
            'description' => (string) ($group->description ?? ''),
            'color_tag' => $this->normalizeColorTag((string) ($group->color_tag ?? '145A3D')),
            'sort_order' => (int) $group->sort_order,
            'is_active' => (bool) $group->is_active,
            'status' => $group->is_active ? 'active' : 'inactive',
            'status_label' => $group->is_active ? 'Active' : 'Inactive',
            'status_tone' => $group->is_active ? 'green' : 'muted',
            'plans_count' => $plans->count(),
            'active_plans' => $activePlans->count(),
            'members' => $memberCount,
            'monthly_value' => $valueLabel !== '' ? $valueLabel : '—',
            'price_range' => $this->priceRange($plans),
            'plans' => $plans->map(fn (SubscriptionPlan $plan): array => [
                'id' => (int) $plan->id,
                'name' => (string) $plan->name,
                'plan_key' => (string) $plan->plan_key,
                'price' => number_format(CurrencyMinorUnits::fromMinor((int) $plan->price_minor, (string) $plan->currency), 2).' '.$plan->currency,
                'interval' => ucfirst((string) ($plan->billing_interval?->value ?? $plan->billing_interval ?? '—')),
                'is_active' => (bool) $plan->is_active,
                'special' => (bool) $plan->is_special,
            ])->values()->all(),
            'facts' => [
                ['label' => 'Plans', 'value' => $plans->count().' total · '.$activePlans->count().' active'],
                ['label' => 'Members', 'value' => number_format($memberCount)],
                ['label' => 'Price range', 'value' => $this->priceRange($plans)],
                ['label' => 'Monthly value', 'value' => $valueLabel !== '' ? $valueLabel : '—'],
            ],
        ];

        if (! $withPlans) {
            unset($row['plans']);
        }

        return $row;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, SubscriptionPlan>  $plans
     */
    private function priceRange($plans): string
    {
        $grouped = $plans->groupBy(fn (SubscriptionPlan $plan): string => strtoupper((string) $plan->currency));

        $ranges = [];
        foreach ($grouped as $currency => $rows) {
            $min = (int) $rows->min('price_minor');
            $max = (int) $rows->max('price_minor');
            $format = fn (int $minor): string => number_format(CurrencyMinorUnits::fromMinor($minor, (string) $currency), 2);
            $ranges[] = $min === $max ? $format($min).' '.$currency : $format($min).' – '.$format($max).' '.$currency;
        }

        return $ranges === [] ? 'No plans yet' : implode(' · ', $ranges);
    }

    /**
     * @return array<int, int>
     */
    private function memberCounts(): array
    {
        return UserSubscription::query()
            ->join('subscription_plans', 'subscription_plans.id', '=', 'user_subscriptions.subscription_plan_id')
            ->where('user_subscriptions.status', 'active')
            ->whereNotNull('subscription_plans.subscription_group_id')
            ->groupBy('subscription_plans.subscription_group_id')
            ->selectRaw('subscription_plans.subscription_group_id as group_id, COUNT(*) as total')
            ->pluck('total', 'group_id')
            ->mapWithKeys(fn ($total, $groupId): array => [(int) $groupId => (int) $total])
            ->all();
    }

    /**
     * Monthly recurring value per group, normalising weekly and quarterly plans.
     *
     * @return array<int, array<string, float>>
     */
    private function monthlyValues(): array
    {
        $rows = UserSubscription::query()
            ->join('subscription_plans', 'subscription_plans.id', '=', 'user_subscriptions.subscription_plan_id')
            ->where('user_subscriptions.status', 'active')
            ->whereNotNull('subscription_plans.subscription_group_id')
            ->groupBy('subscription_plans.subscription_group_id', 'subscription_plans.billing_interval', 'subscription_plans.currency')
            ->selectRaw('subscription_plans.subscription_group_id as group_id, subscription_plans.billing_interval as interval_type, subscription_plans.currency as currency, COUNT(*) as total, SUM(subscription_plans.price_minor) as price_total')
            ->get();

        $values = [];
        foreach ($rows as $row) {
            $currency = strtoupper((string) $row->currency);
            $minor = (float) $row->price_total;
            $monthly = match ((string) $row->interval_type) {
                'weekly' => $minor * 52 / 12,
                'quarterly' => $minor / 3,
                default => $minor,
            };
            $groupId = (int) $row->group_id;
            $values[$groupId][$currency] = ($values[$groupId][$currency] ?? 0)
                + CurrencyMinorUnits::fromMinor((int) round($monthly), $currency);
        }

        foreach ($values as $groupId => $perCurrency) {
            ksort($values[$groupId]);
        }

        return $values;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function stats(): array
    {
        $plans = SubscriptionPlan::query()->count();
        $activePlans = SubscriptionPlan::query()->where('is_active', true)->count();
        $members = (int) DB::table('user_subscriptions')->where('status', 'active')->count();
        $monthly = collect($this->monthlyValues())->flatMap(fn (array $perCurrency): array => $perCurrency);
        $monthlyTotal = $monthly->groupBy(fn ($amount, $currency) => $currency)
            ->map(fn ($amounts, $currency): string => number_format((float) $amounts->sum(), 2).' '.$currency)
            ->implode(' · ');

        return [
            [
                'key' => 'groups',
                'label' => 'Groups',
                'value' => number_format(SubscriptionGroup::query()->count()),
                'hint' => SubscriptionGroup::query()->where('is_active', true)->count().' active',
                'icon' => '▤',
            ],
            [
                'key' => 'plans',
                'label' => 'Plans',
                'value' => number_format($plans),
                'hint' => $activePlans.' active',
                'icon' => '◈',
            ],
            [
                'key' => 'members',
                'label' => 'Active members',
                'value' => number_format($members),
                'hint' => 'Across all groups',
                'icon' => '☺',
            ],
            [
                'key' => 'value',
                'label' => 'Monthly value',
                'value' => $monthlyTotal !== '' ? $monthlyTotal : '0.00',
                'hint' => 'Weekly and quarterly plans normalised',
                'icon' => '₦',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?int $ignoreId = null): array
    {
        // Normalise before validating so `VIP` and `vip` are the same key.
        if ($request->filled('group_key')) {
            $request->merge(['group_key' => strtolower(trim((string) $request->input('group_key')))]);
        }

        $data = $request->validate([
            'group_key' => ['required', 'string', 'max:32', 'regex:/^[a-z0-9][a-z0-9_-]*$/', Rule::unique('subscription_groups', 'group_key')->ignore($ignoreId)],
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:1000'],
            'color_tag' => ['required', 'string', 'regex:/^#?[0-9a-fA-F]{6}$/'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $data['sort_order'] = (int) ($data['sort_order'] ?? 0);
        $data['is_active'] = (bool) ($data['is_active'] ?? true);
        $data['color_tag'] = strtoupper(ltrim((string) $data['color_tag'], '#'));

        return $data;
    }

    private function normalizeColorTag(string $color): string
    {
        $color = ltrim(trim($color), '#');

        return preg_match('/^[0-9a-fA-F]{6}$/', $color) === 1 ? strtoupper($color) : '145A3D';
    }

    private function authorizeAccess(): void
    {
        abort_unless(AdminPermissions::allows(Auth::guard('admin')->user()?->role, self::AREA), 403);
    }
}
