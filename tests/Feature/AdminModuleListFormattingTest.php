<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\ReferralAttribution;
use App\Models\ReferralCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The generic module list at `/admin/modules/{module}`.
 *
 * Every column is printed straight off the model, so datetimes used to fall
 * through the "is object" branch and show up as
 * `2026-11-22T06:20:26.000000Z` (referrals, social follow rewards, VAS orders,
 * audit log, …). They are now formatted like the rest of the console —
 * `22 Nov 2026, 06:20` — inside a `<time>` element that keeps the exact value
 * and a relative hint.
 */
class AdminModuleListFormattingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // users.country_code is a foreign key to countries.code.
        Country::query()->firstOrCreate(['code' => 'NG'], [
            'name' => 'Nigeria',
            'default_currency' => 'NGN',
            'is_available' => true,
        ]);
    }

    public function test_an_audit_log_timestamp_is_rendered_as_a_readable_datetime(): void
    {
        AuditLog::query()->create([
            'audit_key' => (string) Str::uuid(),
            'action' => 'admin.record_updated',
            'entity_type' => 'LegalDocument',
            'entity_id' => '1',
            'created_at' => Carbon::parse('2026-11-22 06:20:26'),
        ]);

        $this->actingAs($this->admin('super_admin'), 'admin')
            ->get(route('admin.modules.index', 'audit-logs'))
            ->assertOk()
            ->assertSee('22 Nov 2026, 06:20', false)
            // The machine-readable value stays for hover/screen readers.
            ->assertSee('datetime="2026-11-22T06:20:26', false)
            ->assertSee('title="', false)
            // The raw ISO form the page used to print is gone.
            ->assertDontSee('2026-11-22T06:20:26.000000Z', false)
            ->assertDontSee('&quot;2026-11-22', false);
    }

    public function test_a_referral_attribution_date_is_formatted_and_relations_still_resolve(): void
    {
        $referrer = $this->user('ada');
        $referred = $this->user('obinna');
        $code = ReferralCode::query()->create(['user_id' => $referrer->id, 'code' => 'ADA123']);

        ReferralAttribution::query()->create([
            'referral_code_id' => $code->id,
            'referrer_user_id' => $referrer->id,
            'referred_user_id' => $referred->id,
            'status' => 'qualified',
            'attributed_at' => Carbon::parse('2026-11-22 06:20:26'),
        ]);

        $this->actingAs($this->admin('super_admin'), 'admin')
            ->get(route('admin.modules.index', 'referrals'))
            ->assertOk()
            ->assertSee('22 Nov 2026, 06:20', false)
            ->assertDontSee('2026-11-22T06:20:26.000000Z', false)
            // `referrer.username` / `referredUser.username` columns.
            ->assertSee('ada', false)
            ->assertSee('obinna', false)
            ->assertSee('Qualified', false);
    }

    public function test_the_cell_formats_stored_datetime_strings_and_date_fields(): void
    {
        // A column that is not cast to a date still holds an ISO string.
        $string = $this->cell('2026-11-22T06:20:26.000000Z', 'followed_at');
        $this->assertStringContainsString('22 Nov 2026, 06:20', $string);
        $this->assertStringNotContainsString('000000Z', $string);
        $this->assertStringContainsString('datetime="2026-11-22T06:20:26', $string);

        // A `date` field has no time to show.
        $date = $this->cell(Carbon::parse('2026-11-02 00:00:00'), 'last_updated', 'date');
        $this->assertStringContainsString('02 Nov 2026', $date);
        $this->assertStringNotContainsString('00:00', $date);

        // A bare date string behaves like a date row.
        $bareDate = $this->cell('2026-11-02', 'last_updated');
        $this->assertStringContainsString('02 Nov 2026', $bareDate);
        $this->assertStringNotContainsString('00:00', $bareDate);

        // Everything else keeps the old rendering.
        $this->assertStringContainsString('badge green', $this->cell('active', 'status'));
        $this->assertStringContainsString('Yes', $this->cell(true, 'is_published'));
        $this->assertStringContainsString('—', $this->cell(null, 'qualified_at'));
        $this->assertStringContainsString('&quot;risk&quot;', $this->cell(['risk' => 'high'], 'meta'));
        $this->assertStringContainsString('plan-key', $this->cell('plan-key', 'plan_key'));
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function cell(mixed $value, string $column, ?string $type = null): string
    {
        return view('admin.modules.partials.cell', [
            'value' => $value,
            'column' => $column,
            'type' => $type,
        ])->render();
    }

    private function admin(string $role): Admin
    {
        return Admin::query()->create([
            'full_name' => ucfirst($role).' Admin',
            'email' => $role.'-'.Str::lower(Str::random(6)).'@tlstore.test',
            'password' => 'StrongPassword!2345',
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function user(string $username): User
    {
        return User::factory()->create([
            'username' => $username,
            'country_code' => 'NG',
        ]);
    }
}
