<?php

namespace App\Http\Middleware;

use App\Features\Admin\Support\AdminPermissions;
use App\Models\Admin;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route-level role gate for the admin console and the admin API.
 *
 * Usage: `->middleware('admin.role:withdrawals')`, or several areas at once
 * (`admin.role:content,review-campaigns`) when either is enough. The areas are
 * defined in config/admin_permissions.php, so this middleware and the
 * controllers cannot drift apart.
 */
class EnsureAdminRole
{
    public function handle(Request $request, Closure $next, string ...$areas): Response
    {
        $admin = $this->admin($request);
        $role = is_string($admin?->role ?? null) ? (string) $admin->role : null;

        $allowed = $areas !== [] && array_filter(
            $areas,
            static fn (string $area): bool => AdminPermissions::allows($role, $area),
        ) !== [];

        if (! $allowed) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Your administrator role cannot use this area.',
                ], 403);
            }

            abort(403, 'Your administrator role cannot use this area.');
        }

        return $next($request);
    }

    private function admin(Request $request): ?Admin
    {
        $candidate = $request->user();

        if ($candidate instanceof Admin) {
            return $candidate;
        }

        $sessionAdmin = Auth::guard('admin')->user();

        return $sessionAdmin instanceof Admin ? $sessionAdmin : null;
    }
}
