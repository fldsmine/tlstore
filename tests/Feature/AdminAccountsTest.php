<?php

namespace Tests\Feature;

use App\Features\Admin\Http\Controllers\Web\AdminAccountAdminController;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Country;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Admin console → admin accounts: the standalone page that replaced the generic
 * `/admin/modules/admins` CRUD screen, including the guards that stop an
 * installation from locking itself out of its own console.
 */
class AdminAccountsTest extends TestCase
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
    // Removal of the generic module
    // -----------------------------------------------------------------------

    public function test_the_admins_module_is_gone_and_legacy_urls_forward(): void
    {
        $this->assertNull(config('admin.modules.admins'));

        $super = $this->admin('super_admin');
        $target = $this->admin('admin');

        $this->actingAs($super, 'admin')
            ->get('/admin/modules/admins')
            ->assertRedirect(route('admin.admins.index'));

        $this->actingAs($super, 'admin')
            ->get('/admin/modules/admins/create')
            ->assertRedirect(route('admin.admins.index'));

        $this->actingAs($super, 'admin')
            ->get('/admin/modules/admins/'.$target->id.'/edit')
            ->assertRedirect(route('admin.admins.index', ['edit' => $target->id]));
    }

    public function test_only_super_administrators_see_the_link(): void
    {
        $this->actingAs($this->admin('super_admin'), 'admin')
            ->get('/admin')
            ->assertOk()
            ->assertSee('/admin/admins', false)
            ->assertDontSee('/admin/modules/admins', false);

        $this->actingAs($this->admin('admin'), 'admin')
            ->get('/admin')
            ->assertOk()
            ->assertDontSee('/admin/admins', false);
    }

    // -----------------------------------------------------------------------
    // Page + access
    // -----------------------------------------------------------------------

    public function test_the_page_renders_for_super_administrators(): void
    {
        $this->actingAs($this->admin('super_admin'), 'admin')
            ->get('/admin/admins')
            ->assertOk()
            ->assertSee('Admin accounts')
            ->assertSee('optRoleField', false)
            ->assertSee('js/admin/admin-accounts.js', false);
    }

    public function test_every_other_role_is_forbidden(): void
    {
        foreach (['admin', 'content_admin', 'moderator', 'finance'] as $role) {
            $this->actingAs($this->admin($role), 'admin')
                ->get('/admin/admins')
                ->assertForbidden();

            $this->actingAs($this->admin($role), 'admin')
                ->getJson('/admin/admins/data')
                ->assertForbidden();
        }
    }

    public function test_guests_are_sent_to_the_console_login(): void
    {
        $this->get('/admin/admins')->assertRedirect();
        $this->getJson('/admin/admins/data')->assertRedirect();
    }

    // -----------------------------------------------------------------------
    // Read
    // -----------------------------------------------------------------------

    public function test_the_data_endpoint_returns_rows_stats_and_roles(): void
    {
        $super = $this->admin('super_admin', 'Ada Nwosu');
        $other = $this->admin('moderator', 'Grace Bello');
        $other->forceFill(['last_login_at' => now()->subHours(2)])->save();

        $payload = $this->actingAs($super, 'admin')
            ->getJson('/admin/admins/data')
            ->assertOk()
            ->json();

        $this->assertCount(2, $payload['rows']);

        $self = $this->rowFor($payload['rows'], $super->id);
        $this->assertTrue($self['is_self']);
        $this->assertSame('Super administrator', $self['role_label']);
        $this->assertSame('gold', $self['role_tone']);
        $this->assertSame('AN', $self['initials']);
        $this->assertSame('Never signed in', $self['last_login_ago']);
        $this->assertFalse($self['can_delete']);
        $this->assertFalse($self['can_deactivate']);

        $moderator = $this->rowFor($payload['rows'], $other->id);
        $this->assertFalse($moderator['is_self']);
        $this->assertSame('Moderator', $moderator['role_label']);
        $this->assertSame('2 hours ago', $moderator['last_login_ago']);
        $this->assertTrue($moderator['can_delete']);
        $this->assertTrue($moderator['can_deactivate']);

        $this->assertSame(['all' => 2, 'active' => 2, 'inactive' => 0], $payload['status_counts']);
        $this->assertSame($super->id, $payload['me']);
        $this->assertArrayHasKey('super_admin', $payload['roles']);
        $this->assertArrayHasKey('finance', $payload['roles']);
        $this->assertSame('Signed in (30 days)', $payload['stats'][3]['label']);
        $this->assertSame('1', $payload['stats'][3]['value']);
    }

    public function test_filters_narrow_by_role_status_and_search_term(): void
    {
        $super = $this->admin('super_admin', 'Ada Nwosu');
        $finance = $this->admin('finance', 'Grace Bello');
        $moderator = $this->admin('moderator', 'Chidi Okeke');
        $moderator->forceFill(['status' => 'inactive'])->save();

        $byRole = $this->actingAs($super, 'admin')
            ->getJson('/admin/admins/data?role=finance')
            ->json('rows');
        $this->assertSame([$finance->id], array_column($byRole, 'id'));

        $inactive = $this->actingAs($super, 'admin')
            ->getJson('/admin/admins/data?status=inactive')
            ->json('rows');
        $this->assertSame([$moderator->id], array_column($inactive, 'id'));

        $search = $this->actingAs($super, 'admin')
            ->getJson('/admin/admins/data?q=grace')
            ->json('rows');
        $this->assertSame([$finance->id], array_column($search, 'id'));

        $unknown = $this->actingAs($super, 'admin')
            ->getJson('/admin/admins/data?role=wizard&status=nope&sort=sideways')
            ->json();
        $this->assertSame('', $unknown['filters']['role']);
        $this->assertSame('all', $unknown['filters']['status']);
        $this->assertSame('newest', $unknown['filters']['sort']);
        $this->assertCount(3, $unknown['rows']);
    }

    public function test_rows_sort_by_name_and_last_sign_in(): void
    {
        $super = $this->admin('super_admin', 'Zara Super');
        $alpha = $this->admin('admin', 'Alpha Admin');
        $recent = $this->admin('finance', 'Mike Finance');
        $recent->forceFill(['last_login_at' => now()])->save();

        $byName = $this->actingAs($super, 'admin')
            ->getJson('/admin/admins/data?sort=name')
            ->json('rows');
        $this->assertSame(['Alpha Admin', 'Mike Finance', 'Zara Super'], array_column($byName, 'name'));

        $byLogin = $this->actingAs($super, 'admin')
            ->getJson('/admin/admins/data?sort=login')
            ->json('rows');
        $this->assertSame($recent->id, $byLogin[0]['id']);

        $this->assertNotNull($alpha->id);
    }

    public function test_the_show_endpoint_returns_the_record_editable_fields(): void
    {
        $super = $this->admin('super_admin');
        $target = $this->admin('content_admin', 'Grace Bello');

        $record = $this->actingAs($super, 'admin')
            ->getJson('/admin/admins/'.$target->id)
            ->assertOk()
            ->json('record');

        $this->assertSame('Grace Bello', $record['name']);
        $this->assertSame($target->email, $record['email']);
        $this->assertSame('content_admin', $record['role']);
        $this->assertSame('active', $record['status']);
        $this->assertArrayHasKey('roles', $record);
        $this->assertArrayHasKey('statuses', $record);
        $this->assertArrayNotHasKey('password', $record);
    }

    // -----------------------------------------------------------------------
    // Create
    // -----------------------------------------------------------------------

    public function test_creating_an_account_hashes_the_password_and_audits(): void
    {
        $super = $this->admin('super_admin');

        $response = $this->actingAs($super, 'admin')
            ->postJson('/admin/admins', [
                'full_name' => '  Grace Bello  ',
                'email' => 'Grace.Bello@TLStore.test',
                'password' => 'VeryStrongPassword42',
                'role' => 'content_admin',
                'status' => 'active',
            ])
            ->assertCreated()
            ->json();

        $this->assertSame('Grace Bello can now sign in to the admin console.', $response['message']);

        $created = Admin::query()->where('email', 'grace.bello@tlstore.test')->firstOrFail();
        $this->assertSame('Grace Bello', $created->full_name);
        $this->assertSame('content_admin', $created->role);
        $this->assertSame('active', $created->status);
        $this->assertTrue(Hash::check('VeryStrongPassword42', $created->password));
        $this->assertNotSame('VeryStrongPassword42', $created->password);

        $audit = AuditLog::query()->where('action', 'admin_account.created')->firstOrFail();
        $this->assertSame('admin', $audit->entity_type);
        $this->assertSame((string) $created->id, (string) $audit->entity_id);
        $this->assertSame($super->id, $audit->actor_admin_id);
        $this->assertArrayNotHasKey('password', $audit->after_values);
    }

    public function test_creation_validation_rejects_weak_and_duplicate_input(): void
    {
        $super = $this->admin('super_admin');
        $existing = $this->admin('admin');

        $this->actingAs($super, 'admin')
            ->postJson('/admin/admins', [
                'full_name' => '',
                'email' => $existing->email,
                'password' => 'short',
                'role' => 'wizard',
                'status' => 'sleeping',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['full_name', 'email', 'password', 'role', 'status']);

        $this->assertSame(2, Admin::query()->count());
    }

    public function test_an_eight_character_password_is_enough_for_a_new_admin(): void
    {
        $super = $this->admin('super_admin');

        $this->actingAs($super, 'admin')
            ->postJson('/admin/admins', [
                'full_name' => 'Eight Char',
                'email' => 'eight.char@tlstore.test',
                'password' => 'eight888',
                'role' => 'content_admin',
                'status' => 'active',
            ])
            ->assertCreated();

        $created = Admin::query()->where('email', 'eight.char@tlstore.test')->firstOrFail();
        $this->assertTrue(Hash::check('eight888', $created->password));
    }

    public function test_account_creation_is_rate_limited(): void
    {
        $super = $this->admin('super_admin');

        for ($attempt = 1; $attempt <= 20; $attempt++) {
            $this->actingAs($super, 'admin')
                ->postJson('/admin/admins', [
                    'full_name' => 'Bulk '.$attempt,
                    'email' => 'bulk'.$attempt.'@tlstore.test',
                    'password' => 'VeryStrongPassword42',
                    'role' => 'admin',
                    'status' => 'active',
                ])
                ->assertCreated();
        }

        $this->actingAs($super, 'admin')
            ->postJson('/admin/admins', [
                'full_name' => 'Too Many',
                'email' => 'toomany@tlstore.test',
                'password' => 'VeryStrongPassword42',
                'role' => 'admin',
                'status' => 'active',
            ])
            ->assertStatus(429);
    }

    // -----------------------------------------------------------------------
    // Update
    // -----------------------------------------------------------------------

    public function test_updating_an_account_keeps_the_password_when_it_is_blank(): void
    {
        $super = $this->admin('super_admin');
        $target = $this->admin('moderator', 'Grace Bello', 'OriginalPassword42');

        $this->actingAs($super, 'admin')
            ->patchJson('/admin/admins/'.$target->id, [
                'full_name' => 'Grace Bello-Okafor',
                'email' => $target->email,
                'role' => 'finance',
                'status' => 'active',
                'password' => '',
            ])
            ->assertOk()
            ->assertJsonPath('record.name', 'Grace Bello-Okafor')
            ->assertJsonPath('record.role', 'finance');

        $target->refresh();
        $this->assertSame('Grace Bello-Okafor', $target->full_name);
        $this->assertSame('finance', $target->role);
        $this->assertTrue(Hash::check('OriginalPassword42', $target->password));

        $audit = AuditLog::query()->where('action', 'admin_account.updated')->firstOrFail();
        $this->assertSame('moderator', $audit->before_values['role']);
        $this->assertSame('finance', $audit->after_values['role']);
        $this->assertArrayNotHasKey('password', $audit->after_values);
    }

    public function test_changing_a_password_revokes_tokens_and_logs_the_change_without_the_value(): void
    {
        $super = $this->admin('super_admin');
        $target = $this->admin('moderator', 'Grace Bello', 'OriginalPassword42');
        $target->createToken('console');
        $this->assertSame(1, $target->tokens()->count());

        $this->actingAs($super, 'admin')
            ->patchJson('/admin/admins/'.$target->id, [
                'full_name' => 'Grace Bello',
                'email' => $target->email,
                'role' => 'moderator',
                'status' => 'active',
                'password' => 'BrandNewPassword42',
            ])
            ->assertOk();

        $this->assertTrue(Hash::check('BrandNewPassword42', $target->refresh()->password));
        $this->assertSame(0, $target->tokens()->count());

        $audit = AuditLog::query()->where('action', 'admin_account.updated')->firstOrFail();
        $this->assertSame('changed', $audit->after_values['password']);
        $this->assertStringNotContainsString('BrandNewPassword42', json_encode($audit->after_values));
    }

    public function test_a_short_password_is_rejected_on_update(): void
    {
        $super = $this->admin('super_admin');
        $target = $this->admin('moderator');

        $this->actingAs($super, 'admin')
            ->patchJson('/admin/admins/'.$target->id, [
                'full_name' => $target->full_name,
                'email' => $target->email,
                'role' => $target->role,
                'status' => $target->status,
                'password' => 'short12',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');
    }

    public function test_deactivating_through_the_edit_form_revokes_tokens(): void
    {
        $super = $this->admin('super_admin');
        $target = $this->admin('moderator');
        $target->createToken('console');

        $this->actingAs($super, 'admin')
            ->patchJson('/admin/admins/'.$target->id, [
                'full_name' => $target->full_name,
                'email' => $target->email,
                'role' => $target->role,
                'status' => 'inactive',
            ])
            ->assertOk();

        $this->assertSame('inactive', $target->refresh()->status);
        $this->assertSame(0, $target->tokens()->count());
    }

    // -----------------------------------------------------------------------
    // Lockout guards
    // -----------------------------------------------------------------------

    public function test_you_cannot_demote_yourself(): void
    {
        $super = $this->admin('super_admin');
        $this->admin('super_admin');

        $this->actingAs($super, 'admin')
            ->patchJson('/admin/admins/'.$super->id, [
                'full_name' => $super->full_name,
                'email' => $super->email,
                'role' => 'admin',
                'status' => 'active',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'You cannot remove your own super administrator access or deactivate yourself.');

        $this->assertSame('super_admin', $super->refresh()->role);
    }

    public function test_you_cannot_deactivate_yourself(): void
    {
        $super = $this->admin('super_admin');

        $this->actingAs($super, 'admin')
            ->postJson('/admin/admins/'.$super->id.'/toggle')
            ->assertStatus(422)
            ->assertJsonPath('message', 'You cannot remove your own super administrator access or deactivate yourself.');

        $this->assertSame('active', $super->refresh()->status);
    }

    public function test_you_cannot_delete_yourself(): void
    {
        $super = $this->admin('super_admin');

        $this->actingAs($super, 'admin')
            ->deleteJson('/admin/admins/'.$super->id)
            ->assertStatus(422)
            ->assertJsonPath('message', 'You cannot delete the account you are signed in with.');

        $this->assertNotNull($super->fresh());
    }

    public function test_the_last_active_super_administrator_cannot_lose_access(): void
    {
        // The page already refuses self-demotion, so the "last one" branch is the
        // safety net for callers that are not the account being edited (a stale
        // session, a console command, a future bulk action). Exercise it directly.
        $last = $this->admin('super_admin');
        $guard = new ReflectionMethod(AdminAccountAdminController::class, 'guardLockout');
        $guard->setAccessible(true);
        $controller = new AdminAccountAdminController();

        $this->assertSame(
            'This is the last active super administrator. Promote another account first so the console stays reachable.',
            $guard->invoke($controller, $last, 0, 'admin', 'active', 'save'),
        );

        $this->assertSame(
            'This is the last active super administrator. Promote another account first so the console stays reachable.',
            $guard->invoke($controller, $last, 0, 'super_admin', 'inactive', 'deactivate'),
        );

        // With a second active super administrator the change is allowed.
        $this->admin('super_admin');
        $this->assertNull($guard->invoke($controller, $last, 0, 'admin', 'active', 'save'));
    }

    public function test_demoting_an_extra_super_administrator_is_allowed(): void
    {
        $super = $this->admin('super_admin');
        $other = $this->admin('super_admin');

        $this->actingAs($super, 'admin')
            ->patchJson('/admin/admins/'.$other->id, [
                'full_name' => $other->full_name,
                'email' => $other->email,
                'role' => 'admin',
                'status' => 'active',
            ])
            ->assertOk()
            ->assertJsonPath('record.role_label', 'Administrator');

        $this->assertSame('admin', $other->refresh()->role);
    }

    // -----------------------------------------------------------------------
    // Toggle / delete
    // -----------------------------------------------------------------------

    public function test_toggling_an_account_off_revokes_tokens_and_audits(): void
    {
        $super = $this->admin('super_admin');
        $target = $this->admin('moderator', 'Grace Bello');
        $target->createToken('console');

        $this->actingAs($super, 'admin')
            ->postJson('/admin/admins/'.$target->id.'/toggle')
            ->assertOk()
            ->assertJsonPath('record.status', 'inactive')
            ->assertJsonPath('message', 'Grace Bello was deactivated and their API tokens were revoked.');

        $this->assertSame('inactive', $target->refresh()->status);
        $this->assertSame(0, $target->tokens()->count());

        $this->actingAs($super, 'admin')
            ->postJson('/admin/admins/'.$target->id.'/toggle')
            ->assertOk()
            ->assertJsonPath('record.status', 'active')
            ->assertJsonPath('message', 'Grace Bello can sign in again.');

        $this->assertSame(2, AuditLog::query()->where('action', 'admin_account.toggled')->count());
    }

    public function test_deleting_an_account_removes_it_and_audits(): void
    {
        $super = $this->admin('super_admin');
        $target = $this->admin('moderator', 'Grace Bello');
        $target->createToken('console');
        $id = $target->id;

        $this->actingAs($super, 'admin')
            ->deleteJson('/admin/admins/'.$id)
            ->assertOk()
            ->assertJsonPath('message', 'Grace Bello no longer has console access.');

        $this->assertNull(Admin::query()->find($id));

        $audit = AuditLog::query()->where('action', 'admin_account.deleted')->firstOrFail();
        $this->assertSame('admin', $audit->entity_type);
        $this->assertSame((string) $id, (string) $audit->entity_id);
        $this->assertSame('Grace Bello', $audit->before_values['full_name']);
        $this->assertSame($super->id, $audit->actor_admin_id);
    }

    public function test_a_missing_account_returns_not_found(): void
    {
        $super = $this->admin('super_admin');

        $this->actingAs($super, 'admin')->getJson('/admin/admins/999')->assertNotFound();
        $this->actingAs($super, 'admin')->patchJson('/admin/admins/999', [])->assertNotFound();
        $this->actingAs($super, 'admin')->deleteJson('/admin/admins/999')->assertNotFound();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function rowFor(array $rows, int $id): array
    {
        foreach ($rows as $row) {
            if ((int) $row['id'] === $id) {
                return $row;
            }
        }

        $this->fail('No row for admin '.$id);
    }

    private function admin(string $role, ?string $name = null, string $password = 'StrongPassword!2345'): Admin
    {
        return Admin::query()->create([
            'full_name' => $name ?? ucfirst(str_replace('_', ' ', $role)).' Admin',
            'email' => $role.'-'.Str::lower(Str::random(8)).'@tlstore.test',
            'password' => $password,
            'role' => $role,
            'status' => 'active',
        ]);
    }
}
