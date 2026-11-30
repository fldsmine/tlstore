<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Enums\AdminRole;
use App\Features\Admin\Support\AdminPermissions;
use App\Models\Admin;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Standalone administrator-accounts page, replacing the generic
 * `/admin/modules/admins` CRUD screen.
 *
 * Only super administrators may open it (the module had the same rule). The
 * page guards the ways an installation can lock itself out: you cannot demote,
 * deactivate or delete yourself, and the last active super administrator can
 * never be demoted, deactivated or deleted. Password changes and deactivations
 * revoke the account's API tokens.
 */
final class AdminAccountAdminController
{
    /** The area that guards this page (config/admin_permissions.php). */
    private const AREA = 'admins';

    private const STATUSES = ['active', 'inactive'];

    public function index(): View
    {
        $this->authorizeAccess();

        return view('admin.admin-accounts.index', [
            'title' => 'Admin accounts',
            'admin' => Auth::guard('admin')->user(),
            'roles' => AdminRole::labels(),
            'statuses' => ['active' => 'Active', 'inactive' => 'Inactive'],
            'matrix' => AdminPermissions::matrix(),
            'roleSummaries' => $this->roleSummaries(),
            'moduleAccess' => $this->moduleAccess(),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $filters = $this->filters($request);
        $query = Admin::query();

        if ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }
        if ($filters['role'] !== '') {
            $query->where('role', $filters['role']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.$filters['q'].'%';
            $query->where(function ($nested) use ($term): void {
                $nested->where('full_name', 'like', $term)->orWhere('email', 'like', $term);
            });
        }

        match ($filters['sort']) {
            'name' => $query->orderBy('full_name'),
            'newest' => $query->orderByDesc('created_at')->orderByDesc('id'),
            'login' => $query->orderByDesc('last_login_at'),
            default => $query->orderByDesc('id'),
        };

        $me = (int) (Auth::guard('admin')->id() ?? 0);
        $admins = $query->get();
        $rows = $admins->map(fn (Admin $admin): array => $this->row($admin, $me))->values()->all();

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
                'all' => Admin::query()->count(),
                'active' => Admin::query()->where('status', 'active')->count(),
                'inactive' => Admin::query()->where('status', 'inactive')->count(),
            ],
            'filters' => $filters,
            'roles' => AdminRole::labels(),
            'me' => $me,
        ]);
    }

    public function show(int $account): JsonResponse
    {
        $this->authorizeAccess();

        $record = Admin::query()->findOrFail($account);

        return response()->json(['record' => $this->record($record)]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:180'],
            'email' => ['required', 'email:rfc', 'max:191', 'unique:admins,email'],
            'password' => ['required', 'string', 'min:14', 'max:255'],
            'role' => ['required', 'string', 'in:'.implode(',', AdminRole::values())],
            'status' => ['required', 'string', 'in:'.implode(',', self::STATUSES)],
        ]);

        $data['full_name'] = trim($data['full_name']);
        $data['email'] = strtolower(trim($data['email']));

        $record = DB::transaction(function () use ($data): Admin {
            $record = Admin::query()->create($data);
            $this->audit('admin_account.created', (int) $record->id, null, [
                'full_name' => $record->full_name,
                'email' => $record->email,
                'role' => $record->role,
                'status' => $record->status,
            ]);

            return $record;
        });

        return response()->json([
            'message' => $record->full_name.' can now sign in to the admin console.',
            'record' => $this->record($record),
            'stats' => $this->stats(),
        ], 201);
    }

    public function update(Request $request, int $account): JsonResponse
    {
        $this->authorizeAccess();

        $record = Admin::query()->findOrFail($account);
        $me = (int) (Auth::guard('admin')->id() ?? 0);

        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:180'],
            'email' => ['required', 'email:rfc', 'max:191', 'unique:admins,email,'.$record->id],
            'password' => ['nullable', 'string', 'min:14', 'max:255'],
            'role' => ['required', 'string', 'in:'.implode(',', AdminRole::values())],
            'status' => ['required', 'string', 'in:'.implode(',', self::STATUSES)],
        ]);

        $data['full_name'] = trim($data['full_name']);
        $data['email'] = strtolower(trim($data['email']));

        if ($guard = $this->guardLockout($record, $me, $data['role'], $data['status'], 'save')) {
            return response()->json(['message' => $guard], 422);
        }

        $passwordChanged = isset($data['password']) && trim((string) $data['password']) !== '';
        if (! $passwordChanged) {
            unset($data['password']);
        }

        DB::transaction(function () use ($record, $data, $passwordChanged): void {
            $before = $record->only(['full_name', 'email', 'role', 'status']);
            $roleChanged = (string) $before['role'] !== (string) $data['role'];
            $record->fill($data)->save();

            if ($passwordChanged || $roleChanged || $record->status !== 'active') {
                $record->tokens()->delete();
            }

            $this->audit('admin_account.updated', (int) $record->id, $before, array_merge(
                $record->only(['full_name', 'email', 'role', 'status']),
                $passwordChanged ? ['password' => 'changed'] : [],
            ));
        });

        return response()->json([
            'message' => $record->full_name.' updated.',
            'record' => $this->record($record->refresh()),
            'stats' => $this->stats(),
        ]);
    }

    /**
     * Change one account's role from the grid. The whole page is super-admin
     * only; this endpoint also answers 403 for anyone else so the guard does not
     * depend on the page that rendered the control.
     */
    public function role(Request $request, int $account): JsonResponse
    {
        $this->authorizeAccess();
        abort_unless(AdminPermissions::allows((string) (Auth::guard('admin')->user()?->role ?? ''), 'admins.roles'), 403);

        $record = Admin::query()->findOrFail($account);
        $me = (int) (Auth::guard('admin')->id() ?? 0);

        $data = $request->validate([
            'role' => ['required', 'string', 'in:'.implode(',', AdminRole::values())],
        ]);

        $before = (string) $record->role;
        $role = (string) $data['role'];

        if ($before === $role) {
            return response()->json([
                'message' => $record->full_name.' is already a '.AdminRole::labelFor($role).'.',
                'record' => $this->record($record),
                'stats' => $this->stats(),
            ]);
        }

        if ($guard = $this->guardLockout($record, $me, $role, (string) $record->status, 'role')) {
            return response()->json(['message' => $guard], 422);
        }

        DB::transaction(function () use ($record, $role, $before): void {
            $record->role = $role;
            $record->save();
            $revoked = $record->tokens()->delete();

            $this->audit('admin_account.role_changed', (int) $record->id, ['role' => $before], [
                'role' => $role,
                'tokens_revoked' => $revoked,
            ]);
        });

        return response()->json([
            'message' => $record->full_name.' is now a '.AdminRole::labelFor($role).'; their API tokens were revoked.',
            'record' => $this->record($record->refresh()),
            'stats' => $this->stats(),
        ]);
    }

    public function toggle(int $account): JsonResponse
    {
        $this->authorizeAccess();

        $record = Admin::query()->findOrFail($account);
        $me = (int) (Auth::guard('admin')->id() ?? 0);
        $status = $record->status === 'active' ? 'inactive' : 'active';

        if ($guard = $this->guardLockout($record, $me, (string) $record->role, $status, 'deactivate')) {
            return response()->json(['message' => $guard], 422);
        }

        DB::transaction(function () use ($record, $status): void {
            $record->status = $status;
            $record->save();

            if ($status !== 'active') {
                $record->tokens()->delete();
            }

            $this->audit('admin_account.toggled', (int) $record->id, ['status' => $status === 'active' ? 'inactive' : 'active'], ['status' => $status]);
        });

        return response()->json([
            'message' => $status === 'active'
                ? $record->full_name.' can sign in again.'
                : $record->full_name.' was deactivated and their API tokens were revoked.',
            'record' => $this->record($record->refresh()),
            'stats' => $this->stats(),
        ]);
    }

    public function destroy(int $account): JsonResponse
    {
        $this->authorizeAccess();

        $record = Admin::query()->findOrFail($account);
        $me = (int) (Auth::guard('admin')->id() ?? 0);

        if ($guard = $this->guardLockout($record, $me, (string) $record->role, 'inactive', 'delete')) {
            return response()->json(['message' => $guard], 422);
        }

        $name = $record->full_name;

        DB::transaction(function () use ($record): void {
            $before = $record->only(['full_name', 'email', 'role', 'status']);
            $record->tokens()->delete();
            $this->audit('admin_account.deleted', (int) $record->id, $before, ['reason' => 'Removed from the admin accounts page']);
            $record->delete();
        });

        return response()->json([
            'message' => $name.' no longer has console access.',
            'stats' => $this->stats(),
        ]);
    }

    // -----------------------------------------------------------------------
    // Guards, payloads, helpers
    // -----------------------------------------------------------------------

    /**
     * Reasons an edit would lock the installation out of its own console.
     */
    private function guardLockout(Admin $record, int $me, string $role, string $status, string $action): ?string
    {
        $isSelf = (int) $record->id === $me;

        if ($isSelf && $action === 'delete') {
            return 'You cannot delete the account you are signed in with.';
        }
        if ($isSelf && ($role !== 'super_admin' || $status !== 'active')) {
            return 'You cannot remove your own super administrator access or deactivate yourself.';
        }

        $wasActiveSuper = $record->role === 'super_admin' && $record->status === 'active';
        $staysActiveSuper = $role === 'super_admin' && $status === 'active';

        if ($wasActiveSuper && ! $staysActiveSuper) {
            $others = Admin::query()->where('role', 'super_admin')->where('status', 'active')->whereKeyNot($record->id)->count();
            if ($others === 0) {
                return 'This is the last active super administrator. Promote another account first so the console stays reachable.';
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Admin $admin, int $me): array
    {
        $isSelf = (int) $admin->id === $me;
        $role = (string) $admin->role;
        $status = (string) $admin->status;

        return [
            'id' => (int) $admin->id,
            'name' => (string) $admin->full_name,
            'email' => (string) $admin->email,
            'initials' => $this->initials((string) $admin->full_name),
            'role' => $role,
            'role_label' => AdminRole::labelFor($role),
            'role_tone' => $role === 'super_admin' ? 'gold' : ($role === 'admin' ? 'green' : 'muted'),
            'status' => $status,
            'status_label' => ucfirst($status),
            'status_tone' => $status === 'active' ? 'green' : 'red',
            'active' => $status === 'active',
            'is_self' => $isSelf,
            'last_login' => $admin->last_login_at?->format('d M Y H:i'),
            'last_login_ago' => $admin->last_login_at?->diffForHumans() ?? 'Never signed in',
            'created_at' => $admin->created_at?->format('d M Y'),
            'can_delete' => ! $isSelf,
            'can_deactivate' => ! $isSelf && $status === 'active',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function record(Admin $admin): array
    {
        return array_merge($this->row($admin, (int) (Auth::guard('admin')->id() ?? 0)), [
            'roles' => AdminRole::labels(),
            'statuses' => ['active' => 'Active', 'inactive' => 'Inactive'],
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function stats(): array
    {
        $all = Admin::query();
        $active = Admin::query()->where('status', 'active');
        $since = now()->subDays(30);

        return [
            [
                'key' => 'accounts',
                'label' => 'Admin accounts',
                'value' => number_format((clone $all)->count()),
                'hint' => (clone $all)->where('status', 'inactive')->count().' inactive',
                'icon' => '♙',
            ],
            [
                'key' => 'active',
                'label' => 'Active',
                'value' => number_format((clone $active)->count()),
                'hint' => 'Can sign in to the console',
                'icon' => '✓',
            ],
            [
                'key' => 'super',
                'label' => 'Super administrators',
                'value' => number_format((clone $active)->where('role', 'super_admin')->count()),
                'hint' => 'Full access, including this page',
                'icon' => '★',
            ],
            [
                'key' => 'recent',
                'label' => 'Signed in (30 days)',
                'value' => number_format((clone $all)->where('last_login_at', '>=', $since)->count()),
                'hint' => 'Last console activity',
                'icon' => '◷',
            ],
        ];
    }

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $initials = '';
        foreach (array_slice($parts, 0, 2) as $part) {
            $initials .= mb_strtoupper(mb_substr($part, 0, 1));
        }

        return $initials !== '' ? $initials : '?';
    }

    /**
     * @return array<string, string>
     */
    private function filters(Request $request): array
    {
        $filters = [
            'q' => trim((string) $request->query('q', '')),
            'status' => (string) $request->query('status', 'all'),
            'role' => (string) $request->query('role', ''),
            'sort' => (string) $request->query('sort', 'newest'),
        ];

        if (! in_array($filters['status'], ['all', 'active', 'inactive'], true)) {
            $filters['status'] = 'all';
        }
        if ($filters['role'] !== '' && ! AdminRole::isKnown($filters['role'])) {
            $filters['role'] = '';
        }
        if (! in_array($filters['sort'], ['newest', 'name', 'login'], true)) {
            $filters['sort'] = 'newest';
        }

        return $filters;
    }

    /**
     * Everything the "Roles & permissions" panel needs about the roles.
     *
     * @return array<int, array<string, mixed>>
     */
    private function roleSummaries(): array
    {
        $counts = Admin::query()
            ->selectRaw('role, COUNT(*) as aggregate')
            ->groupBy('role')
            ->pluck('aggregate', 'role');

        $summaries = [];
        foreach (AdminRole::cases() as $role) {
            $summaries[] = [
                'value' => $role->value,
                'label' => $role->label(),
                'summary' => $role->summary(),
                'count' => (int) ($counts[$role->value] ?? 0),
            ];
        }

        return $summaries;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function moduleAccess(): array
    {
        $modules = [];

        foreach (AdminPermissions::moduleMap() as $module => $area) {
            $definition = config('admin.modules.'.$module);
            $modules[] = [
                'key' => (string) $module,
                'label' => is_array($definition) ? (string) ($definition['label'] ?? $module) : ucfirst(str_replace('-', ' ', (string) $module)),
                'area' => (string) $area,
                'roles' => AdminPermissions::areaRoles((string) $area),
            ];
        }

        return $modules;
    }

    private function audit(string $action, int $id, ?array $before, array $after): void
    {
        /** @var Admin|null $admin */
        $admin = Auth::guard('admin')->user();

        AuditLog::query()->create([
            'actor_admin_id' => $admin?->id,
            'action' => $action,
            'entity_type' => 'admin',
            'entity_id' => (string) $id,
            'before_values' => $before,
            'after_values' => $after,
            'created_at' => now(),
        ]);
    }

    private function authorizeAccess(): void
    {
        abort_unless(AdminPermissions::allows(Auth::guard('admin')->user()?->role, self::AREA), 403);
    }
}
