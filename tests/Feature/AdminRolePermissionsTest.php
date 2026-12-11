<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Features\Admin\Support\AdminPermissions;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * One permission map (config/admin_permissions.php) for the console and the
 * admin API: the role enum, the route middleware, the controllers, the sidebar,
 * the overview and the "Roles & permissions" panel all read from it.
 */
class AdminRolePermissionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Country::query()->firstOrCreate(['code' => 'NG'], [
            'name' => 'Nigeria',
            'default_currency' => 'NGN',
            'is_available' => true,
        ]);
    }

    // -----------------------------------------------------------------------
    // The map itself
    // -----------------------------------------------------------------------

    public function test_the_permission_map_and_the_role_enum_agree(): void
    {
        $this->assertSame(AdminRole::values(), AdminPermissions::roles());
        $this->assertSame([
            'super_admin' => 'Super administrator',
            'admin' => 'Administrator',
            'content_admin' => 'Content administrator',
            'moderator' => 'Moderator',
            'finance' => 'Finance',
        ], AdminRole::labels());

        foreach (AdminPermissions::areas() as $area => $definition) {
            $this->assertNotEmpty($definition['roles'] ?? [], 'Area '.$area.' has no roles.');
            foreach ($definition['roles'] as $role) {
                $this->assertContains($role, AdminRole::values(), 'Area '.$area.' names an unknown role '.$role.'.');
            }
            $this->assertNotEmpty($definition['label'] ?? '', 'Area '.$area.' has no label.');
        }
    }

    public function test_every_generic_module_is_guarded_by_a_known_area(): void
    {
        $map = AdminPermissions::moduleMap();
        $areas = AdminPermissions::areas();

        foreach (array_keys((array) config('admin.modules')) as $module) {
            $this->assertArrayHasKey($module, $map, 'Module '.$module.' has no permission area.');
        }

        foreach ($map as $module => $area) {
            $this->assertArrayHasKey($area, $areas, 'Module '.$module.' points at unknown area '.$area.'.');
        }
    }

    public function test_the_console_routes_carry_the_role_middleware(): void
    {
        $expectations = [
            'admin.withdrawals.index' => 'withdrawals',
            'admin.campaigns.index' => 'campaigns',
            'admin.admins.index' => 'admins',
            'admin.admins.role' => 'admins.roles',
            'admin.review-campaigns.index' => 'review-campaigns',
            'admin.settings.index' => 'settings',
            'admin.gateway-balances.index' => 'gateway-balances',
            'admin.users.impersonate' => 'users.impersonate',
            'admin.app-usage.index' => 'app-usage',
        ];

        foreach ($expectations as $name => $area) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, 'Missing route '.$name.'.');
            $this->assertContains(
                'admin.role:'.$area,
                $route->gatherMiddleware(),
                $name.' is not guarded by admin.role:'.$area.'.',
            );
        }
    }

    // -----------------------------------------------------------------------
    // The API now enforces the same map
    // -----------------------------------------------------------------------

    public function test_the_admin_api_refuses_roles_outside_the_area(): void
    {
        // System settings: super administrators only.
        $this->actingAs($this->admin('moderator'), 'sanctum')
            ->getJson('/api/v1/admin/settings')
            ->assertForbidden();

        $this->actingAs($this->admin('finance'), 'sanctum')
            ->getJson('/api/v1/admin/settings')
            ->assertForbidden();

        $this->actingAs($this->admin('super_admin'), 'sanctum')
            ->getJson('/api/v1/admin/settings')
            ->assertOk();

        // Catalog writes: super/admin/content only.
        $this->actingAs($this->admin('moderator'), 'sanctum')
            ->getJson('/api/v1/admin/apps')
            ->assertForbidden();

        $this->actingAs($this->admin('content_admin'), 'sanctum')
            ->getJson('/api/v1/admin/apps')
            ->assertOk();

        $this->actingAs($this->admin('moderator'), 'sanctum')
            ->postJson('/api/v1/admin/ads', [])
            ->assertForbidden();

        // A content administrator may reach the same handler; its own
        // validation rejects the empty body with 422.
        $this->actingAs($this->admin('content_admin'), 'sanctum')
            ->postJson('/api/v1/admin/ads', [])
            ->assertUnprocessable();

        // Money queues: finance/admin/super only.
        $this->actingAs($this->admin('moderator'), 'sanctum')
            ->getJson('/api/v1/admin/moderation/withdrawals')
            ->assertForbidden();

        $this->actingAs($this->admin('finance'), 'sanctum')
            ->getJson('/api/v1/admin/moderation/withdrawals')
            ->assertOk();

        // Gateway balances stay super-only.
        $this->actingAs($this->admin('finance'), 'sanctum')
            ->getJson('/api/v1/admin/gateway-balances')
            ->assertForbidden();

        // Moderation queues: moderators and above.
        $this->actingAs($this->admin('finance'), 'sanctum')
            ->getJson('/api/v1/admin/moderation/reviews')
            ->assertForbidden();

        $this->actingAs($this->admin('moderator'), 'sanctum')
            ->getJson('/api/v1/admin/moderation/reviews')
            ->assertOk();
    }

    public function test_the_admin_api_users_endpoints_split_read_from_write(): void
    {
        $user = User::query()->create([
            'full_name' => 'Ada Nwosu',
            'username' => 'ada',
            'email' => 'ada@example.test',
            'country_code' => 'NG',
            'preferred_currency' => 'NGN',
            'wallet_currency' => 'NGN',
            'role' => 'reviewer',
            'status' => 'active',
        ]);

        // Moderators may read a user but not edit or impersonate one.
        $this->actingAs($this->admin('moderator'), 'sanctum')
            ->getJson('/api/v1/admin/users/'.$user->id)
            ->assertOk();

        $this->actingAs($this->admin('moderator'), 'sanctum')
            ->patchJson('/api/v1/admin/users/'.$user->id, ['full_name' => 'Changed Name'])
            ->assertForbidden();

        $this->actingAs($this->admin('moderator'), 'sanctum')
            ->postJson('/api/v1/admin/users/'.$user->id.'/impersonation')
            ->assertForbidden();

        $this->actingAs($this->admin('moderator'), 'sanctum')
            ->postJson('/api/v1/admin/users/'.$user->id.'/wallet-adjustments', [
                'wallet_type' => 'review',
                'direction' => 'credit',
                'amount_minor' => 100,
                'reason' => 'probe',
            ])
            ->assertForbidden();

        // Finance may move money, but still may not impersonate.
        $this->actingAs($this->admin('finance'), 'sanctum')
            ->postJson('/api/v1/admin/users/'.$user->id.'/wallet-adjustments', [
                'wallet_type' => 'review',
                'direction' => 'credit',
                'amount_minor' => 100,
                'currency' => 'NGN',
                'idempotency_key' => (string) Str::uuid(),
                'reason' => 'goodwill',
            ])
            ->assertCreated();

        $this->actingAs($this->admin('finance'), 'sanctum')
            ->postJson('/api/v1/admin/users/'.$user->id.'/impersonation')
            ->assertForbidden();
    }

    public function test_the_console_uses_the_same_rules_as_the_api(): void
    {
        $this->actingAs($this->admin('content_admin'), 'admin')
            ->get('/admin/withdrawals')
            ->assertForbidden();

        $this->actingAs($this->admin('moderator'), 'admin')
            ->get('/admin/review-campaigns')
            ->assertForbidden();

        $this->actingAs($this->admin('finance'), 'admin')
            ->get('/admin/campaigns')
            ->assertForbidden();

        $this->actingAs($this->admin('finance'), 'admin')
            ->get('/admin/withdrawals')
            ->assertOk();

        $this->actingAs($this->admin('content_admin'), 'admin')
            ->get('/admin/review-campaigns')
            ->assertOk();
    }

    public function test_admin_api_tokens_carry_an_expiry(): void
    {
        $admin = $this->admin('admin');

        $response = $this->postJson('/api/v1/admin/auth/login', [
            'email' => $admin->email,
            'password' => 'StrongPassword!2345',
        ])->assertOk();

        $expiresAt = $response->json('expires_at');
        $this->assertNotNull($expiresAt);
        $this->assertTrue(now()->addDays(29)->lessThan(\Carbon\Carbon::parse($expiresAt)));

        $token = $admin->tokens()->latest('id')->first();
        $this->assertNotNull($token?->expires_at, 'The stored admin token has no expiry.');
        $this->assertTrue($token->expires_at->isFuture());
    }

    // -----------------------------------------------------------------------
    // Role management on /admin/admins
    // -----------------------------------------------------------------------

    public function test_a_super_administrator_can_change_a_role_from_the_grid(): void
    {
        $super = $this->admin('super_admin');
        $target = $this->admin('moderator', 'Grace Bello');
        $target->createToken('console');

        $response = $this->actingAs($super, 'admin')
            ->patchJson('/admin/admins/'.$target->id.'/role', ['role' => 'finance'])
            ->assertOk();

        $response->assertJsonPath('record.role', 'finance');
        $response->assertJsonPath('record.role_label', 'Finance');
        $this->assertStringContainsString('Finance', (string) $response->json('message'));
        $this->assertStringContainsString('tokens were revoked', (string) $response->json('message'));

        $this->assertSame('finance', $target->refresh()->role);
        $this->assertSame(0, $target->tokens()->count(), 'The old token survived the role change.');

        $audit = AuditLog::query()->where('action', 'admin_account.role_changed')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame((string) $target->id, (string) $audit->entity_id);
        $this->assertSame(['role' => 'moderator'], $audit->before_values);
        $this->assertSame('finance', $audit->after_values['role']);
        $this->assertSame(1, (int) $audit->after_values['tokens_revoked']);
        $this->assertSame($super->id, $audit->actor_admin_id);
    }

    public function test_the_role_endpoint_is_a_no_op_when_the_role_is_unchanged(): void
    {
        $super = $this->admin('super_admin');
        $target = $this->admin('moderator');
        $token = $target->createToken('console');

        $this->actingAs($super, 'admin')
            ->patchJson('/admin/admins/'.$target->id.'/role', ['role' => 'moderator'])
            ->assertOk()
            ->assertJsonPath('message', $target->full_name.' is already a Moderator.');

        $this->assertSame(1, $target->tokens()->count(), 'An unchanged role must not revoke tokens.');
        $this->assertSame(0, AuditLog::query()->where('action', 'admin_account.role_changed')->count());
    }

    public function test_the_role_endpoint_refuses_self_demotion_and_unknown_roles(): void
    {
        $super = $this->admin('super_admin');

        $this->actingAs($super, 'admin')
            ->patchJson('/admin/admins/'.$super->id.'/role', ['role' => 'content_admin'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'You cannot remove your own super administrator access or deactivate yourself.');

        $this->actingAs($super, 'admin')
            ->patchJson('/admin/admins/'.$super->id.'/role', ['role' => 'owner'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');

        $this->actingAs($super, 'admin')
            ->patchJson('/admin/admins/'.$super->id.'/role', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');
    }

    public function test_only_super_administrators_can_reach_role_management(): void
    {
        $admin = $this->admin('admin');
        $target = $this->admin('moderator');

        $this->actingAs($admin, 'admin')->get('/admin/admins')->assertForbidden();

        $this->actingAs($admin, 'admin')
            ->patchJson('/admin/admins/'.$target->id.'/role', ['role' => 'finance'])
            ->assertForbidden();

        $this->assertSame('moderator', $target->refresh()->role);
    }

    public function test_the_drawer_edit_also_revokes_tokens_when_the_role_changes(): void
    {
        $super = $this->admin('super_admin');
        $target = $this->admin('moderator');
        $target->createToken('console');

        $this->actingAs($super, 'admin')
            ->patchJson('/admin/admins/'.$target->id, [
                'full_name' => $target->full_name,
                'email' => $target->email,
                'role' => 'content_admin',
                'status' => 'active',
            ])
            ->assertOk()
            ->assertJsonPath('record.role', 'content_admin');

        $this->assertSame(0, $target->tokens()->count());
    }

    public function test_the_roles_and_permissions_panel_is_rendered_for_super_administrators(): void
    {
        $this->actingAs($this->admin('super_admin'), 'admin')
            ->get('/admin/admins')
            ->assertOk()
            ->assertSee('Roles &amp; permissions', false)
            ->assertSee('Capability')
            ->assertSee('Wallet adjustments')
            ->assertSee('Change an administrator role')
            ->assertSee('Live gateway balances')
            ->assertSee('Module screens')
            ->assertSee('content.rank-levels');
    }

    // -----------------------------------------------------------------------
    // Role-filtered overview
    // -----------------------------------------------------------------------

    public function test_the_overview_only_shows_queues_the_role_can_open(): void
    {
        $content = $this->actingAs($this->admin('content_admin'), 'admin')->get('/admin')->assertOk();
        $content->assertDontSee('Withdrawals');
        $content->assertDontSee('Recent administrator activity');
        $content->assertDontSee('Gateway payments');

        $finance = $this->actingAs($this->admin('finance'), 'admin')->get('/admin')->assertOk();
        $finance->assertSee('Withdrawals');
        $finance->assertDontSee('App reviews');

        $moderator = $this->actingAs($this->admin('moderator'), 'admin')->get('/admin')->assertOk();
        $moderator->assertSee('App reviews');
        $moderator->assertDontSee('Gateway payments');
        $moderator->assertDontSee('Recent administrator activity');

        $super = $this->actingAs($this->admin('super_admin'), 'admin')->get('/admin')->assertOk();
        $super->assertSee('Recent administrator activity');
        $super->assertSee('Withdrawals');
        $super->assertSee('Gateway payments');
    }

    public function test_the_sidebar_follows_the_same_map(): void
    {
        $content = $this->actingAs($this->admin('content_admin'), 'admin')->get('/admin')->getContent();
        $this->assertStringContainsString(route('admin.review-campaigns.index'), $content);
        $this->assertStringNotContainsString(route('admin.withdrawals.index'), $content);
        $this->assertStringNotContainsString(route('admin.users.index'), $content);

        $finance = $this->actingAs($this->admin('finance'), 'admin')->get('/admin')->getContent();
        $this->assertStringContainsString(route('admin.withdrawals.index'), $finance);
        $this->assertStringNotContainsString(route('admin.review-campaigns.index'), $finance);
        $this->assertStringNotContainsString(route('admin.admins.index'), $finance);
    }

    // -----------------------------------------------------------------------

    private function admin(string $role, ?string $name = null): Admin
    {
        return Admin::query()->create([
            'full_name' => $name ?? ucfirst(str_replace('_', ' ', $role)).' Admin',
            'email' => $role.'-'.Str::lower(Str::random(8)).'@tlstore.test',
            'password' => 'StrongPassword!2345',
            'role' => $role,
            'status' => 'active',
        ]);
    }
}
