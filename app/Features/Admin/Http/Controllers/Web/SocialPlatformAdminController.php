<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Application\Money\CurrencyMinorUnits;
use App\Features\Admin\Support\CurrencyCatalog;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\SocialHandle;
use App\Models\UserSocialFollow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Features\Admin\Support\AdminPermissions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Standalone social-platform page, replacing the generic
 * `/admin/modules/social-handles` CRUD screen.
 *
 * A row is one platform the reward programme pays users to follow: the key the
 * app sends, the name, the channel link, an icon, the reward per follow and the
 * currency it is paid in. The reward is edited in major units and stored in
 * minor units, and the currency is a picker instead of free text.
 */
final class SocialPlatformAdminController
{
    /** Content staff run the reward programme; finance and moderators never did. */
    private const AREA = 'social-platforms';

    public function index(): View
    {
        $this->authorizeAccess();

        return view('admin.social-platforms.index', [
            'title' => 'Social platforms',
            'admin' => Auth::guard('admin')->user(),
            'currencies' => CurrencyCatalog::options(),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $filters = $this->filters($request);
        $query = SocialHandle::query()->withCount('userFollows');

        if ($filters['status'] !== 'all') {
            $query->where('is_active', $filters['status'] === 'active');
        }
        if ($filters['currency'] !== '') {
            $query->whereRaw('UPPER(currency) = ?', [$filters['currency']]);
        }
        if ($filters['q'] !== '') {
            $term = '%'.$filters['q'].'%';
            $query->where(function ($nested) use ($term): void {
                $nested->where('name', 'like', $term)
                    ->orWhere('handle_key', 'like', $term)
                    ->orWhere('channel_url', 'like', $term)
                    ->orWhere('currency', 'like', $term);
            });
        }

        match ($filters['sort']) {
            'name' => $query->orderBy('name'),
            'reward' => $query->orderByDesc('reward_amount_minor'),
            'reward_low' => $query->orderBy('reward_amount_minor'),
            'followers' => $query->orderByDesc('user_follows_count'),
            'newest' => $query->orderByDesc('created_at')->orderByDesc('id'),
            default => $query->orderBy('sort_order')->orderBy('id'),
        };

        $handles = $query->get();
        $rows = $handles->map(fn (SocialHandle $handle): array => $this->row($handle))->values()->all();

        return response()->json([
            'rows' => $rows,
            'meta' => [
                'current_page' => 1,
                'last_page' => 1,
                'per_page' => $rows === [] ? 25 : count($rows),
                'total' => count($rows),
                'from' => $rows === [] ? null : 1,
                'to' => $rows === [] ? null : count($rows),
            ],
            'stats' => $this->stats(),
            'status_counts' => [
                'all' => SocialHandle::query()->count(),
                'active' => SocialHandle::query()->where('is_active', true)->count(),
                'paused' => SocialHandle::query()->where('is_active', false)->count(),
            ],
            'filters' => $filters,
            'currencies' => CurrencyCatalog::options(),
        ]);
    }

    public function show(int $platform): JsonResponse
    {
        $this->authorizeAccess();

        $record = SocialHandle::query()->withCount('userFollows')->findOrFail($platform);

        return response()->json(['record' => $this->record($record)]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $data = $this->validated($request);

        $handle = DB::transaction(function () use ($data): SocialHandle {
            $handle = SocialHandle::query()->create($data);
            $this->audit('social_handle.created', $handle, null, $data);

            return $handle;
        });

        return response()->json([
            'message' => $handle->name.' added as a reward platform.',
            'record' => $this->record($handle->loadCount('userFollows')),
            'stats' => $this->stats(),
        ], 201);
    }

    public function update(Request $request, int $platform): JsonResponse
    {
        $this->authorizeAccess();

        $record = SocialHandle::query()->findOrFail($platform);
        $data = $this->validated($request, $record);

        DB::transaction(function () use ($record, $data): void {
            $before = $record->only(array_keys($data));
            $record->fill($data)->save();
            $this->audit('social_handle.updated', $record, $before, $data);
        });

        return response()->json([
            'message' => $record->name.' updated.',
            'record' => $this->record($record->refresh()->loadCount('userFollows')),
            'stats' => $this->stats(),
        ]);
    }

    public function toggle(int $platform): JsonResponse
    {
        $this->authorizeAccess();

        $record = SocialHandle::query()->findOrFail($platform);

        DB::transaction(function () use ($record): void {
            $record->is_active = ! $record->is_active;
            $record->save();
            $this->audit('social_handle.toggled', $record, ['is_active' => ! $record->is_active], ['is_active' => $record->is_active]);
        });

        return response()->json([
            'message' => $record->is_active
                ? $record->name.' is live again — users can claim the follow reward.'
                : $record->name.' was paused and is hidden from the reward screen.',
            'record' => $this->record($record->refresh()->loadCount('userFollows')),
            'stats' => $this->stats(),
        ]);
    }

    public function destroy(int $platform): JsonResponse
    {
        $this->authorizeAccess();

        $record = SocialHandle::query()->findOrFail($platform);
        $follows = UserSocialFollow::query()->where('social_handle_id', $record->id)->count();

        if ($follows > 0) {
            return response()->json([
                'message' => $record->name.' cannot be deleted: '.$follows
                    .' user follow(s) and their rewards still reference it. Pause it instead so users can no longer claim it.',
            ], 409);
        }

        $name = $record->name;

        DB::transaction(function () use ($record): void {
            $before = $record->getAttributes();
            $record->delete();
            $this->auditEntity('social_handle.deleted', (int) $before['id'], $before, ['reason' => 'Removed from the social platforms page']);
        });

        return response()->json([
            'message' => $name.' removed from the reward platforms.',
            'stats' => $this->stats(),
        ]);
    }

    // -----------------------------------------------------------------------
    // Validation, payloads, helpers
    // -----------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?SocialHandle $handle = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'handle_key' => [
                'required', 'string', 'max:64', 'alpha_dash',
                'unique:social_handles,handle_key'.($handle ? ','.$handle->id : ''),
            ],
            'channel_url' => ['required', 'url', 'max:2048'],
            'icon' => ['nullable', 'string', 'max:64'],
            'reward_amount' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'currency' => ['required', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ]);

        $currency = strtoupper((string) $data['currency']);

        $data['handle_key'] = strtolower(trim((string) $data['handle_key']));
        $data['channel_url'] = trim((string) $data['channel_url']);
        $data['icon'] = isset($data['icon']) && trim((string) $data['icon']) !== '' ? trim((string) $data['icon']) : null;
        $data['currency'] = $currency;
        $data['reward_amount_minor'] = CurrencyMinorUnits::toMinor((float) $data['reward_amount'], $currency);
        $data['is_active'] = (bool) ($data['is_active'] ?? $handle?->is_active ?? true);
        $data['sort_order'] = (int) ($data['sort_order'] ?? $handle?->sort_order ?? 0);
        unset($data['reward_amount']);

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(SocialHandle $handle): array
    {
        $currency = strtoupper((string) $handle->currency);
        $follows = (int) ($handle->user_follows_count ?? 0);

        return [
            'id' => (int) $handle->id,
            'name' => (string) $handle->name,
            'key' => (string) $handle->handle_key,
            'channel_url' => (string) ($handle->channel_url ?? ''),
            'icon' => (string) ($handle->icon ?? ''),
            'reward_minor' => (int) $handle->reward_amount_minor,
            'reward' => $this->amount((int) $handle->reward_amount_minor, $currency),
            'currency' => $currency,
            'currency_label' => $currency.' · '.CurrencyMinorUnits::precision($currency).' decimal(s)',
            'active' => (bool) $handle->is_active,
            'status_label' => $handle->is_active ? 'Live' : 'Paused',
            'status_tone' => $handle->is_active ? 'green' : 'muted',
            'sort_order' => (int) $handle->sort_order,
            'followers' => $follows,
            'can_delete' => $follows === 0,
            'updated_at' => $handle->updated_at?->format('d M Y H:i'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function record(SocialHandle $handle): array
    {
        $row = $this->row($handle);
        $row['reward_amount'] = CurrencyMinorUnits::fromMinor((int) $handle->reward_amount_minor, strtoupper((string) $handle->currency));
        $row['followers'] = (int) ($handle->user_follows_count ?? 0);

        return $row;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function stats(): array
    {
        $all = SocialHandle::query();
        $active = SocialHandle::query()->where('is_active', true);

        $rewards = [];
        foreach ((clone $active)->get(['reward_amount_minor', 'currency']) as $handle) {
            $currency = strtoupper((string) $handle->currency);
            $rewards[$currency] = ($rewards[$currency] ?? 0) + (int) $handle->reward_amount_minor;
        }
        arsort($rewards);
        $rewardHint = [];
        foreach (array_slice($rewards, 0, 3, true) as $currency => $minor) {
            $rewardHint[] = $currency.' '.$this->amount($minor, (string) $currency);
        }

        return [
            [
                'key' => 'platforms',
                'label' => 'Platforms',
                'value' => number_format((clone $all)->count()),
                'hint' => (clone $all)->where('is_active', false)->count().' paused',
                'icon' => '◈',
            ],
            [
                'key' => 'live',
                'label' => 'Live rewards',
                'value' => number_format((clone $active)->count()),
                'hint' => $rewardHint === [] ? 'Nothing live yet' : 'Per follow: '.implode(' · ', $rewardHint),
                'icon' => '✓',
            ],
            [
                'key' => 'follows',
                'label' => 'Follows claimed',
                'value' => number_format(UserSocialFollow::query()->count()),
                'hint' => UserSocialFollow::query()->where('status', 'completed')->count().' rewarded',
                'icon' => '♙',
            ],
            [
                'key' => 'paid',
                'label' => 'Rewards paid',
                'value' => $this->paidRewards(),
                'hint' => 'Bonus wallet credits, all time',
                'icon' => '₦',
            ],
        ];
    }

    private function paidRewards(): string
    {
        $totals = [];
        foreach (UserSocialFollow::query()->where('status', 'completed')->get(['reward_amount_minor', 'currency']) as $follow) {
            $currency = strtoupper((string) $follow->currency);
            $totals[$currency] = ($totals[$currency] ?? 0) + (int) $follow->reward_amount_minor;
        }

        if ($totals === []) {
            return '0.00';
        }

        arsort($totals);
        $parts = [];
        foreach (array_slice($totals, 0, 2, true) as $currency => $minor) {
            $parts[] = $currency.' '.$this->amount($minor, (string) $currency);
        }

        return implode(' · ', $parts);
    }

    /**
     * @return array<string, string>
     */
    private function filters(Request $request): array
    {
        $filters = [
            'q' => trim((string) $request->query('q', '')),
            'status' => (string) $request->query('status', 'all'),
            'currency' => strtoupper(trim((string) $request->query('currency', ''))),
            'sort' => (string) $request->query('sort', 'order'),
        ];

        if (! in_array($filters['status'], ['all', 'active', 'paused'], true)) {
            $filters['status'] = 'all';
        }
        if (! in_array($filters['sort'], ['order', 'name', 'reward', 'reward_low', 'followers', 'newest'], true)) {
            $filters['sort'] = 'order';
        }

        return $filters;
    }

    private function amount(int $minor, string $currency): string
    {
        $currency = strtoupper($currency !== '' ? $currency : 'USD');

        return number_format(CurrencyMinorUnits::fromMinor($minor, $currency), CurrencyMinorUnits::precision($currency));
    }

    private function audit(string $action, SocialHandle $handle, ?array $before, array $after): void
    {
        $this->auditEntity($action, (int) $handle->id, $before, $after);
    }

    private function auditEntity(string $action, int $id, ?array $before, array $after): void
    {
        /** @var Admin|null $admin */
        $admin = Auth::guard('admin')->user();

        AuditLog::query()->create([
            'actor_admin_id' => $admin?->id,
            'action' => $action,
            'entity_type' => 'social_handle',
            'entity_id' => (string) $id,
            'before_values' => $before,
            'after_values' => $after,
            'created_at' => now(),
        ]);
    }

    private function authorizeAccess(): void
    {
        $role = Auth::guard('admin')->user()?->role;
        abort_unless(AdminPermissions::allows($role, self::AREA), 403);
    }
}
