<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Application\Support\Media;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\PaymentOption;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Features\Admin\Support\AdminPermissions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Standalone manual-deposit methods page, replacing the generic
 * `/admin/modules/payment-options` CRUD screen (and its raw JSON column).
 *
 * A "payment option" is one way a user can hand money to the platform outside a
 * gateway: a bank account, a mobile-money number, a PayPal address or a crypto
 * wallet. `addresses` is the list of accounts shown to the user, so it is edited
 * as a repeatable list instead of JSON.
 */
final class PaymentOptionAdminController
{
    /** Deposit methods answer to finance, like the rest of the money settings. */
    private const AREA = 'payment-options';

    public function index(): View
    {
        $this->authorizeAccess();

        return view('admin.payment-options.index', [
            'title' => 'Deposit methods',
            'admin' => Auth::guard('admin')->user(),
            'currencies' => $this->currencies(),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $filters = $this->filters($request);
        $query = PaymentOption::query();

        if ($filters['status'] !== 'all') {
            $query->where('status', $filters['status'] === 'active');
        }
        if ($filters['currency'] !== '') {
            $query->whereRaw('UPPER(currency) = ?', [strtoupper($filters['currency'])]);
        }
        if ($filters['q'] !== '') {
            $term = '%'.$filters['q'].'%';
            $query->where(function ($nested) use ($term): void {
                $nested->where('name', 'like', $term)
                    ->orWhere('gateway_alias', 'like', $term)
                    ->orWhere('currency', 'like', $term)
                    ->orWhere('description', 'like', $term)
                    ->orWhere('addresses', 'like', $term);
            });
        }

        match ($filters['sort']) {
            'name' => $query->orderBy('name'),
            'newest' => $query->orderByDesc('created_at')->orderByDesc('id'),
            'oldest' => $query->orderBy('created_at')->orderBy('id'),
            default => $query->orderBy('order')->orderBy('id'),
        };

        $options = $query->get();
        $rows = $options->map(fn (PaymentOption $option): array => $this->row($option))->values()->all();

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
                'all' => PaymentOption::query()->count(),
                'active' => PaymentOption::query()->where('status', true)->count(),
                'paused' => PaymentOption::query()->where('status', false)->count(),
            ],
            'filters' => $filters,
            'currencies' => $this->currencies(),
        ]);
    }

    public function show(int $option): JsonResponse
    {
        $this->authorizeAccess();

        return response()->json(['record' => $this->record(PaymentOption::query()->findOrFail($option))]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $data = $this->validated($request);

        $option = DB::transaction(function () use ($data): PaymentOption {
            $option = PaymentOption::query()->create($data);
            $this->audit('payment_option.created', $option, null, $data);

            return $option;
        });

        return response()->json([
            'message' => $option->name.' added as a deposit method.',
            'record' => $this->record($option),
            'stats' => $this->stats(),
        ], 201);
    }

    public function update(Request $request, int $option): JsonResponse
    {
        $this->authorizeAccess();

        $record = PaymentOption::query()->findOrFail($option);
        $data = $this->validated($request, $record);

        DB::transaction(function () use ($record, $data): void {
            $before = $record->only(array_keys($data));
            $record->fill($data)->save();
            $this->audit('payment_option.updated', $record, $before, $data);
        });

        return response()->json([
            'message' => $record->name.' updated.',
            'record' => $this->record($record->refresh()),
            'stats' => $this->stats(),
        ]);
    }

    public function toggle(int $option): JsonResponse
    {
        $this->authorizeAccess();

        $record = PaymentOption::query()->findOrFail($option);

        DB::transaction(function () use ($record): void {
            $record->status = ! $record->status;
            $record->save();
            $this->audit('payment_option.toggled', $record, ['status' => ! $record->status], ['status' => $record->status]);
        });

        return response()->json([
            'message' => $record->status
                ? $record->name.' is accepting deposits again.'
                : $record->name.' was paused and is hidden from users.',
            'record' => $this->record($record->refresh()),
            'stats' => $this->stats(),
        ]);
    }

    public function destroy(int $option): JsonResponse
    {
        $this->authorizeAccess();

        $record = PaymentOption::query()->findOrFail($option);
        $name = $record->name;

        DB::transaction(function () use ($record): void {
            $before = $record->getAttributes();
            $record->delete();
            $this->auditEntity('payment_option.deleted', (int) $before['id'], $before, ['reason' => 'Removed from the deposit methods page']);
        });

        return response()->json([
            'message' => $name.' removed from the deposit methods.',
            'stats' => $this->stats(),
        ]);
    }

    // -----------------------------------------------------------------------
    // Validation, payloads, helpers
    // -----------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?PaymentOption $option = null): array
    {
        // Blank builder rows are a normal part of the UI; drop them before the
        // rules run so an empty trailing row is not a validation error.
        $request->merge([
            'addresses' => array_values(array_filter(
                (array) $request->input('addresses', []),
                static fn ($address): bool => trim((string) $address) !== '',
            )),
        ]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'currency' => ['required', 'string', 'max:10', 'regex:/^[A-Za-z]{2,10}$/'],
            'symbol' => ['nullable', 'string', 'max:10'],
            'method_code' => ['required', 'integer', 'min:0', 'max:1000000'],
            'gateway_alias' => [
                'required', 'string', 'max:191', 'alpha_dash',
                'unique:payment_options,gateway_alias'.($option ? ','.$option->id : ''),
            ],
            'percent_charge' => ['required', 'numeric', 'min:0', 'max:100'],
            'fixed_charge' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'rate' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'description' => ['nullable', 'string', 'max:2000'],
            'addresses' => ['required', 'array', 'min:1', 'max:30'],
            'addresses.*' => ['required', 'string', 'max:500', 'distinct'],
            'logo' => ['nullable', 'string', 'max:2048'],
            'status' => ['sometimes', 'boolean'],
            'order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ]);

        $data['currency'] = strtoupper((string) $data['currency']);
        $data['symbol'] = isset($data['symbol']) && trim((string) $data['symbol']) !== '' ? trim((string) $data['symbol']) : null;
        $data['description'] = isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null;
        $data['logo'] = isset($data['logo']) && trim((string) $data['logo']) !== '' ? trim((string) $data['logo']) : null;
        $data['addresses'] = array_values(array_map(
            static fn ($address): string => trim((string) $address),
            array_filter((array) $data['addresses'], static fn ($address): bool => trim((string) $address) !== ''),
        ));
        $data['status'] = (bool) ($data['status'] ?? $option?->status ?? true);
        $data['order'] = (int) ($data['order'] ?? $option?->order ?? 0);

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(PaymentOption $option): array
    {
        $addresses = is_array($option->addresses) ? array_values(array_filter($option->addresses, 'is_string')) : [];

        return [
            'id' => (int) $option->id,
            'name' => (string) $option->name,
            'key' => (string) $option->gateway_alias,
            'currency' => strtoupper((string) $option->currency),
            'symbol' => (string) ($option->symbol ?? ''),
            'method_code' => (int) $option->method_code,
            'percent_charge' => (float) $option->percent_charge,
            'fixed_charge' => (float) $option->fixed_charge,
            'rate' => (float) $option->rate,
            'charge_label' => $this->chargeLabel($option),
            'rate_label' => '1 USD = '.$this->amount((float) $option->rate).' '.strtoupper((string) $option->currency),
            'active' => (bool) $option->status,
            'status_label' => $option->status ? 'Accepting deposits' : 'Paused',
            'status_tone' => $option->status ? 'green' : 'muted',
            'order' => (int) $option->order,
            'description' => (string) ($option->description ?? ''),
            'addresses' => $addresses,
            'account_count' => count($addresses),
            'logo' => (string) ($option->logo ?? ''),
            'logo_url' => Media::url($option->logo),
            'updated_at' => $option->updated_at?->format('d M Y H:i'),
            'can_delete' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function record(PaymentOption $option): array
    {
        return array_merge($this->row($option), [
            'status' => (bool) $option->status,
            'addresses_text' => implode("\n", $this->row($option)['addresses']),
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function stats(): array
    {
        $all = PaymentOption::query();
        $active = PaymentOption::query()->where('status', true);
        $currencies = PaymentOption::query()->distinct()->pluck('currency')
            ->map(static fn ($currency): string => strtoupper((string) $currency))->filter()->unique()->values();

        $accounts = 0;
        foreach (PaymentOption::query()->get(['addresses']) as $option) {
            $accounts += is_array($option->addresses) ? count(array_filter($option->addresses, 'is_string')) : 0;
        }

        return [
            [
                'key' => 'methods',
                'label' => 'Deposit methods',
                'value' => number_format((clone $all)->count()),
                'hint' => $currencies->count().' currenc'.($currencies->count() === 1 ? 'y' : 'ies'),
                'icon' => '⇩',
            ],
            [
                'key' => 'active',
                'label' => 'Accepting deposits',
                'value' => number_format((clone $active)->count()),
                'hint' => (clone $all)->where('status', false)->count().' paused',
                'icon' => '✓',
            ],
            [
                'key' => 'accounts',
                'label' => 'Deposit accounts',
                'value' => number_format($accounts),
                'hint' => 'Shown to users on the funding screen',
                'icon' => '▤',
            ],
            [
                'key' => 'currencies',
                'label' => 'Currencies',
                'value' => number_format($currencies->count()),
                'hint' => $currencies->take(4)->implode(' · ') ?: 'Nothing configured yet',
                'icon' => '¤',
            ],
        ];
    }

    private function chargeLabel(PaymentOption $option): string
    {
        $percent = rtrim(rtrim(number_format((float) $option->percent_charge, 2, '.', ''), '0'), '.');
        $fixed = $this->amount((float) $option->fixed_charge);
        $symbol = (string) ($option->symbol ?? '');

        if ((float) $option->percent_charge === 0.0 && (float) $option->fixed_charge === 0.0) {
            return 'No extra charge';
        }

        $parts = [];
        if ((float) $option->percent_charge > 0) {
            $parts[] = $percent.'%';
        }
        if ((float) $option->fixed_charge > 0) {
            $parts[] = $symbol.$fixed;
        }

        return implode(' + ', $parts);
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

        if (! in_array($filters['status'], ['all', 'active', 'paused'], true)) {
            $filters['status'] = 'all';
        }
        if (! in_array($filters['sort'], ['order', 'name', 'newest', 'oldest'], true)) {
            $filters['sort'] = 'order';
        }

        return $filters;
    }

    /**
     * @return array<int, string>
     */
    private function currencies(): array
    {
        return PaymentOption::query()
            ->distinct()->orderBy('currency')->pluck('currency')
            ->map(static fn ($currency): string => strtoupper((string) $currency))
            ->filter()->unique()->values()->all();
    }

    private function audit(string $action, PaymentOption $option, ?array $before, array $after): void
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
            'entity_type' => 'payment_option',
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
