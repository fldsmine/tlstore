<?php

namespace App\Features\AppUsage\Application;

use App\Models\User;
use App\Models\UserLoginEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Records a sign-in, with the client it came from.
 *
 * Called from the places that mint a member token — password login, registration,
 * social login, the two-factor challenge, admin impersonation — so the console
 * can answer "how many people signed in, from the phone or the browser, and how".
 *
 * A failure here must never break a sign-in: the member still gets their token,
 * the report simply misses a row.
 */
final class RecordLoginEvent
{
    public function handle(User $user, Request $request, string $method): void
    {
        $profile = ClientProfile::for($request);

        try {
            UserLoginEvent::query()->create([
                'user_id' => $user->id,
                'platform' => $profile['platform'],
                'method' => $method,
                'app_version' => $profile['version'],
                'ip_address' => Str::limit((string) $request->ip(), 45, ''),
                'user_agent' => Str::limit((string) $request->userAgent(), 255, ''),
            ]);
        } catch (\Throwable $error) {
            report($error);
        }
    }
}
