<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\UserPayoutProfile;
use App\Models\WithdrawalOption;
use App\Models\WithdrawalRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Features\Admin\Support\AdminPermissions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Standalone withdrawal-methods page, replacing the generic
 * `/admin/modules/withdrawal-options` CRUD screen (and its raw JSON column).
 *
 * A "withdrawal option" is one way a user can take money out plus the platform's
 * cut: `tax` is the percentage kept from every payout. `fields` lists the payout
 * details the method needs (account number, bank name, phone, wallet address…),
 * and is edited as a field builder instead of JSON.
 */
final class WithdrawalOptionAdminController
{
    /** Withdrawal methods answer to finance, like the rest of the money settings. */
    private const AREA = 'withdrawal-options';

    public function index(): View
    {
        $this->authorizeAccess();

        return view('admin.withdrawal-options.index', [
            'title' => 'Withdrawal methods',
            'admin' => Auth::guard('admin')->user(),
            'known_fields' => $this->knownFields(),
            'currencies' => $this->currencies(),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $filters = $this->filters($request);
        $query = WithdrawalOption::query()->withCount(['withdrawalRequests']);

        if ($filters['status'] !== 'all') {
            $query->where('is_available', $filters['status'] === 'available');
        }
        if ($filters['currency'] !== '') {
            $query->whereRaw('UPPER(currency) = ?', [strtoupper($filters['currency'])]);
        }
        if ($filters['q'] !== '') {
            $term = '%'.$filters['q'].'%';
            $query->where(function ($nested) use ($term): void {
                $nested->where('name', 'like', $term)
                    ->orWhere('option_id', 'like', $term)
                    ->orWhere('description', 'like', $term)
                    ->orWhere('currency', 'like', $term)
                    ->orWhere('fields', 'like', $term);
            });
        }

        match ($filters['sort']) {
            'name' => $query->orderBy('name'),
            'fee' => $query->orderByDesc('tax'),
            'fee_low' => $query->orderBy('tax'),
            'newest' => $query->orderByDesc('created_at')->orderByDesc('id'),
            default => $query->orderBy('order')->orderBy('id'),
        };

        $options = $query->get();
        $rows = $options->map(fn (WithdrawalOption $option): array => $this->row($option))->values()->all();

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
                'all' => WithdrawalOption::query()->count(),
                'available' => WithdrawalOption::query()->where('is_available', true)->count(),
                'paused' => WithdrawalOption::query()->where('is_available', false)->count(),
            ],
            'filters' => $filters,
            'currencies' => $this->currencies(),
        ]);
    }

    public function show(int $option): JsonResponse
    {
        $this->authorizeAccess();

        $record = WithdrawalOption::query()->withCount(['withdrawalRequests'])->findOrFail($option);

        return response()->json(['record' => $this->record($record)]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $data = $this->validated($request);

        $option = DB::transaction(function () use ($data): WithdrawalOption {
            $option = WithdrawalOption::query()->create($data);
            $this->audit('withdrawal_option.created', $option, null, $data);

            return $option;
        });

        return response()->json([
            'message' => $option->name.' added as a withdrawal method.',
            'record' => $this->record($option->loadCount('withdrawalRequests')),
            'stats' => $this->stats(),
        ], 201);
    }

    public function update(Request $request, int $option): JsonResponse
    {
        $this->authorizeAccess();

        $record = WithdrawalOption::query()->findOrFail($option);
        $data = $this->validated($request, $record);

        DB::transaction(function () use ($record, $data): void {
            $before = $record->only(array_keys($data));
            $record->fill($data)->save();
            $this->audit('withdrawal_option.updated', $record, $before, $data);
        });

        return response()->json([
            'message' => $record->name.' updated.',
            'record' => $this->record($record->refresh()->loadCount('withdrawalRequests')),
            'stats' => $this->stats(),
        ]);
    }

    public function toggle(int $option): JsonResponse
    {
        $this->authorizeAccess();

        $record = WithdrawalOption::query()->findOrFail($option);

        DB::transaction(function () use ($record): void {
            $record->is_available = ! $record->is_available;
            $record->save();
            $this->audit('withdrawal_option.toggled', $record, ['is_available' => ! $record->is_available], ['is_available' => $record->is_available]);
        });

        return response()->json([
            'message' => $record->is_available
                ? $record->name.' is available to users again.'
                : $record->name.' was paused and is hidden from the withdrawal screen.',
            'record' => $this->record($record->refresh()->loadCount('withdrawalRequests')),
            'stats' => $this->stats(),
        ]);
    }

    public function destroy(int $option): JsonResponse
    {
        $this->authorizeAccess();

        $record = WithdrawalOption::query()->findOrFail($option);
        $requests = WithdrawalRequest::query()->where('withdrawal_option_id', $record->id)->count();
        $profiles = UserPayoutProfile::query()->where('withdrawal_option_id', $record->id)->count();

        if ($requests > 0 || $profiles > 0) {
            return response()->json([
                'message' => $record->name.' cannot be deleted: '.$requests.' withdrawal request(s) and '.$profiles
                    .' saved payout profile(s) still reference it. Pause it instead so users can no longer pick it.',
            ], 409);
        }

        $name = $record->name;

        DB::transaction(function () use ($record): void {
            $before = $record->getAttributes();
            $record->delete();
            $this->auditEntity('withdrawal_option.deleted', (int) $before['id'], $before, ['reason' => 'Removed from the withdrawal methods page']);
        });

        return response()->json([
            'message' => $name.' removed from the withdrawal methods.',
            'stats' => $this->stats(),
        ]);
    }

    // -----------------------------------------------------------------------
    // Validation, payloads, helpers
    // -----------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?WithdrawalOption $option = null): array
    {
        // The field builder sends raw keys: lower-case them, drop blank rows and
        // de-duplicate before validating so the stored array is always clean.
        $fields = array_map(
            static fn ($field): string => strtolower(trim((string) $field)),
            (array) $request->input('fields', []),
        );
        $fields = array_values(array_unique(array_filter($fields, static fn (string $field): bool => $field !== '')));
        $request->merge(['fields' => $fields]);

        $data = $request->validate([
            'option_id' => [
                'required', 'string', 'max:191', 'alpha_dash',
                'unique:withdrawal_options,option_id'.($option ? ','.$option->id : ''),
            ],
            'name' => ['required', 'string', 'max:191'],
            'icon' => ['nullable', 'string', 'max:191'],
            'description' => ['nullable', 'string', 'max:2000'],
            'currency' => ['required', 'string', 'max:10', 'regex:/^[A-Za-z]{2,10}$/'],
            'tax' => ['required', 'numeric', 'min:0', 'max:100'],
            'min_withdrawal' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'is_available' => ['sometimes', 'boolean'],
            'order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'fields' => ['required', 'array', 'min:1', 'max:30'],
            'fields.*' => ['required', 'string', 'max:80', 'regex:/^[a-z0-9_]+$/', 'distinct'],
        ]);

        $data['currency'] = strtoupper((string) $data['currency']);
        $data['icon'] = isset($data['icon']) && trim((string) $data['icon']) !== '' ? trim((string) $data['icon']) : null;
        $data['description'] = isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null;
        $data['fields'] = array_values(array_unique(array_map(
            static fn ($field): string => strtolower(trim((string) $field)),
            array_filter((array) $data['fields'], static fn ($field): bool => trim((string) $field) !== ''),
        )));
        $data['is_available'] = (bool) ($data['is_available'] ?? $option?->is_available ?? true);
        $data['order'] = (int) ($data['order'] ?? $option?->order ?? 0);

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(WithdrawalOption $option): array
    {
        $fields = is_array($option->fields) ? array_values(array_filter($option->fields, 'is_string')) : [];
        $tax = (float) $option->tax;
        $currency = strtoupper((string) $option->currency);
        $usage = (int) ($option->withdrawal_requests_count ?? 0);

        return [
            'id' => (int) $option->id,
            'name' => (string) $option->name,
            'key' => (string) $option->option_id,
            'icon' => (string) ($option->icon ?? ''),
            'description' => (string) ($option->description ?? ''),
            'currency' => $currency,
            'tax' => $tax,
            'tax_label' => $this->percent($tax),
            'min_withdrawal' => (float) $option->min_withdrawal,
            'min_label' => $this->amount((float) $option->min_withdrawal).' '.$currency,
            'fee_example' => $this->feeExample(100.0, $tax, $currency),
            'fields' => $fields,
            'field_labels' => array_map(fn (string $field): string => $this->fieldLabel($field), $fields),
            'available' => (bool) $option->is_available,
            'status_label' => $option->is_available ? 'Available' : 'Paused',
            'status_tone' => $option->is_available ? 'green' : 'muted',
            'order' => (int) $option->order,
            'usage' => $usage,
            'can_delete' => $usage === 0 && ! UserPayoutProfile::query()->where('withdrawal_option_id', $option->id)->exists(),
            'updated_at' => $option->updated_at?->format('d M Y H:i'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function record(WithdrawalOption $option): array
    {
        return array_merge($this->row($option), [
            'is_available' => (bool) $option->is_available,
            'usage' => (int) ($option->withdrawal_requests_count ?? WithdrawalRequest::query()->where('withdrawal_option_id', $option->id)->count()),
            'payout_profiles' => UserPayoutProfile::query()->where('withdrawal_option_id', $option->id)->count(),
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function stats(): array
    {
        $all = WithdrawalOption::query();
        $available = WithdrawalOption::query()->where('is_available', true);
        $currencies = WithdrawalOption::query()->distinct()->pluck('currency')
            ->map(static fn ($currency): string => strtoupper((string) $currency))->filter()->unique()->values();
        $averageTax = (float) (clone $available)->avg('tax');
        $taxes = (clone $available)->pluck('tax')->map(static fn ($tax): float => (float) $tax);

        return [
            [
                'key' => 'methods',
                'label' => 'Withdrawal methods',
                'value' => number_format((clone $all)->count()),
                'hint' => $currencies->count().' currenc'.($currencies->count() === 1 ? 'y' : 'ies'),
                'icon' => '⇧',
            ],
            [
                'key' => 'available',
                'label' => 'Available to users',
                'value' => number_format((clone $available)->count()),
                'hint' => (clone $all)->where('is_available', false)->count().' paused',
                'icon' => '✓',
            ],
            [
                'key' => 'fee',
                'label' => 'Average fee',
                'value' => $this->percent(round($averageTax, 2)),
                'hint' => 'Fees run from '.$this->percent((float) $taxes->min()).' to '.$this->percent((float) $taxes->max()),
                'icon' => '%',
            ],
            [
                'key' => 'requests',
                'label' => 'Requests handled',
                'value' => number_format(WithdrawalRequest::query()->count()),
                'hint' => WithdrawalRequest::query()->where('status', 'pending')->count().' awaiting a decision',
                'icon' => '↙',
            ],
        ];
    }

    private function feeExample(float $amount, float $tax, string $currency): string
    {
        $fee = round($amount * $tax / 100, 2);

        return $this->amount($amount).' '.$currency.' → '.$this->amount($amount - $fee).' '.$currency
            .' after the '.$this->percent($tax).' fee';
    }

    private function fieldLabel(string $field): string
    {
        return $this->knownFields()[$field] ?? ucfirst(str_replace('_', ' ', $field));
    }

    /**
     * Payout fields the app already knows how to label, offered as toggles in
     * the field builder (custom keys are still allowed).
     *
     * @return array<string, string>
     */
    private function knownFields(): array
    {
        return [
            'bank_name' => 'Bank name',
            'bank_code' => 'Bank code',
            'account_number' => 'Account number',
            'account_name' => 'Account name',
            'phone_number' => 'Phone number',
            'provider' => 'Provider',
            'paypal_email' => 'PayPal email',
            'wallet_address' => 'Wallet address',
            'network' => 'Network',
            'iban' => 'IBAN',
            'swift_code' => 'SWIFT code',
            'sort_code' => 'Sort code',
            'routing_number' => 'Routing number',
            'crypto_address' => 'Crypto address',
            'memo' => 'Memo / reference',
        ];
    }

    private function percent(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.').'%';
    }

    private function amount(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ','), '0'), '.');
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

        if (! in_array($filters['status'], ['all', 'available', 'paused'], true)) {
            $filters['status'] = 'all';
        }
        if (! in_array($filters['sort'], ['order', 'name', 'fee', 'fee_low', 'newest'], true)) {
            $filters['sort'] = 'order';
        }

        return $filters;
    }

    /**
     * @return array<int, string>
     */
    private function currencies(): array
    {
        return WithdrawalOption::query()
            ->distinct()->orderBy('currency')->pluck('currency')
            ->map(static fn ($currency): string => strtoupper((string) $currency))
            ->filter()->unique()->values()->all();
    }

    private function audit(string $action, WithdrawalOption $option, ?array $before, array $after): void
    {
        $this->auditEntity($action, (int) $option->id, $before, $after);
    }

    private function auditEntity(string $action, int $id, ?array $before, array $after): void
    {
        /** @var Admin|null $admin */
        $admin = Auth::guard('admin')->user();

        AuditLog::query()->create([
            'actor_admin_id' => $admin?->id,
            'action' => $action,
            'entity_type' => 'withdrawal_option',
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
