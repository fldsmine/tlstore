<?php

namespace App\Http\Middleware;

use App\Features\AppUsage\Application\ClientProfile;
use App\Features\AppUsage\Application\RecordAppActivity;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records that a member used the app, and from which client.
 *
 * Runs after authentication on the member API, so every call — a dashboard
 * load, a task claim, a wallet refresh — is a heartbeat. The write itself is
 * throttled and never allowed to break a request: telemetry is not worth a 500.
 *
 * Impersonation sessions are skipped. An administrator looking through a
 * member's eyes is not that member using the app, and counting it would make
 * the reports lie about both reach and the platform split.
 */
final class RecordAppUsage
{
    public function __construct(private readonly RecordAppActivity $activity) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $user = $request->user();

        if (! $user instanceof User || $this->isImpersonation($user)) {
            return $response;
        }

        try {
            $this->activity->handle($user, ClientProfile::for($request) + [
                'ip' => $request->ip(),
            ]);
        } catch (\Throwable $error) {
            report($error);
        }

        return $response;
    }

    private function isImpersonation(User $user): bool
    {
        $token = $user->currentAccessToken();
        $name = is_object($token) && isset($token->name) ? (string) $token->name : '';

        return str_starts_with($name, 'admin-impersonation:');
    }
}
